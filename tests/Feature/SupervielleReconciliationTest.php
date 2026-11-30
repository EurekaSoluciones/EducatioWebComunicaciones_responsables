<?php

namespace Tests\Feature;

use App\Console\Commands\ReconcileSuperviellePayments;
use App\Support\SuperviellePaymentPoster;
use App\Support\SuperviellePublicationStore;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\SupervielleTestSchema;
use Tests\TestCase;

class SupervielleReconciliationTest extends TestCase
{
    private const HASH = '11111111-1111-4111-8111-111111111111';

    private const OTHER = '33333333-3333-4333-8333-333333333333';

    private array $states = [];

    private array $posted = [];

    private bool $failFirst = false;

    private ?int $failPage = null;

    protected function setUp(): void
    {
        parent::setUp();
        SupervielleTestSchema::create();
        Schema::create('fake_receipts', function (Blueprint $table) {
            $table->string('uuid');
            $table->string('student_id');
            $table->string('amount');
        });
        $this->travelTo(CarbonImmutable::parse('2026-11-30T13:40:00-03:00'));
        config([
            'eureka.client_id' => 'isi', 'supervielle.reconciliation_enabled' => true,
            'supervielle.enabled' => false, 'supervielle.test_mode' => true, 'supervielle.test_logins' => [],
            'supervielle.webhook_enabled' => true, 'supervielle.webhook_log_only' => false,
            'supervielle.token_url' => 'https://bank.example/token',
            'supervielle.publication_url' => 'https://bank.example/v1.0/publicaciones/publicacion',
            'supervielle.payments_url' => null, 'supervielle.payments_scope' => 'boton-pago.consultar',
            'supervielle.consult_scope' => 'boton-pago.consultar',
            'supervielle.username' => 'fake-user', 'supervielle.password' => 'fake-password',
            'supervielle.client_id' => 'fake-client', 'supervielle.client_secret' => 'fake-secret',
            'supervielle.ibm_client_id' => 'fake-ibm', 'supervielle.agreement' => '123',
            'supervielle.publication_type' => 'Deuda', 'supervielle.modality' => 'Cerrada',
            'supervielle.forwarded_host' => null, 'supervielle.forwarded_for' => null,
            'supervielle.certificate' => null, 'supervielle.private_key' => null, 'supervielle.ca_bundle' => null,
            'logging.channels.supervielle_reconciliation.driver' => 'null',
            'logging.channels.supervielle_webhook.driver' => 'null',
        ]);
        foreach ([self::HASH, self::OTHER] as $index => $hash) {
            $attempt = $index === 0 ? '22222222-2222-4222-8222-222222222222' : '44444444-4444-4444-8444-444444444444';
            app(SuperviellePublicationStore::class)->begin([
                'id' => $attempt, 'student_id' => (string) (11 + $index), 'amount' => '22.00', 'due_date' => '2026-12-01',
            ]);
            app(SuperviellePublicationStore::class)->complete($attempt, $hash, 'https://recaudaciones.supervielle.com.ar/publicacion/'.$hash);
            $this->states[$hash] = [
                'convenio' => 123, 'importe1' => 22.00,
                'identificadores' => ['cod_alumno|'.(11 + $index), 'uuid|'.$attempt],
                'pagos' => [['id_pago' => 456 + $index, 'id_estado_pago' => 1 + $index,
                    'id_medio_pago' => 0, 'medio_pago' => 'ModoQrPct', 'importe' => 22.00, 'fecha' => '2026-11-30T13:37:05']],
            ];
        }
        $this->mock(SuperviellePaymentPoster::class)->shouldReceive('post')->andReturnUsing(function ($publication, $payment) {
            if ($this->failFirst && strtolower($publication->hash) === self::HASH) {
                throw new \RuntimeException('PRIVATE SQL failure');
            }
            $this->posted[] = $publication->attempt_id;
            // Mirror the supplied SP's student/UUID lookup rather than assuming a unique constraint.
            if (! DB::table('fake_receipts')->where('student_id', $publication->student_id)
                ->where('uuid', 'like', '%'.$publication->attempt_id.'%')->exists()) {
                DB::table('fake_receipts')->insert(['uuid' => $publication->attempt_id,
                    'student_id' => $publication->student_id, 'amount' => $payment['amount']]);
            }
        });
    }

    private function row(string $hash = self::HASH, string $date = '2026-11-30T13:37:05'): array
    {
        // APIBANK manual pp14-15: rendition rows use fecha_pago/hash_publicacion (unlike /estado).
        return ['hash_publicacion' => $hash, 'fecha_pago' => $date, 'id_pago' => 456,
            'id_estado_pago' => 1, 'id_medio_pago' => 0, 'importe' => 22.00,
            'identificadores' => ['cod_alumno|11'], 'tipo_publicacion' => 'I'];
    }

