<?php

namespace Tests\Feature;

use App\Support\SuperviellePaymentPoster;
use App\Support\SuperviellePublicationStore;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\Support\SupervielleTestSchema;
use Tests\TestCase;

class SupervielleWebhookTest extends TestCase
{
    private const HASH = '11111111-1111-4111-8111-111111111111';

    private const ATTEMPT = '22222222-2222-4222-8222-222222222222';

    private SuperviellePaymentPoster $poster;

    protected function setUp(): void
    {
        parent::setUp();
        SupervielleTestSchema::create();
        // Model the supplied SP's SELECT-by-student/UUID then INSERT, without assuming a unique SQL constraint.
        Schema::create('fake_receipts', function (Blueprint $table) {
            $table->id();
            $table->string('cadena');
            $table->string('student_id');
            $table->string('amount');
        });
        config([
            'eureka.client_id' => 'isi', 'supervielle.webhook_enabled' => true,
            'supervielle.webhook_log_only' => false,
            'logging.channels.supervielle_webhook.driver' => 'null',
            'supervielle.token_url' => 'https://bank.example/token',
            'supervielle.publication_url' => 'https://bank.example/publication',
            'supervielle.username' => 'fake-user', 'supervielle.password' => 'fake-password',
            'supervielle.client_id' => 'fake-client', 'supervielle.client_secret' => 'fake-secret',
            'supervielle.ibm_client_id' => 'fake-ibm', 'supervielle.agreement' => 123,
            'supervielle.publication_type' => 'Deuda', 'supervielle.modality' => 'Cerrada',
            'supervielle.forwarded_host' => null, 'supervielle.forwarded_for' => null,
            'supervielle.certificate' => null, 'supervielle.private_key' => null, 'supervielle.ca_bundle' => null,
            'supervielle.consult_scope' => 'boton-pago.consultar',
        ]);
        $store = app(SuperviellePublicationStore::class);
        $store->begin(['id' => self::ATTEMPT, 'student_id' => '11', 'amount' => '1234.50', 'due_date' => '2026-11-05']);
        $store->complete(self::ATTEMPT, self::HASH, 'https://recaudaciones.supervielle.com.ar/publicacion/'.self::HASH);
        $this->poster = new class extends SuperviellePaymentPoster
        {
            public bool $failBefore = false;

            public bool $failAfter = false;

            public array $uuids = [];

            public function post(object $publication, array $payment): void
            {
                $this->uuids[] = $publication->attempt_id;
                if ($this->failBefore) {
                    throw new \RuntimeException('PRIVATE simulated SQL error');
                }
                if (! DB::table('fake_receipts')->where('student_id', $publication->student_id)
                    ->where('cadena', 'like', '%'.$publication->attempt_id.'%')->exists()) {
                    DB::table('fake_receipts')->insert([
                        'cadena' => $publication->attempt_id, 'student_id' => $publication->student_id, 'amount' => $payment['amount'],
                    ]);
                }
                if ($this->failAfter) {
                    throw new \RuntimeException('PRIVATE simulated SQL error after insert');
                }
            }
        };
        $this->app->instance(SuperviellePaymentPoster::class, $this->poster);
    }

    private function endpoint(string $hash = self::HASH): string
    {
        return route('supervielle.webhook', ['hash' => $hash]);
    }

    private function record(): object
    {
        return DB::table('web_supervielle_publications')->where('attempt_id', self::ATTEMPT)->first();
    }

    private function bankState(int $status = 1): array
    {
        // Supplied APIBANK manual p12; fictional data, not actual customer payments.
        return [
            'id_publicacion_cliente' => 10, 'convenio' => 123,
            'identificadores' => ['cod_alumno|11', 'uuid|'.self::ATTEMPT], 'importe1' => 1234.50,
            'pagos' => [[
                'id_pago' => 456, 'id_estado_pago' => $status, 'estado_pago' => 'Estado de prueba',
                'id_medio_pago' => 2, 'medio_pago' => 'Tarjeta de Debito',
                'importe' => 1234.50, 'fecha' => '2026-11-04T12:00:00.000',
            ]],
        ];
    }

