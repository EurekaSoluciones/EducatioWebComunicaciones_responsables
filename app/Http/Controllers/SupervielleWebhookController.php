<?php

namespace App\Http\Controllers;

use App\Support\SupervielleWebhookLog;
use App\Support\SupervielleWebhookProcessor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class SupervielleWebhookController extends Controller
{
    public function __invoke(Request $request, ?string $hash = null): JsonResponse
    {
        $receiptId = (string) Str::uuid();
        $logOnly = (bool) config('supervielle.webhook_log_only');
        $rejection = null;
        if (! $request->isMethod('GET')) {
            $rejection = [405, 'Método no permitido.'];
        } elseif (config('eureka.client_id') !== 'isi') {
            $rejection = [404, 'Receptor no disponible para esta institución.'];
        } elseif (! config('supervielle.webhook_enabled')) {
            $rejection = [503, 'Receptor no habilitado.'];
        } elseif (! $logOnly && ! Str::isUuid($hash ?? '')) {
            $rejection = [400, 'Hash inválido.'];
        }
        // Log failures must not suppress processing or change the acknowledgement policy.
        $context = ['receipt_id' => $receiptId];
        try {
            $this->log('Solicitud recibida; pago no verificado ni imputado', [
                'receipt_id' => $receiptId,
                'received_at' => now()->toIso8601String(),
                'mode' => $logOnly ? 'log_only' : 'processing',
                'client' => config('eureka.client_id'),
                'method' => $request->method(),
                'hash' => $hash === null ? null : mb_substr($hash, 0, 2048),
                'hash_truncated' => $hash !== null && mb_strlen($hash) > 2048,
                'http_status' => 200,
                'validation_status' => $rejection[0] ?? null,
                'result' => $rejection[1] ?? ($logOnly ? 'received_only' : 'pending_processing'),
                'payment_verified' => false,
                'payment_posted' => false,
            ] + SupervielleWebhookLog::requestContext($request));
            if ($rejection !== null) {
                return $this->reply(['status' => 'received', 'result' => 'ignored', 'receipt_id' => $receiptId]);
            }
            if ($logOnly) {
                return $this->reply([
                    'status' => 'success',
                    'message' => 'Notificación recibida para pruebas. Sin imputación de pago.',
                    'receipt_id' => $receiptId,
                ]);
            }
            $result = app(SupervielleWebhookProcessor::class)->process($hash);
            $this->log('Supervielle: resultado del procesamiento', $context + ['result' => $result]);

            return $this->reply(['status' => 'received', 'result' => $result, 'receipt_id' => $receiptId]);
        } catch (Throwable $exception) {
            // No raw exception/HTTP bodies: they may contain credentials or database details.
            $this->log('Supervielle: notificación no procesada', $context + [
                'result' => 'processing_failed', 'exception_type' => get_class($exception),
            ]);

            return $this->reply(['status' => 'received', 'result' => 'processing_failed', 'receipt_id' => $receiptId]);
        }
    }

    private function log(string $message, array $context): void
    {
        try {
            Log::channel('supervielle_webhook')->info($message, $context);
        } catch (Throwable $exception) {
            try {
                Log::warning('Supervielle: fallo de log dedicado', [
                    'receipt_id' => $context['receipt_id'], 'exception_type' => get_class($exception),
                ]);
            } catch (Throwable) {
                // The contract is always HTTP 200, even when neither log destination is writable.
            }
        }
    }

    private function reply(array $body): JsonResponse
    {
        return response()->json($body, 200, ['Cache-Control' => 'no-store, private']);
    }
}
