<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class SuperviellePaymentPoster
{
    public function post(object $publication, array $payment): void
    {
        if (! Str::isUuid($publication->attempt_id)
            || ! ctype_digit((string) $publication->student_id)
            || (int) $publication->student_id < 1 || (int) $publication->student_id > 2147483647) {
            throw new RuntimeException('Identidad de imputación inválida.');
        }
        // Called inside a transaction holding this publication's SQL row lock.
        // The supplied SP returns normally for an existing UUID and propagates insertion errors.
        $ok = DB::statement(
            'DECLARE @EureFechaPago smalldatetime; SET @EureFechaPago = CONVERT(smalldatetime, ?, 121); EXEC dbo.SP_WEB_CobroWeb @codAlumno = ?, @fecha = @EureFechaPago, @Monto = ?, @Cadena = ?',
            [$payment['paid_at'], (int) $publication->student_id, $payment['amount'], strtolower($publication->attempt_id)]
        );
        if (! $ok) {
            throw new RuntimeException('El procedimiento no confirmó su ejecución.');
        }
    }
}