    private function fakeBank(array ...$states): void
    {
        $sequence = Http::sequence();
        foreach ($states as $state) {
            $sequence->push($state);
        }
        Http::fake([
            'bank.example/token' => Http::response(['access_token' => 'fake-token']),
            'bank.example/publication/'.self::HASH.'/estado' => $sequence,
        ]);
    }

    public function test_repeated_notifications_and_credited_transition_call_sp_each_time_but_insert_once(): void
    {
        $this->fakeBank($this->bankState(), $this->bankState(), $this->bankState(2));
        foreach (['posted', 'already_posted', 'already_posted'] as $result) {
            $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', $result);
        }
        $this->assertSame(1, DB::table('fake_receipts')->count());
        $this->assertSame([self::ATTEMPT, self::ATTEMPT, self::ATTEMPT], $this->poster->uuids);
        $this->assertFalse(Schema::hasTable('web_supervielle_payments'));
        $this->assertSame('IMPUTADO', $this->record()->status);
        $this->assertSame(2, $this->record()->bank_status);
        $this->assertNotNull($this->record()->posted_at);
        $this->assertNull($this->record()->next_check_at);
        Http::assertSent(fn ($request) => $request->url() === 'https://bank.example/token'
            && $request['scope'] === 'boton-pago.consultar');
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/estado')
            && $request->method() === 'GET' && $request->hasHeader('Authorization', 'Bearer fake-token'));
    }

    public function test_modo_qr_pct_method_zero_recovers_pending_payment_and_does_not_duplicate(): void
    {
        // Contract observed in production on 2026-11-30; fictional publication identity.
        DB::table('web_supervielle_publications')->where('attempt_id', self::ATTEMPT)
            ->update(['amount' => '19.00', 'last_error' => 'bank_validation: RuntimeException']);
        $state = $this->bankState();
        $state['importe1'] = 19.00;
        $state['pagos'][0] = array_replace($state['pagos'][0], [
            'id_medio_pago' => 0, 'medio_pago' => 'ModoQrPct',
            'importe' => 19.00, 'fecha' => '2026-11-30T12:01:55',
        ]);
        $this->fakeBank($state, $state);

        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', 'posted');
        $this->assertSame('IMPUTADO', $this->record()->status);
        $this->assertSame(0, $this->record()->payment_method);
        $this->assertSame(19.00, (float) $this->record()->paid_amount);
        $this->assertNull($this->record()->last_error);

        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', 'already_posted');
        $this->assertSame([self::ATTEMPT, self::ATTEMPT], $this->poster->uuids);
        $this->assertSame(1, DB::table('fake_receipts')->count());
    }

    public function test_payment_method_four_is_accepted_and_repeated_sp_call_keeps_one_receipt(): void
    {
        $state = $this->bankState();
        $state['pagos'][0]['id_medio_pago'] = 4;
        $this->fakeBank($state, $state);
        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', 'posted');
        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', 'already_posted');
        $this->assertSame('IMPUTADO', $this->record()->status);
        $this->assertSame(4, $this->record()->payment_method);
        $this->assertSame([self::ATTEMPT, self::ATTEMPT], $this->poster->uuids);
        $this->assertSame(1, DB::table('fake_receipts')->count());
    }

    public function test_accepting_method_four_does_not_silently_reclassify_an_existing_method_zero_payment(): void
    {
        $original = $this->bankState();
        $original['pagos'][0]['id_medio_pago'] = 0;
        $changed = $original;
        $changed['pagos'][0]['id_medio_pago'] = 4;
        $this->fakeBank($original, $changed);
        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', 'posted');
        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', 'needs_review');
        $this->assertSame('payment_details_changed', $this->record()->last_error);
        $this->assertSame('IMPUTADO', $this->record()->status);
        $this->assertSame(0, $this->record()->payment_method);
        $this->assertSame([self::ATTEMPT], $this->poster->uuids);
    }

    public function test_repeated_sp_failure_does_not_revert_imputado_or_replace_original_posted_at(): void
    {
        $this->fakeBank($this->bankState(), $this->bankState(), $this->bankState(2));
        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', 'posted');
        $postedAt = $this->record()->posted_at;
        $this->travel(20)->minutes();
        $this->poster->failBefore = true;
        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', 'processing_failed');
        $this->assertSame('IMPUTADO', $this->record()->status);
        $this->assertSame($postedAt, $this->record()->posted_at);
        $this->assertSame('stored_procedure: RuntimeException', $this->record()->last_error);
        $this->assertSame(1, DB::table('fake_receipts')->count());
        $this->poster->failBefore = false;
        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', 'already_posted');
        $this->assertSame('IMPUTADO', $this->record()->status);
        $this->assertSame($postedAt, $this->record()->posted_at);
        $this->assertNull($this->record()->last_error);
        $this->assertSame([self::ATTEMPT, self::ATTEMPT, self::ATTEMPT], $this->poster->uuids);
        $this->assertSame(1, DB::table('fake_receipts')->count());
    }

    public function test_imputado_marker_does_not_prevent_sp_from_recovering_a_missing_receipt(): void
    {
        $this->fakeBank($this->bankState(), $this->bankState());
        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', 'posted');
        $postedAt = $this->record()->posted_at;
        // Deliberately inconsistent fixture, only in the isolated in-memory test database.
        DB::table('fake_receipts')->delete();
        $this->travel(20)->minutes();
        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', 'already_posted');
        $this->assertSame([self::ATTEMPT, self::ATTEMPT], $this->poster->uuids);
        $this->assertSame(1, DB::table('fake_receipts')->count());
        $this->assertSame('IMPUTADO', $this->record()->status);
        $this->assertSame($postedAt, $this->record()->posted_at);
    }

    public function test_bank_pending_after_posting_does_not_call_sp_or_revert_imputado(): void
    {
        $this->fakeBank($this->bankState(), $this->bankState(3));
        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', 'posted');
        $postedAt = $this->record()->posted_at;
        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', 'pending');
        $this->assertSame([self::ATTEMPT], $this->poster->uuids);
        $this->assertSame('IMPUTADO', $this->record()->status);
        $this->assertSame($postedAt, $this->record()->posted_at);
        $this->assertNull($this->record()->next_check_at);
    }

    public function test_pending_and_empty_responses_stay_pending_then_approved_posts_even_after_due_date(): void
    {
        $empty = $this->bankState();
        $empty['pagos'] = [];
        $this->fakeBank($empty, $this->bankState(3), $this->bankState());
        $this->travelTo(Carbon::parse('2026-11-30'));
        foreach (range(1, 2) as $_) {
            $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', 'pending');
            $this->assertSame('PENDIENTE', $this->record()->status);
            $this->assertNotNull($this->record()->next_check_at);
            $this->assertNotNull($this->record()->last_successful_check_at);
            $this->assertSame([], $this->poster->uuids);
        }
        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', 'posted');
    }

    public function test_first_notification_already_credited_posts(): void
    {
        $this->fakeBank($this->bankState(2));
        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', 'posted');
        $this->assertSame('IMPUTADO', $this->record()->status);
    }

    public function test_uuid_returned_uppercase_by_sql_server_matches_the_published_identifier(): void
    {
        $uuid = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
        DB::table('web_supervielle_publications')->where('attempt_id', self::ATTEMPT)->update(['attempt_id' => strtoupper($uuid)]);
        $state = $this->bankState();
        $state['identificadores'] = ['cod_alumno|11', 'uuid|'.$uuid];
        $this->fakeBank($state);
        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', 'posted');
        $this->assertSame('IMPUTADO', DB::table('web_supervielle_publications')->value('status'));
    }

    public function test_invalid_unknown_disabled_and_other_methods_acknowledge_without_bank_calls(): void
    {
        foreach (['invalid', ''] as $hash) {
            $this->getJson($this->endpoint($hash))->assertOk()->assertJsonPath('result', 'ignored');
        }
        $this->getJson($this->endpoint('33333333-3333-4333-8333-333333333333'))->assertOk()->assertJsonPath('result', 'unknown_publication');
        $this->head($this->endpoint())->assertOk();
        $this->postJson($this->endpoint())->assertOk()->assertJsonPath('result', 'ignored');
        config(['eureka.client_id' => 'ifesnqn']);
        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', 'ignored');
        config(['eureka.client_id' => 'isi', 'supervielle.webhook_enabled' => false]);
        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', 'ignored');
        Http::assertNothingSent();
    }

    public function test_bank_failure_keeps_pending_and_records_error_but_returns_200(): void
    {
        Http::fake([
            'bank.example/token' => Http::response(['access_token' => 'fake-token']),
            'bank.example/publication/*' => Http::response('PRIVATE bank error', 503),
        ]);
        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', 'processing_failed')->assertDontSee('PRIVATE');
        $this->assertSame('PENDIENTE', $this->record()->status);
        $this->assertStringContainsString('bank_query', $this->record()->last_error);
        $this->assertStringNotContainsString('PRIVATE', $this->record()->last_error);
        $this->assertNotNull($this->record()->next_check_at);
        $this->assertSame([], $this->poster->uuids);
    }

    public function test_invalid_identity_or_payment_never_calls_sp(): void
    {
        $variants = [];
        foreach (['convenio' => 999, 'identificadores' => ['cod_alumno|99'], 'importe1' => 1] as $key => $value) {
            $variants[] = array_replace($this->bankState(), [$key => $value]);
        }
        foreach (['id_estado_pago' => 99, 'id_medio_pago' => -1, 'fecha' => '2026-02-30T12:00:00', 'importe' => -1] as $key => $value) {
            $state = $this->bankState();
            $state['pagos'][0][$key] = $value;
            $variants[] = $state;
        }
        $this->fakeBank(...$variants);
        foreach ($variants as $_) {
            $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', 'processing_failed');
        }
        $this->assertSame([], $this->poster->uuids);
        $this->assertSame('PENDIENTE', $this->record()->status);
    }

    public function test_multiple_approved_payments_require_review_before_any_sp_call(): void
    {
        $state = $this->bankState();
        $state['pagos'][] = array_replace($state['pagos'][0], ['id_pago' => 789]);
        $this->fakeBank($state);
        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', 'needs_review');
        $this->assertSame([], $this->poster->uuids);
        $this->assertSame('PENDIENTE', $this->record()->status);
        $this->assertSame('multiple_approved_payments', $this->record()->last_error);
    }

    public function test_reversal_does_not_undo_or_duplicate_the_posting(): void
    {
        $this->fakeBank($this->bankState(), $this->bankState(4), $this->bankState(2));
        foreach (['posted', 'needs_review', 'needs_review'] as $result) {
            $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', $result);
        }
        $this->assertSame([self::ATTEMPT], $this->poster->uuids);
        $this->assertSame('IMPUTADO', $this->record()->status);
        $this->assertTrue((bool) $this->record()->needs_review);
    }

    public function test_amount_difference_is_recorded_without_posting(): void
    {
        $state = $this->bankState();
        $state['pagos'][0]['importe'] = 11.11;
        $this->fakeBank($state);
        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', 'needs_review');
        $this->assertSame([], $this->poster->uuids);
        $this->assertSame(11.11, (float) $this->record()->paid_amount);
    }

    public function test_sp_failure_preserves_bank_data_and_can_be_reprocessed_with_same_uuid(): void
    {
        $this->poster->failBefore = true;
        $this->fakeBank($this->bankState(), $this->bankState());
        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', 'processing_failed');
        $this->assertSame('456', $this->record()->payment_id);
        $this->assertSame('PENDIENTE', $this->record()->status);
        $this->assertStringContainsString('stored_procedure', $this->record()->last_error);
        $this->poster->failBefore = false;
        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', 'posted');
        $this->assertSame([self::ATTEMPT, self::ATTEMPT], $this->poster->uuids);
        $this->assertNull($this->record()->last_error);
    }

    public function test_sp_insert_then_failure_rolls_back_receipt_but_retains_verified_bank_data(): void
    {
        $this->poster->failAfter = true;
        $this->fakeBank($this->bankState(), $this->bankState());
        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', 'processing_failed');
        $this->assertSame(0, DB::table('fake_receipts')->count());
        $this->assertSame('456', $this->record()->payment_id);
        $this->assertSame('PENDIENTE', $this->record()->status);
        $this->poster->failAfter = false;
        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', 'posted');
        $this->assertSame(1, DB::table('fake_receipts')->count());
    }

    public function test_existing_sp_receipt_with_pending_marker_is_not_inserted_again(): void
    {
        DB::table('fake_receipts')->insert(['cadena' => self::ATTEMPT, 'student_id' => '11', 'amount' => '1234.50']);
        $this->fakeBank($this->bankState());
        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', 'posted');
        $this->assertSame(1, DB::table('fake_receipts')->count());
        $this->assertSame('IMPUTADO', $this->record()->status);
    }

    public function test_failure_marking_posted_rolls_back_sp_and_next_attempt_uses_same_uuid(): void
    {
        $fail = true;
        DB::connection()->beforeExecuting(function ($sql, $bindings) use (&$fail) {
            if ($fail && str_starts_with($sql, 'update "web_supervielle_publications"') && in_array('IMPUTADO', $bindings, true)) {
                $fail = false;
                throw new \RuntimeException('PRIVATE marker failure');
            }
        });
        $this->fakeBank($this->bankState(), $this->bankState());
        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', 'processing_failed');
        $this->assertSame(0, DB::table('fake_receipts')->count());
        $this->assertSame('PENDIENTE', $this->record()->status);
        $this->assertSame('456', $this->record()->payment_id);
        $this->assertStringContainsString('posting_marker', $this->record()->last_error);
        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', 'posted');
        $this->assertSame([self::ATTEMPT, self::ATTEMPT], $this->poster->uuids);
        $this->assertSame(1, DB::table('fake_receipts')->count());
    }

    public function test_payment_identity_changes_do_not_overwrite_or_repost(): void
    {
        $changed = $this->bankState();
        $changed['pagos'][0]['id_pago'] = 999;
        $this->fakeBank($this->bankState(), $changed);
        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', 'posted');
        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', 'needs_review');
        $this->assertSame('456', $this->record()->payment_id);
        $this->assertSame([self::ATTEMPT], $this->poster->uuids);
    }

    public function test_log_failure_does_not_prevent_confirming_and_posting(): void
    {
        Log::shouldReceive('channel')->andThrow(new \RuntimeException('Log unavailable'));
        Log::shouldReceive('warning')->andThrow(new \RuntimeException('Fallback unavailable'));
        $this->fakeBank($this->bankState());
        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', 'posted');
        $this->assertSame('IMPUTADO', $this->record()->status);
    }

    public function test_parallel_callback_is_acknowledged_while_current_worker_holds_lock(): void
    {
        $lock = Cache::lock('supervielle:isi:webhook:'.self::HASH, 600);
        $lock->get();
        try {
            $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', 'busy');
            Http::assertNothingSent();
        } finally {
            $lock->release();
        }
    }

    public function test_missing_table_returns_200_without_calling_the_bank_or_sp(): void
    {
        Schema::drop('web_supervielle_publications');
        $this->getJson($this->endpoint())->assertOk()->assertJsonPath('result', 'processing_failed');
        Http::assertNothingSent();
        $this->assertSame([], $this->poster->uuids);
    }
}
