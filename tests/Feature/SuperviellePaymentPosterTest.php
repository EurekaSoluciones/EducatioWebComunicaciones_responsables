<?php

namespace Tests\Feature;

use App\Support\SuperviellePaymentPoster;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SuperviellePaymentPosterTest extends TestCase
{
    public function test_sp_receives_exact_student_bank_date_decimal_amount_and_stable_uuid(): void
    {
        $sql = 'DECLARE @EureFechaPago smalldatetime; SET @EureFechaPago = CONVERT(smalldatetime, ?, 121); EXEC dbo.SP_WEB_CobroWeb @codAlumno = ?, @fecha = @EureFechaPago, @Monto = ?, @Cadena = ?';
        $bindings = ['2026-11-30 10:24:07', 11, '1234.50', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'];
        DB::shouldReceive('statement')->with($sql, $bindings)->twice()->andReturn(true);
        $publication = (object) ['student_id' => '11', 'attempt_id' => strtoupper($bindings[3])];
        $payment = ['paid_at' => $bindings[0], 'amount' => $bindings[2]];
        $poster = new SuperviellePaymentPoster;
        $poster->post($publication, $payment);
        $poster->post($publication, $payment);
    }

    public function test_statement_failure_is_not_silently_treated_as_success(): void
    {
        DB::shouldReceive('statement')->once()->andReturn(false);
        $this->expectException(\RuntimeException::class);
        (new SuperviellePaymentPoster)->post(
            (object) ['student_id' => '11', 'attempt_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'],
            ['paid_at' => '2026-11-30 10:24:07', 'amount' => '1234.50']
        );
    }
}
