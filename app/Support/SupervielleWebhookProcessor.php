<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class SupervielleWebhookProcessor
{
    public function __construct(private SupervielleClient $client, private SuperviellePaymentPoster $poster) {}

    public function process(string $hash): string
    {
        if (! Str::isUuid($hash)) {
            return 'invalid_hash';
        }
        $hash = strtolower($hash);
        // A shared cache serializes callers; the SP remains the final duplicate-payment guard.
        $lock = Cache::lock('supervielle:isi:webhook:'.$hash, 600);
        if (! $lock->get()) {
            return 'busy';
        }
        $publication = null;
        $stage = 'lookup';
        try {
            $publication = DB::table('web_supervielle_publications')->where('hash', strtolower($hash))
                ->where('client', 'isi')->where('agreement', (string) config('supervielle.agreement'))
                ->first();
            if (! $publication) {
                return 'unknown_publication';
            }
            $stage = 'bank_query';
            $this->update($publication, ['last_checked_at' => now()]);
            $state = $this->client->publicationStatus($hash);
            $stage = 'bank_validation';
            $identifiers = $state['identificadores'] ?? null;
            if ((string) ($state['convenio'] ?? '') !== $publication->agreement
                || ! is_array($identifiers)
                || ! in_array('cod_alumno|'.$publication->student_id, $identifiers, true)
                || ! in_array('uuid|'.strtolower($publication->attempt_id), $identifiers, true)
                || $this->amount($state['importe1'] ?? null) !== $this->amount($publication->amount)
                || ! isset($state['pagos']) || ! is_array($state['pagos']) || ! array_is_list($state['pagos'])) {
                throw new RuntimeException('El estado del banco no corresponde a la publicación registrada.');
            }

            $payments = [];
            foreach ($state['pagos'] as $raw) {
                $payment = $this->payment($raw);
                if (isset($payments[$payment['payment_id']])) {
                    throw new RuntimeException('El banco devolvió identificadores de pago repetidos.');
                }
                $payments[$payment['payment_id']] = $payment;
            }
            $this->update($publication, ['last_successful_check_at' => now()]);
            $approved = array_filter($payments, fn (array $payment) => in_array($payment['bank_status'], [1, 2], true));
            if (count($approved) > 1) {
                return $this->review($publication, 'multiple_approved_payments');
            }
            // Once an approved payment is bound to the row, never silently replace its identity.
            $bound = $publication->payment_id !== null
                && ($publication->status === 'IMPUTADO' || in_array((int) $publication->bank_status, [1, 2], true));
            if ($bound) {
                if (! isset($payments[$publication->payment_id])
                    || ($approved && (string) array_key_first($approved) !== $publication->payment_id)) {
                    return $this->review($publication, 'payment_identity_changed');
                }
                $payment = $payments[$publication->payment_id];
                if ($payment['amount'] !== $this->amount($publication->paid_amount)
                    || $payment['paid_at'] !== CarbonImmutable::parse($publication->paid_at)->format('Y-m-d H:i:s')
                    || $payment['payment_method'] !== (int) $publication->payment_method) {
                    return $this->review($publication, 'payment_details_changed');
                }
            } else {
                $payment = $approved ? reset($approved) : (count($payments) === 1 ? reset($payments) : null);
            }
            if ($payment === null) {
                if ($publication->needs_review) {
                    return $this->review($publication, 'manual_review_required');
                }
                $this->update($publication, ['next_check_at' => now()->addMinutes(5), 'last_error' => null]);

                return 'pending';
            }
            $stage = 'payment_storage';
            // Commit verified bank data before the SP, so an SP failure remains diagnosable/recoverable.
            $this->update($publication, [
                'payment_id' => $payment['payment_id'], 'bank_status' => $payment['bank_status'],
                'payment_method' => $payment['payment_method'], 'paid_amount' => $payment['amount'],
                'paid_at' => $payment['paid_at'],
            ]);
            if (in_array($payment['bank_status'], [4, 5], true) || $payment['amount'] !== $this->amount($publication->amount)) {
                return $this->review($publication, 'reversed_cancelled_or_amount_mismatch');
            }
            if ($publication->needs_review) {
                return $this->review($publication, 'manual_review_required');
            }
            if (! in_array($payment['bank_status'], [1, 2], true)) {
                $this->update($publication, ['last_error' => null,
                    'next_check_at' => $publication->status === 'IMPUTADO' ? null : now()->addMinutes(5)]);

                return 'pending';
            }

            // The supplied SP uses SELECT then INSERT. Serialize its execution on the publication
            // across workers/servers, even if the cache lock expires. No automatic transaction retry.
            return DB::transaction(function () use ($publication, $payment, &$stage) {
                $current = DB::table('web_supervielle_publications')->where('attempt_id', $publication->attempt_id)
                    ->lockForUpdate()->first();
                if (! $current || $current->needs_review || $current->payment_id !== $payment['payment_id']
                    || (int) $current->bank_status !== $payment['bank_status']
                    || $this->amount($current->paid_amount) !== $payment['amount']) {
                    throw new RuntimeException('Los datos del pago cambiaron durante su procesamiento.');
                }
                $alreadyPosted = $current->status === 'IMPUTADO';
                $stage = 'stored_procedure';
                // Even IMPUTADO calls the idempotent SP with the original UUID. Never undo the marker.
                $this->poster->post($current, $payment);
                $stage = 'posting_marker';
                $this->update($current, ['status' => 'IMPUTADO',
                    'posted_at' => $alreadyPosted ? $current->posted_at : now(),
                    'last_error' => null, 'next_check_at' => null]);

                return $alreadyPosted ? 'already_posted' : 'posted';
            });
        } catch (Throwable $exception) {
            if ($publication !== null) {
                try {
                    $this->update($publication, [
                        'last_error' => $stage.': '.class_basename($exception),
                        'next_check_at' => $publication->status === 'IMPUTADO' ? null : now()->addMinutes(5),
                    ]);
                } catch (Throwable) {
                    // If SQL is unavailable, the controller still logs the failure and acknowledges reception.
                }
            }
            throw $exception;
        } finally {
            $lock->release();
        }
    }

    private function update(object $publication, array $values): void
    {
        $count = DB::table('web_supervielle_publications')->where('attempt_id', $publication->attempt_id)
            ->update($values + ['updated_at' => now()]);
        if ($count !== 1) {
            throw new RuntimeException('No se pudo actualizar la publicación.');
        }
    }

    private function review(object $publication, string $reason): string
    {
        $this->update($publication, ['needs_review' => true, 'last_error' => $reason, 'next_check_at' => null]);

        return 'needs_review';
    }

    private function payment(mixed $raw): array
    {
        if (! is_array($raw)
            || ! preg_match('/\A[1-9][0-9]{0,18}\z/', (string) ($raw['id_pago'] ?? ''))
            || ! in_array($raw['id_estado_pago'] ?? null, [1, 2, 3, 4, 5], true)
            // Keep 0 (observed in /estado) and admit 4 as requested after its appearance in renditions.
            || ! in_array($raw['id_medio_pago'] ?? null, [0, 1, 2, 3, 4], true)) {
            throw new RuntimeException('Datos de pago incompletos o desconocidos.');
        }
        $date = $raw['fecha'] ?? '';
        if (! is_string($date) || ! preg_match('/\A(\d{4})-(\d{2})-(\d{2})T([01]\d|2[0-3]):([0-5]\d):([0-5]\d)(?:\.\d{1,6})?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)?\z/', $date, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new RuntimeException('Fecha de pago inválida.');
        }

        return [
            'payment_id' => (string) $raw['id_pago'], 'bank_status' => $raw['id_estado_pago'],
            'payment_method' => $raw['id_medio_pago'], 'amount' => $this->amount($raw['importe'] ?? null),
            // The manual's timestamps have no offset; interpret those in the bank's local timezone.
            'paid_at' => CarbonImmutable::parse($date, 'America/Argentina/Buenos_Aires')
                ->setTimezone('America/Argentina/Buenos_Aires')->format('Y-m-d H:i:s'),
        ];
    }

    private function amount(mixed $value): string
    {
        if ((! is_string($value) && ! is_int($value) && ! is_float($value))
            || ! preg_match('/\A\d{1,10}(?:\.\d{1,2})?\z/', (string) $value)) {
            throw new RuntimeException('Importe inválido en el estado del banco.');
        }
        $parts = explode('.', (string) $value);
        $cents = (int) $parts[0] * 100 + (int) str_pad($parts[1] ?? '', 2, '0');
        if ($cents <= 0) {
            throw new RuntimeException('El importe del pago debe ser positivo.');
        }

        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