    private function bank(array $pages, ?int $failPage = null): void
    {
        $this->failPage = $failPage;
        Http::fake(function ($request) use ($pages) {
            if ($request->url() === 'https://bank.example/token') {
                return Http::response(['access_token' => 'fake-token']);
            }
            if (str_contains($request->url(), '/rendiciones/pagos?')) {
                parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);

                return (int) $query['page'] === $this->failPage
                    ? Http::response('PRIVATE upstream failure', 503)
                    : Http::response($pages[(int) $query['page']] ?? []);
            }
            foreach ($this->states as $hash => $state) {
                if (str_ends_with($request->url(), '/'.$hash.'/estado')) {
                    return Http::response($state);
                }
            }
            throw new \RuntimeException('Unexpected HTTP request in isolated test');
        });
    }

    public function test_all_pages_and_duplicate_deliveries_use_the_existing_processor_without_duplicate_receipts(): void
    {
        $this->bank([1 => [$this->row()], 2 => [$this->row(), $this->row(self::OTHER)], 3 => []]);
        $this->artisan('supervielle:conciliar')->assertSuccessful();
        $this->assertCount(2, $this->posted);
        $this->assertSame(2, DB::table('fake_receipts')->count());
        $this->assertSame(2, DB::table('web_supervielle_publications')->where('status', 'IMPUTADO')->count());
        Http::assertSent(function ($request) {
            if (! str_contains($request->url(), '/rendiciones/pagos?')) {
                return false;
            }
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);

            return $query === ['fecha_desde' => '2026-11-27', 'fecha_hasta' => '2026-12-01', 'page' => '3', 'count' => '50'];
        });
        $this->artisan('supervielle:conciliar')->assertSuccessful();
        $this->getJson(route('supervielle.webhook', ['hash' => self::HASH]))->assertOk()->assertJsonPath('result', 'already_posted');
        $this->assertCount(5, $this->posted);
        $this->assertSame(2, DB::table('fake_receipts')->count());
    }

    public function test_exact_72_hour_boundary_is_filtered_locally_including_offsets(): void
    {
        $this->bank([1 => [
            $this->row(self::OTHER, '2026-11-27T13:39:59'),
            $this->row(self::OTHER, '2026-11-30T13:40:01'),
            $this->row(self::OTHER, '2026-12-01T00:00:00'),
            $this->row(self::HASH, '2026-11-27T16:40:00Z'),
        ]]);
        $this->artisan('supervielle:conciliar')->assertSuccessful();
        $this->assertCount(1, $this->posted);
        $this->assertSame('PENDIENTE', DB::table('web_supervielle_publications')->where('hash', self::OTHER)->value('status'));
    }

    public function test_dry_run_lists_candidates_without_state_requests_or_database_changes(): void
    {
        config(['supervielle.reconciliation_enabled' => false, 'supervielle.webhook_log_only' => true]);
        DB::table('web_supervielle_publications')->update(['next_check_at' => now()->subDay()]);
        $before = DB::table('web_supervielle_publications')->get()->toJson();
        $this->bank([1 => [$this->row()]]);
        $this->artisan('supervielle:conciliar --dry-run')->assertSuccessful();
        $this->assertSame($before, DB::table('web_supervielle_publications')->get()->toJson());
        $this->assertSame([], $this->posted);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/estado'));
    }

    public function test_guards_and_invalid_hours_block_processing_without_http(): void
    {
        config(['supervielle.reconciliation_enabled' => false]);
        $this->artisan('supervielle:conciliar')->assertFailed();
        config(['supervielle.reconciliation_enabled' => true, 'supervielle.webhook_log_only' => true]);
        $this->artisan('supervielle:conciliar')->assertFailed();
        config(['supervielle.webhook_log_only' => false, 'eureka.client_id' => 'ifesnqn']);
        $this->artisan('supervielle:conciliar --dry-run')->assertFailed();
        config(['eureka.client_id' => 'isi']);
        foreach (['0', '-1', '8761', 'text'] as $hours) {
            $this->artisan('supervielle:conciliar', ['--hours' => $hours])->assertFailed();
        }
        Http::assertNothingSent();
    }

    public function test_sp_failure_does_not_stop_other_payments_and_next_run_recovers_with_same_uuid(): void
    {
        $this->bank([1 => [$this->row(), $this->row(self::OTHER)]]);
        $this->failFirst = true;
        $this->artisan('supervielle:conciliar')->assertFailed();
        $this->assertCount(1, $this->posted);
        $this->assertSame('stored_procedure: RuntimeException', DB::table('web_supervielle_publications')->where('hash', self::HASH)->value('last_error'));
        $this->failFirst = false;
        $this->artisan('supervielle:conciliar')->assertSuccessful();
        $this->assertSame(2, DB::table('fake_receipts')->count());
        $this->assertNull(DB::table('web_supervielle_publications')->where('hash', self::HASH)->value('last_error'));
    }

    public function test_page_failure_preserves_prior_postings_and_restarts_from_first_page_next_run(): void
    {
        $pages = [1 => [$this->row()], 2 => [$this->row(self::OTHER)]];
        $this->bank($pages, 2);
        $this->artisan('supervielle:conciliar')->assertFailed();
        $this->assertCount(1, $this->posted);
        $this->failPage = null;
        $this->artisan('supervielle:conciliar')->assertSuccessful();
        $this->assertCount(3, $this->posted);
        $this->assertSame(2, DB::table('fake_receipts')->count());
    }

    public function test_invalid_unknown_and_wrong_identity_rows_never_post_but_do_not_block_valid_payments(): void
    {
        $this->states[self::OTHER]['identificadores'] = ['cod_alumno|999'];
        $this->bank([1 => [
            $this->row('not-a-uuid'), $this->row(self::OTHER, '2026-11-30T99:00:00'),
            $this->row('55555555-5555-4555-8555-555555555555'),
            $this->row(self::OTHER), $this->row(),
        ]]);
        $this->artisan('supervielle:conciliar')->assertFailed();
        $this->assertCount(1, $this->posted);
        $this->assertSame('PENDIENTE', DB::table('web_supervielle_publications')->where('hash', self::OTHER)->value('status'));
    }

    public function test_reversals_are_reviewed_and_not_reposted(): void
    {
        $this->bank([1 => [$this->row()]]);
        $this->artisan('supervielle:conciliar')->assertSuccessful();
        $this->states[self::HASH]['pagos'][0]['id_estado_pago'] = 4;
        $this->artisan('supervielle:conciliar')->assertFailed();
        $this->assertCount(1, $this->posted);
        $this->assertSame(1, DB::table('web_supervielle_publications')->where('hash', self::HASH)->value('needs_review'));
    }

    public function test_repeated_page_is_reported_instead_of_looping_or_claiming_success(): void
    {
        $this->bank([1 => [$this->row()], 2 => [$this->row()]]);
        $this->artisan('supervielle:conciliar')->assertFailed();
        $this->assertCount(1, $this->posted);
    }

    public function test_overlapping_manual_run_is_skipped_without_http(): void
    {
        $lock = Cache::lock('supervielle:isi:reconciliation:123', 3600);
        $lock->get();
        try {
            $this->artisan('supervielle:conciliar')->assertSuccessful();
            Http::assertNothingSent();
        } finally {
            $lock->release();
        }
    }

    public function test_old_failed_payment_is_retried_outside_rendition_window_and_after_sp_recovery(): void
    {
        DB::table('web_supervielle_publications')->where('hash', self::HASH)->update([
            'created_at' => now()->subDays(10), 'next_check_at' => now()->subDays(4),
            'last_error' => 'stored_procedure: RuntimeException',
        ]);
        $this->states[self::HASH]['pagos'][0]['fecha'] = '2026-11-20T12:00:00';
        $this->bank([]);
        $this->failFirst = true;
        $this->artisan('supervielle:conciliar')->assertFailed();
        $this->assertSame([], $this->posted);
        $this->assertSame('PENDIENTE', DB::table('web_supervielle_publications')->where('hash', self::HASH)->value('status'));
        $this->assertSame('2026-11-30 13:45:00', DB::table('web_supervielle_publications')->where('hash', self::HASH)->value('next_check_at'));
        // Keep the unrelated fixture out of this recovery test.
        DB::table('web_supervielle_publications')->where('hash', self::OTHER)->update(['next_check_at' => null]);
        $this->travel(20)->minutes();
        $this->failFirst = false;
        $this->artisan('supervielle:conciliar')->assertSuccessful();
        $this->assertSame(['22222222-2222-4222-8222-222222222222'], $this->posted);
        $row = DB::table('web_supervielle_publications')->where('hash', self::HASH)->first();
        $this->assertSame('IMPUTADO', $row->status);
        $this->assertNull($row->last_error);
        $this->assertNull($row->next_check_at);
        $this->assertSame(1, DB::table('fake_receipts')->count());
    }

    public function test_pending_pass_still_runs_when_rendition_endpoint_fails(): void
    {
        DB::table('web_supervielle_publications')->where('hash', self::HASH)->update(['next_check_at' => now()->subDays(4)]);
        $this->bank([], 1);
        // Failure remains visible despite successfully recovering a known payment through /estado.
        $this->artisan('supervielle:conciliar')->assertFailed();
        $this->assertCount(1, $this->posted);
        $this->assertSame('IMPUTADO', DB::table('web_supervielle_publications')->where('hash', self::HASH)->value('status'));
    }

    public function test_hash_already_attempted_in_renditions_is_not_attempted_again_in_pending_pass(): void
    {
        DB::table('web_supervielle_publications')->where('hash', self::HASH)->update(['next_check_at' => now()->subDay()]);
        $this->bank([1 => [$this->row()]]);
        $lock = Cache::lock('supervielle:isi:webhook:'.self::HASH, 600);
        $lock->get();
        try {
            // Busy leaves next_check_at due; the in-run deduplication must still exclude it.
            $this->artisan('supervielle:conciliar')
                ->expectsOutputToContain('"busy":1,"errors":0,"retry_candidates":0,"retry_processed":0')->assertFailed();
            $this->assertSame([], $this->posted);
            Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/estado'));
        } finally {
            $lock->release();
        }
    }

    public function test_pending_pass_excludes_reviewed_posted_unknown_hash_other_tenants_and_not_due_rows(): void
    {
        $original = (array) DB::table('web_supervielle_publications')->where('hash', self::HASH)->first();
        foreach ([
            ['needs_review' => true], ['status' => 'IMPUTADO'], ['hash' => null],
            ['client' => 'ifesnqn'], ['agreement' => '999'], ['next_check_at' => null],
            ['next_check_at' => now()->addHour()],
        ] as $changes) {
            DB::table('web_supervielle_publications')->insert(array_replace($original, [
                'attempt_id' => (string) Str::uuid(), 'hash' => (string) Str::uuid(), 'next_check_at' => now()->subDay(),
            ], $changes));
        }
        $this->bank([]);
        $this->artisan('supervielle:conciliar')->assertSuccessful();
        $this->assertSame([], $this->posted);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/estado'));
    }

    public function test_pending_batch_is_bounded_and_oldest_checks_have_priority(): void
    {
        $original = (array) DB::table('web_supervielle_publications')->where('hash', self::HASH)->first();
        $hashes = [];
        for ($i = 0; $i < 52; $i++) {
            $hash = $hashes[] = (string) Str::uuid();
            $attempt = (string) Str::uuid();
            DB::table('web_supervielle_publications')->insert(array_replace($original, [
                'attempt_id' => $attempt, 'hash' => $hash,
                'next_check_at' => now()->subHours(2)->addMinutes($i),
            ]));
            $state = $this->states[self::HASH];
            $state['identificadores'] = ['cod_alumno|11', 'uuid|'.$attempt];
            $state['pagos'][0]['id_pago'] = 1000 + $i;
            $this->states[$hash] = $state;
        }
        $this->bank([]);
        $this->artisan('supervielle:conciliar')->assertSuccessful();
        $this->assertCount(50, $this->posted);
        $this->assertSame(50, DB::table('web_supervielle_publications')->whereIn('hash', array_slice($hashes, 0, 50))->where('status', 'IMPUTADO')->count());
        $this->assertSame(2, DB::table('web_supervielle_publications')->whereIn('hash', array_slice($hashes, 50))->where('status', 'PENDIENTE')->count());
        $this->artisan('supervielle:conciliar')->assertSuccessful();
        $this->assertCount(52, $this->posted);
    }

    public function test_successful_checks_without_paid_money_are_spaced_by_publication_age(): void
    {
        $this->states[self::HASH]['pagos'] = [];
        $this->states[self::OTHER]['pagos'][0]['id_estado_pago'] = 3;
        DB::table('web_supervielle_publications')->where('hash', self::HASH)->update([
            'created_at' => now()->subDays(2), 'next_check_at' => now()->subDay(),
        ]);
        DB::table('web_supervielle_publications')->where('hash', self::OTHER)->update([
            'created_at' => now()->subDays(8), 'next_check_at' => now()->subDay(),
        ]);
        $this->bank([]);
        $this->artisan('supervielle:conciliar')->assertSuccessful();
        $this->assertSame('2026-11-30 19:40:00', DB::table('web_supervielle_publications')->where('hash', self::HASH)->value('next_check_at'));
        $this->assertSame('2026-12-01 13:40:00', DB::table('web_supervielle_publications')->where('hash', self::OTHER)->value('next_check_at'));
        $this->assertSame([], $this->posted);
        $this->travel(20)->minutes();
        $this->artisan('supervielle:conciliar')->assertSuccessful();
        $this->assertCount(2, Http::recorded(fn ($request) => str_ends_with($request->url(), '/estado')));
    }

    public function test_schedule_runs_every_twenty_minutes_with_guards_and_overlap_protection(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains($event->command ?? '', 'supervielle:conciliar'));
        $this->assertNotNull($event);
        $this->assertSame('*/20 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue(ReconcileSuperviellePayments::enabled());
        $this->assertTrue($event->filtersPass(app()));
        config(['supervielle.reconciliation_enabled' => false]);
        $this->assertFalse($event->filtersPass(app()));
    }
}
