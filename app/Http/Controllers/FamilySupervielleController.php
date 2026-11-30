<?php

namespace App\Http\Controllers;

use App\EureLib\EureFunctions;
use App\Models\Alumno;
use App\Support\EurekaTheme;
use App\Support\FamilyPortal;
use App\Support\SupervielleClient;
use App\Support\SupervielleException;
use App\Support\SuperviellePublicationStore;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class FamilySupervielleController extends FamilySentController
{
    private const ZONE = 'America/Argentina/Buenos_Aires';

    public function prepare(Request $request, FamilyPortal $portal): RedirectResponse
    {
        abort_unless(SupervielleClient::availableFor($request->user()), 403);
        $data = $request->validate([
            'alumno' => ['required', 'integer'],
            'importe' => ['required', 'string', 'regex:/\A\d{1,10}(?:[.,]\d{1,2})?\z/'],
            'metodo' => ['required', 'in:supervielle'],
        ], [
            'importe.*' => 'Ingresá un importe mayor que cero, con hasta dos decimales y sin puntos de miles.',
            'metodo.*' => 'No recibimos un medio de pago válido. Volvé a seleccionar Pagar con Supervielle.',
        ]);
        $student = Alumno::findOrFail($data['alumno']);
        $responsible = $portal->responsable($request->user());
        abort_unless(EureFunctions::esResponsableDeAlumno($responsible, $student), 403);
        $parts = explode('.', str_replace(',', '.', $data['importe']));
        $cents = ((int) $parts[0]) * 100 + (int) str_pad($parts[1] ?? '', 2, '0');
        if ($cents <= 0) {
            throw ValidationException::withMessages(['importe' => 'Ingresá un importe mayor que cero.']);
        }
        $amount = intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
        $due = CarbonImmutable::now(self::ZONE)->addDays(max(1, min(30, config('supervielle.expires_after_days'))))->startOfDay();
        // Reopening the same amount/student on this day reuses the attempt, including its outcome.
        $fingerprint = hash('sha256', implode('|', [$request->user()->id, $student->id, $amount, $due->toDateString()]));
        $indexKey = 'supervielle:'.config('eureka.client_id').':index:'.$fingerprint;
        try {
            $id = Cache::lock($indexKey.':lock', 10)->block(3, function () use ($indexKey, $request, $student, $responsible, $amount, $due) {
                $id = Cache::get($indexKey);
                if (! is_string($id) || ! Cache::has($this->key($id))) {
                    $id = (string) Str::uuid();
                    $attempt = [
                        'id' => $id, 'user_id' => (string) $request->user()->id,
                        'student_id' => (string) $student->id, 'responsible_id' => (string) $responsible->id,
                        'student_name' => trim($student->Nombre.' '.$student->Apellido),
                        'amount' => $amount, 'due_date' => $due->toDateString(),
                        'expires_at' => $due->addDays(2)->timestamp,
                        'state' => 'ready', 'error' => null,
                    ];
                    $this->save($attempt);
                    abort_unless(Cache::put($indexKey, $id, $due->addDays(2)), 503, 'No pudimos guardar la solicitud. Intentá más tarde.');
                }

                return $id;
            });
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['importe' => 'Ya estamos preparando esta solicitud. Intentá nuevamente en unos instantes.']);
        }

        return redirect()->route('family.supervielle.show', $id);
    }

    public function confirmation(Request $request, string $attempt, FamilyPortal $portal, EurekaTheme $themes): Response
    {
        [$data, $student] = $this->authorizedAttempt($request, $attempt, $portal);
        $expired = $this->expired($data);
        $published = $data['state'] === 'published';
        $summary = $published ? $this->paymentSummary($data) : [];
        $paymentStatus = $summary['status'] ?? null;

        return Inertia::render('family/SuperviellePayment', $this->page($request, $student, $portal, $themes) + [
            'payment' => [
                'studentId' => (string) $student->id,
                'amount' => (float) $data['amount'],
                'dueDate' => $data['due_date'],
                'dueLabel' => CarbonImmutable::parse($data['due_date'], self::ZONE)->format('d/m/Y'),
                'submitUrl' => route('family.supervielle.publish', $attempt),
                'backUrl' => route('cc.indexA', $student),
                'paymentsUrl' => route('pagos.indexA', $student),
                'paymentStatus' => $paymentStatus,
                'receipt' => $summary['receipt'] ?? null,
                'canContinue' => ! $expired && empty($data['error']) && ($data['state'] === 'ready' || ($published && $paymentStatus === 'pending')),
                'published' => $published,
                'error' => $paymentStatus === 'recorded' ? null : ($expired ? ($published
                    ? 'El enlace venció. Si ya pagaste, revisá Mis pagos antes de generar otro enlace.'
                    : 'Esta solicitud venció. Volvé a la cuenta corriente para revisar el importe y preparar una nueva.')
                    : ($data['state'] === 'publishing' ? 'La solicitud está en proceso. Esperá unos instantes y recargá esta página antes de continuar.' : $data['error'])),
            ],
        ]);
    }

    public function publish(Request $request, string $attempt, FamilyPortal $portal, SupervielleClient $client): RedirectResponse
    {
        $this->authorizedAttempt($request, $attempt, $portal);
        $lock = Cache::lock($this->key($attempt).':lock', 4 * (max(1, min(120, config('supervielle.timeout'))) + 10) + 30);
        if (! $lock->get()) {
            return redirect()->route('family.supervielle.show', $attempt);
        }
        try {
            [$data] = $this->authorizedAttempt($request, $attempt, $portal);
            if ($this->expired($data) || ! empty($data['error'])) {
                return redirect()->route('family.supervielle.show', $attempt);
            }
            if ($data['state'] === 'published') {
                if ($this->paymentSummary($data)['status'] !== 'pending') {
                    return redirect()->route('family.supervielle.show', $attempt);
                }

                return redirect()->away($data['url']);
            }
            if ($data['state'] !== 'ready') {
                return redirect()->route('family.supervielle.show', $attempt);
            }
            // Persist before sending: a lost response/crashed worker must not trigger a second publication.
            $data['state'] = 'publishing';
            $this->save($data);
            $store = app(SuperviellePublicationStore::class);
            try {
                // Every publication is durable, regardless of webhook mode or availability.
                $store->begin($data);
                $result = $client->publish($data);
                // Keep the known bank response in cache if the database update fails.
                $data = array_merge($data, $result);
                $this->save($data);
                $store->complete($data['id'], $result['hash'], $result['url']);
            } catch (Throwable $exception) {
                $data['state'] = $exception instanceof SupervielleException && ! $exception->uncertain ? 'ready' : 'uncertain';
                $data['error'] = $exception instanceof SupervielleException ? $exception->getMessage()
                    : 'No pudimos registrar la solicitud de pago. Comunicate con la institución antes de generar otra.';
                try {
                    $store->failed($data['id'], $exception instanceof SupervielleException
                        ? ($exception->uncertain ? 'publication_uncertain' : 'publication_failed') : 'publication_storage_failed');
                } catch (Throwable) {
                    // The database can be unavailable; preserve the attempt in cache and log only metadata.
                }
                Log::warning('Supervielle: publicación no completada', ['attempt_id' => $data['id'], 'exception_type' => get_class($exception)]);
                $this->save($data);

                return redirect()->route('family.supervielle.show', $attempt);
            }
            $data = array_merge($data, $result, ['state' => 'published', 'error' => null]);
            $this->save($data);

            return redirect()->away($data['url']);
        } finally {
            $lock->release();
        }
    }

    private function paymentSummary(array $attempt): array
    {
        // Read our verified ledger only. Opening this page never queries the bank or posts a payment.
        try {
            $publication = DB::table('web_supervielle_publications')
                ->where('attempt_id', $attempt['id'])
                ->where('client', config('eureka.client_id'))
                ->where('agreement', (string) config('supervielle.agreement'))
                ->where('student_id', $attempt['student_id'])->first();
            if (! $publication) {
                return ['status' => 'unavailable'];
            }
            if ($publication->needs_review || in_array((int) $publication->bank_status, [4, 5], true)) {
                return ['status' => 'review'];
            }
            if ($publication->status === 'IMPUTADO') {
                return [
                    'status' => 'recorded',
                    'receipt' => [
                        'amount' => $publication->paid_amount === null ? null : (float) $publication->paid_amount,
                        'paidAt' => $publication->paid_at === null ? null
                            : CarbonImmutable::parse($publication->paid_at, self::ZONE)->toIso8601String(),
                    ],
                ];
            }

            return ['status' => in_array((int) $publication->bank_status, [1, 2], true) ? 'processing' : 'pending'];
        } catch (Throwable $exception) {
            Log::warning('Supervielle: estado local no disponible', ['attempt_id' => $attempt['id'], 'exception_type' => get_class($exception)]);

            return ['status' => 'unavailable'];
        }
    }

    private function authorizedAttempt(Request $request, string $id, FamilyPortal $portal): array
    {
        abort_unless(SupervielleClient::availableFor($request->user()), 403);
        $data = Cache::get($this->key($id));
        abort_unless(is_array($data), 410, 'La solicitud ya no está disponible. Volvé a la cuenta corriente.');
        abort_unless($data['user_id'] === (string) $request->user()->id, 403);
        $student = Alumno::findOrFail($data['student_id']);
        abort_unless(EureFunctions::esResponsableDeAlumno($portal->responsable($request->user()), $student), 403);

        return [$data, $student];
    }

    private function expired(array $attempt): bool
    {
        $today = CarbonImmutable::now(self::ZONE)->toDateString();

        // Existing links can be opened on their due day; new publications require a future date.
        return $attempt['state'] === 'published' ? $attempt['due_date'] < $today : $attempt['due_date'] <= $today;
    }

    private function key(string $id): string
    {
        return 'supervielle:'.config('eureka.client_id').':attempt:'.$id;
    }

    private function save(array $attempt): void
    {
        abort_unless(Cache::put($this->key($attempt['id']), $attempt, CarbonImmutable::createFromTimestamp($attempt['expires_at'])),
            503, 'No pudimos guardar el estado de la solicitud. Comunicate con la institución antes de generar otra.');
    }
}
