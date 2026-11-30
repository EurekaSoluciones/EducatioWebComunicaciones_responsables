<?php

namespace App\Console\Commands;

use App\Support\SupervielleClient;
use App\Support\SupervielleException;
use App\Support\SupervielleWebhookProcessor;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class ReconcileSuperviellePayments extends Command
{
    private const PENDING_LIMIT = 50;

    protected $signature = 'supervielle:conciliar {--hours=72 : Horas hacia atrás (1 a 8760)} {--dry-run : Consultar pagos sin procesar ni modificar la base}';

    protected $description = 'Recupera pagos de Supervielle mediante rendiciones y el procesador del webhook';

    public static function enabled(): bool
    {
        return config('eureka.client_id') === 'isi' && config('supervielle.reconciliation_enabled')
            && ! config('supervielle.webhook_log_only');
    }

    public function handle(SupervielleClient $client, SupervielleWebhookProcessor $processor): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $hours = filter_var($this->option('hours'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 8760]]);
        if ($hours === false || config('eureka.client_id') !== 'isi' || (! $dryRun && ! self::enabled())) {
            $this->error('Requiere ISI, horas entre 1 y 8760 y, para imputar, BARRIDO_ENABLED=true y WEBHOOK_LOG_ONLY=false.');

            return self::FAILURE;
        }
        $until = CarbonImmutable::now('America/Argentina/Buenos_Aires');
        $from = $until->subHours($hours);
        $context = ['run_id' => (string) Str::uuid(), 'client' => 'isi', 'dry_run' => $dryRun,
            'from' => $from->toIso8601String(), 'until' => $until->toIso8601String()];
        $counts = ['pages' => 0, 'rows' => 0, 'outside_window' => 0, 'duplicates' => 0,
            'candidates' => 0, 'posted' => 0, 'already_posted' => 0, 'pending' => 0,
            'needs_review' => 0, 'unknown_publication' => 0, 'busy' => 0, 'errors' => 0,
            'retry_candidates' => 0, 'retry_processed' => 0];
        $lock = null;
        $locked = false;
        $seenHashes = $seenPages = [];
        $deadline = microtime(true) + 2700;
        try {
            // Covers scheduled and manual runs. Per-publication locks/SQL transactions also protect the webhook.
            $lock = Cache::lock('supervielle:isi:reconciliation:'.config('supervielle.agreement'), 3600);
            $locked = $lock->get();
            if (! $locked) {
                $this->warn('Ya hay un barrido en ejecución.');
                $this->log('Supervielle: barrido ocupado', $context);

                return self::SUCCESS;
            }
            $this->log('Supervielle: inicio de barrido', $context);
            $this->info(($dryRun ? 'Consulta sin imputación' : 'Conciliación').': '.$context['from'].' — '.$context['until']);
            // Reserve fifteen minutes for durable pending rows, even if renditions consume their budget.
            $renditionDeadline = $deadline - 900;
            for ($page = 1; ; $page++) {
                if ($page > 1000 || microtime(true) >= $renditionDeadline) {
                    throw new RuntimeException('reconciliation_limit');
                }
                // Widen the bank's date-only upper bound; the exact local window remains unchanged.
                $rows = $client->paymentsPage($from->toDateString(), $until->addDay()->toDateString(), $page, 50);
                $counts['pages']++;
                if ($rows === []) {
                    break;
                }
                $fingerprint = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
                if (isset($seenPages[$fingerprint])) {
                    throw new RuntimeException('repeated_page');
                }
                $seenPages[$fingerprint] = true;
                foreach ($rows as $row) {
                    if (microtime(true) >= $renditionDeadline) {
                        throw new RuntimeException('reconciliation_limit');
                    }
                    $counts['rows']++;
                    $hash = null;
                    try {
                        if (! is_array($row) || ! is_string($row['hash_publicacion'] ?? null) || ! Str::isUuid($row['hash_publicacion'])) {
                            throw new RuntimeException('invalid_publication_hash');
                        }
                        $hash = strtolower($row['hash_publicacion']);
                        $date = $row['fecha_pago'] ?? null;
                        if (! is_string($date) || ! preg_match('/\A(\d{4})-(\d{2})-(\d{2})T([01]\d|2[0-3]):([0-5]\d):([0-5]\d)(?:\.\d{1,6})?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)?\z/', $date, $parts)
                            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                            throw new RuntimeException('invalid_payment_date');
                        }
                        $paidAt = CarbonImmutable::parse($date, 'America/Argentina/Buenos_Aires');
                        if ($paidAt < $from || $paidAt > $until) {
                            $counts['outside_window']++;

                            continue;
                        }
                        if (isset($seenHashes[$hash])) {
                            $counts['duplicates']++;

                            continue;
                        }
                        $seenHashes[$hash] = true;
                        // No inferred student/UUID for old or unrelated publications. All payment states are
                        // passed to the existing processor, including reversals of previously posted payments.
                        $known = DB::table('web_supervielle_publications')->where('hash', $hash)
                            ->where('client', 'isi')->where('agreement', (string) config('supervielle.agreement'))->exists();
                        $result = ! $known ? 'unknown_publication' : ($dryRun ? 'candidates' : $processor->process($hash));
                        if (! array_key_exists($result, $counts)) {
                            throw new RuntimeException('unexpected_processing_result');
                        }
                        $counts[$result]++;
                        $this->log('Supervielle: resultado de barrido', $context + ['source' => 'renditions', 'hash' => $hash, 'result' => $result]);
                    } catch (Throwable $exception) {
                        $counts['errors']++;
                        $this->log('Supervielle: pago no procesado en barrido', $context + [
                            'source' => 'renditions', 'hash' => $hash, 'result' => 'processing_failed', 'exception_type' => get_class($exception),
                            'reason' => $this->safeReason($exception),
                        ]);
                    }
                }
                // Continue even after a short page: the bank may cap the requested page size.
            }
        } catch (Throwable $exception) {
            $counts['errors']++;
            $this->log('Supervielle: barrido interrumpido', $context + [
                'exception_type' => get_class($exception),
                'reason' => $this->safeReason($exception),
                'http_status' => $exception instanceof SupervielleException ? ($exception->diagnostics['http_status'] ?? null) : null,
            ]);
            $this->error('No se completó el barrido. Revisá el log; la próxima ejecución vuelve a consultar el período.');
        } finally {
            if ($locked) {
                try {
                    // Independent recovery path: do not let a failed rendition request strand known payments.
                    $this->retryPending($processor, $seenHashes, $context, $counts, $deadline);
                } catch (Throwable $exception) {
                    $counts['errors']++;
                    $this->log('Supervielle: recuperación de pendientes interrumpida', $context + [
                        'source' => 'pending', 'exception_type' => get_class($exception), 'reason' => $this->safeReason($exception),
                    ]);
                    $this->error('No se completó la recuperación de pendientes. Revisá el log.');
                } finally {
                    $lock->release();
                }
            }
        }
        $this->log('Supervielle: fin de barrido', $context + ['counts' => $counts]);
        $this->line(json_encode($counts, JSON_UNESCAPED_UNICODE));

        return $counts['errors'] + $counts['unknown_publication'] + $counts['needs_review'] + $counts['busy'] > 0
            ? self::FAILURE : self::SUCCESS;
    }

    private function retryPending(SupervielleWebhookProcessor $processor, array $seenHashes, array $context, array &$counts, float $deadline): void
    {
        $due = CarbonImmutable::now('America/Argentina/Buenos_Aires');
        $publications = DB::table('web_supervielle_publications')
            ->where('client', 'isi')->where('agreement', (string) config('supervielle.agreement'))
            ->where('status', 'PENDIENTE')->whereNotNull('hash')->where('needs_review', false)
            ->where('next_check_at', '<=', $due)
            ->orderBy('next_check_at')->orderBy('attempt_id')->limit(self::PENDING_LIMIT)->get();
        foreach ($publications as $publication) {
            $hash = strtolower($publication->hash);
            if (isset($seenHashes[$hash])) {
                continue;
            }
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('reconciliation_limit');
            }
            $counts['retry_candidates']++;
            try {
                if ($context['dry_run']) {
                    $result = 'candidates';
                } else {
                    $counts['retry_processed']++;
                    $result = $processor->process($hash);
                    if ($result === 'pending') {
                        $this->postponeUnpaid($publication);
                    }
                }
                if (! array_key_exists($result, $counts)) {
                    throw new RuntimeException('unexpected_processing_result');
                }
                $counts[$result]++;
                $this->log('Supervielle: resultado de barrido', $context + ['source' => 'pending', 'hash' => $hash, 'result' => $result]);
            } catch (Throwable $exception) {
                $counts['errors']++;
                $this->log('Supervielle: pago no procesado en barrido', $context + [
                    'source' => 'pending', 'hash' => $hash, 'result' => 'processing_failed',
                    'exception_type' => get_class($exception), 'reason' => $this->safeReason($exception),
                ]);
            }
        }
    }

    private function postponeUnpaid(object $publication): void
    {
        $now = CarbonImmutable::now('America/Argentina/Buenos_Aires');
        $created = CarbonImmutable::parse($publication->created_at, 'America/Argentina/Buenos_Aires');
        // Only successful checks with no confirmed payment are spaced out. Errors keep their short retry.
        $minutes = $created <= $now->subDays(7) ? 1440 : ($created <= $now->subDay() ? 360 : 20);
        DB::table('web_supervielle_publications')->where('attempt_id', $publication->attempt_id)
            ->where('status', 'PENDIENTE')->where('needs_review', false)->whereNull('last_error')
            ->where(fn ($query) => $query->whereNull('bank_status')->orWhere('bank_status', 3))
            ->update(['next_check_at' => $now->addMinutes($minutes)]);
    }

    private function safeReason(Throwable $exception): ?string
    {
        // Only our fixed diagnostic codes; SQL/HTTP exception messages can contain private data.
        return in_array($exception->getMessage(), [
            'reconciliation_limit', 'repeated_page', 'invalid_publication_hash',
            'invalid_payment_date', 'unexpected_processing_result',
        ], true) ? $exception->getMessage() : null;
    }

    private function log(string $message, array $context): void
    {
        try {
            Log::channel('supervielle_reconciliation')->info($message, $context);
        } catch (Throwable) {
            try {
                Log::warning($message, $context + ['dedicated_log_failed' => true]);
            } catch (Throwable) {
                $this->warn('No se pudo escribir el log del barrido.');
            }
        }
    }
}
