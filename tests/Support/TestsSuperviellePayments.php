<?php

namespace Tests\Support;

use App\Support\SuperviellePublicationStore;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

trait TestsSuperviellePayments
{
    private function supervielleSettings(): void
    {
        SupervielleTestSchema::create();
        config([
            'eureka.client_id' => 'isi', 'supervielle.enabled' => true,
            'supervielle.token_url' => 'https://bank.example/token',
            'supervielle.publication_url' => 'https://bank.example/publication',
            'supervielle.username' => 'test-user', 'supervielle.password' => 'test-secret',
            'supervielle.client_id' => 'test-client', 'supervielle.client_secret' => 'test-client-secret',
            'supervielle.ibm_client_id' => 'test-ibm', 'supervielle.agreement' => 123,
            'supervielle.forwarded_host' => null, 'supervielle.forwarded_for' => null,
            'supervielle.certificate' => null, 'supervielle.private_key' => null,
            'supervielle.publication_type' => 'Deuda', 'supervielle.modality' => 'Cerrada',
            'supervielle.scope' => 'boton-pago.publicar', 'supervielle.expires_after_days' => 1,
            'supervielle.checkout_hosts' => ['recaudaciones.supervielle.com.ar'],
        ]);
        $this->travelTo(Carbon::parse('2026-11-04 15:00:00', 'America/Argentina/Buenos_Aires'));
        $this->actingAs($this->user);
    }

    private function prepareSupervielle(string $amount = '1234,50'): string
    {
        $response = $this->post(route('family.supervielle.prepare'), [
            'alumno' => 11, 'importe' => $amount, 'metodo' => 'supervielle',
        ])->assertRedirect();

        return $response->headers->get('Location');
    }

    private function fakeSupervielleSuccess(): string
    {
        $hash = '11111111-1111-4111-8111-111111111111';
        $url = 'https://recaudaciones.supervielle.com.ar/publicacion/'.$hash;
        Http::fake([
            'bank.example/token' => Http::response(['access_token' => 'test-access-token']),
            'bank.example/publication' => Http::response(['hash' => $hash, 'link_de_pago' => $url, 'errores' => []], 201),
        ]);

        return $url;
    }

    public function test_payment_buttons_follow_all_flag_combinations_for_each_institution(): void
    {
        $this->supervielleSettings();
        $database = \Mockery::mock(DB::getFacadeRoot());
        DB::swap($database);
        $database->shouldReceive('select')->with('DECLARE @EureFechaHasta smalldatetime; SET @EureFechaHasta = CONVERT(smalldatetime, ?, 121); exec SP_WEB_CTACTE @CodAlumno = ?, @FechaDesde = ?, @FechaHasta = @EureFechaHasta;', \Mockery::any())->times(16)->andReturn([]);
        foreach (['isi', 'ifesnqn'] as $client) {
            config(['eureka.client_id' => $client]);
            for ($flags = 0; $flags < 8; $flags++) {
                $supervielle = (bool) ($flags & 1);
                $tic = (bool) ($flags & 2);
                $mp = (bool) ($flags & 4);
                config(['supervielle.enabled' => $supervielle]);
                $this->withFinancePaymentSettings($tic, $mp, function () use ($supervielle, $tic, $mp) {
                    $expected = array_keys(array_filter(['supervielle' => $supervielle, 'pagostic' => $tic, 'mercadopago' => $mp]));
                    $response = $this->inertiaHome('/cc/11')->assertOk()
                        ->assertJsonPath('props.account.payment.url', route('cc.pagar'));
                    $this->assertSame($expected, array_column($response->json('props.account.payment.methods'), 'id'));
                    foreach (array_diff(['supervielle', 'pagostic', 'mercadopago'], $expected) as $method) {
                        $this->post('/cc/pagar', ['alumno' => 11, 'importe' => '100', 'metodo' => $method])->assertForbidden();
                    }
                });
            }
        }
        Http::assertNothingSent();
    }

    public function test_supervielle_confirmation_does_not_publish_and_preserves_amount_on_validation_error(): void
    {
        $this->supervielleSettings();
        $location = $this->prepareSupervielle();
        $this->inertiaHome($location)->assertOk()->assertJsonPath('component', 'family/SuperviellePayment')
            ->assertJsonPath('props.payment.amount', 1234.5)->assertJsonPath('props.payment.dueDate', '2026-11-05')
            ->assertJsonPath('props.payment.canContinue', true);
        $this->assertSame($location, $this->prepareSupervielle('1234.50'));
        foreach (['0', '-1', '1.234,50', 'texto', '1e3', '0,001', '10000000000', ''] as $amount) {
            $this->from('/cc/11')->post(route('family.supervielle.prepare'), [
                'alumno' => 11, 'importe' => $amount, 'metodo' => 'supervielle',
            ])->assertRedirect('/cc/11')->assertSessionHasErrors('importe');
        }
        Http::assertNothingSent();
    }

    public function test_supervielle_test_mode_filters_buttons_by_exact_login_without_changing_other_methods(): void
    {
        $this->supervielleSettings();
        config(['supervielle.test_mode' => true, 'supervielle.test_logins' => ['29648818']]);
        $database = \Mockery::mock(DB::getFacadeRoot());
        DB::swap($database);
        $database->shouldReceive('select')->with('DECLARE @EureFechaHasta smalldatetime; SET @EureFechaHasta = CONVERT(smalldatetime, ?, 121); exec SP_WEB_CTACTE @CodAlumno = ?, @FechaDesde = ?, @FechaHasta = @EureFechaHasta;', \Mockery::any())->times(6)->andReturn([]);
        $this->withFinancePaymentSettings(true, true, function () {
            foreach (['29648818', 'otro', '029648818', null] as $login) {
                $this->user->login = $login;
                $response = $this->inertiaHome('/cc/11')->assertOk();
                $expected = $login === '29648818' ? ['supervielle', 'pagostic', 'mercadopago'] : ['pagostic', 'mercadopago'];
                $this->assertSame($expected, array_column($response->json('props.account.payment.methods'), 'id'));
                $this->assertStringNotContainsString('29648818', $response->getContent());
            }
            config(['supervielle.test_mode' => false]);
            $response = $this->inertiaHome('/cc/11')->assertOk();
            $this->assertSame(['supervielle', 'pagostic', 'mercadopago'], array_column($response->json('props.account.payment.methods'), 'id'));
            config(['supervielle.enabled' => false]);
            $response = $this->inertiaHome('/cc/11')->assertOk();
            $this->assertSame(['pagostic', 'mercadopago'], array_column($response->json('props.account.payment.methods'), 'id'));
        });
        Http::assertNothingSent();
    }

    public function test_supervielle_test_mode_blocks_direct_urls_and_revokes_existing_attempts(): void
    {
        $this->supervielleSettings();
        $this->user->login = '29648818';
        config(['supervielle.test_mode' => true, 'supervielle.test_logins' => ['29648818']]);
        $location = $this->prepareSupervielle();
        foreach ([['otro'], []] as $allowed) {
            config(['supervielle.test_logins' => $allowed]);
            foreach (['cc.pagar', 'family.supervielle.prepare'] as $route) {
                $this->post(route($route), [
                    'alumno' => 11, 'importe' => '1234,50', 'metodo' => 'supervielle',
                    // A supplied login cannot replace the authenticated identity.
                    'login' => 'otro',
                ])->assertForbidden();
            }
            $this->get($location)->assertForbidden();
            $this->post($location)->assertForbidden();
        }
        Http::assertNothingSent();
    }

    public function test_supervielle_test_login_can_publish_without_email_or_sms(): void
    {
        $this->supervielleSettings();
        $this->user->login = '29648818';
        config(['supervielle.test_mode' => true, 'supervielle.test_logins' => ['29648818']]);
        $url = $this->fakeSupervielleSuccess();
        $response = $this->post(route('cc.pagar'), [
            'alumno' => 11, 'importe' => '1234,50', 'metodo' => 'supervielle',
        ])->assertRedirect();
        $location = $response->headers->get('Location');
        $this->inertiaHome($location)->assertOk()->assertJsonPath('props.payment.canContinue', true);
        $this->post($location)->assertRedirect($url);
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->url() === 'https://bank.example/publication'
            && ! isset($request['mail']) && ! isset($request['celular']));
    }

    public function test_disabling_supervielle_blocks_new_and_existing_payment_routes(): void
    {
        $this->supervielleSettings();
        $location = $this->prepareSupervielle();
        config(['supervielle.enabled' => false]);
        $this->post(route('family.supervielle.prepare'), [
            'alumno' => 11, 'importe' => '1234,50', 'metodo' => 'supervielle',
        ])->assertForbidden();
        $this->post(route('cc.pagar'), [
            'alumno' => 11, 'importe' => '1234,50', 'metodo' => 'supervielle',
        ])->assertForbidden();
        $this->get($location)->assertForbidden();
        $this->post($location)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_supervielle_missing_method_is_displayed_on_return_to_the_account(): void
    {
        $this->supervielleSettings();
        $this->from('/cc/11')->post(route('family.supervielle.prepare'), [
            'alumno' => 11, 'importe' => '1234,50', 'metodo' => '',
        ])->assertRedirect('/cc/11')->assertSessionHasErrors('metodo');
        $database = \Mockery::mock(DB::getFacadeRoot());
        DB::swap($database);
        $database->shouldReceive('select')->with('DECLARE @EureFechaHasta smalldatetime; SET @EureFechaHasta = CONVERT(smalldatetime, ?, 121); exec SP_WEB_CTACTE @CodAlumno = ?, @FechaDesde = ?, @FechaHasta = @EureFechaHasta;', \Mockery::any())->once()->andReturn([]);
        $this->inertiaHome('/cc/11')->assertOk()
            ->assertJsonPath('props.account.payment.error', 'No recibimos un medio de pago válido. Volvé a seleccionar Pagar con Supervielle.')
            ->assertJsonPath('props.account.payment.suggestedAmount', '1234,50');
        Http::assertNothingSent();
    }

    public function test_supervielle_publishes_only_confirmed_server_values_and_reuses_the_link(): void
    {
        $this->supervielleSettings();
        $url = $this->fakeSupervielleSuccess();
        $location = $this->prepareSupervielle();
        $this->post($location, ['importe' => '1', 'alumno' => 14, 'due_date' => '2099-01-01'])->assertRedirect($url);
        $this->post($location)->assertRedirect($url);
        $this->assertSame($location, $this->prepareSupervielle());
        $this->inertiaHome($location)->assertOk()->assertJsonPath('props.payment.published', true);
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->url() === 'https://bank.example/publication'
            && $request->hasHeader('Authorization', 'Bearer test-access-token')
            && $request->hasHeader('X-Ibm-Client-Id', 'test-ibm')
            && $request['importe1'] === 1234.5 && $request['convenio'] === 123
            && $request['fecha_vencimiento1'] === '2026-11-05'
            && $request['tipo_publicacion'] === 'Deuda' && $request['modalidad'] === 'Cerrada'
            && in_array('cod_alumno|11', $request['identificadores'], true)
            && ! isset($request['mail']) && ! isset($request['celular']));
        $this->assertStringNotContainsString('test-secret', $this->inertiaHome($location)->getContent());
    }

    public function test_supervielle_return_shows_existing_link_and_resumes_without_republishing(): void
    {
        $this->supervielleSettings();
        $url = $this->fakeSupervielleSuccess();
        $location = $this->prepareSupervielle();
        $this->post($location)->assertRedirect($url);
        $this->inertiaHome($location)->assertOk()
            ->assertJsonPath('props.payment.published', true)
            ->assertJsonPath('props.payment.paymentStatus', 'pending')
            ->assertJsonPath('props.payment.paymentsUrl', route('pagos.indexA', 11))
            ->assertJsonPath('props.payment.canContinue', true);
        $this->post($location)->assertRedirect($url);
        $this->assertSame(1, DB::table('web_supervielle_publications')->count());
        Http::assertSentCount(2);
    }

    public function test_supervielle_return_reads_verified_status_and_blocks_reopening_paid_or_reviewed_links(): void
    {
        $this->supervielleSettings();
        $url = $this->fakeSupervielleSuccess();
        $location = $this->prepareSupervielle();
        $this->post($location)->assertRedirect($url);
        foreach ([
            ['PENDIENTE', 1, false, 'processing'],
            ['PENDIENTE', 2, false, 'processing'],
            ['IMPUTADO', 1, false, 'recorded'],
            ['IMPUTADO', 4, true, 'review'],
        ] as [$status, $bankStatus, $review, $expected]) {
            DB::table('web_supervielle_publications')->update([
                'status' => $status, 'bank_status' => $bankStatus, 'needs_review' => $review,
            ]);
            $this->inertiaHome($location)->assertOk()
                ->assertJsonPath('props.payment.published', true)
                ->assertJsonPath('props.payment.paymentStatus', $expected)
                ->assertJsonPath('props.payment.canContinue', false);
            // A stale page's POST must also stay on the site's status page.
            $this->post($location)->assertRedirect($location);
        }
        Http::assertSentCount(2);
    }

    public function test_supervielle_received_payment_shows_bank_amount_and_date_even_after_link_expiry(): void
    {
        $this->supervielleSettings();
        $url = $this->fakeSupervielleSuccess();
        $location = $this->prepareSupervielle('21,00');
        $this->post($location)->assertRedirect($url);
        $this->inertiaHome($location)->assertOk()->assertJsonPath('props.payment.receipt', null);
        DB::table('web_supervielle_publications')->update([
            'status' => 'IMPUTADO', 'bank_status' => 1,
            'paid_amount' => '21.00', 'paid_at' => '2026-11-04 15:12:30', 'posted_at' => now(),
        ]);
        $this->travelTo(Carbon::parse('2026-11-06 12:00:00', 'America/Argentina/Buenos_Aires'));
        $this->inertiaHome($location)->assertOk()
            ->assertJsonPath('props.payment.paymentStatus', 'recorded')
            ->assertJsonPath('props.payment.receipt.amount', 21)
            ->assertJsonPath('props.payment.receipt.paidAt', '2026-11-04T15:12:30-03:00')
            ->assertJsonPath('props.payment.error', null)
            ->assertJsonPath('props.payment.canContinue', false);
        $this->post($location)->assertRedirect($location);
        // A later reversal/review must no longer display a received-payment summary.
        DB::table('web_supervielle_publications')->update(['needs_review' => true]);
        $this->inertiaHome($location)->assertOk()
            ->assertJsonPath('props.payment.paymentStatus', 'review')
            ->assertJsonPath('props.payment.receipt', null);
        Http::assertSentCount(2);
    }

    public function test_supervielle_return_with_unavailable_ledger_does_not_reopen_bank(): void
    {
        $this->supervielleSettings();
        $url = $this->fakeSupervielleSuccess();
        $location = $this->prepareSupervielle();
        $this->post($location)->assertRedirect($url);
        DB::table('web_supervielle_publications')->delete();
        foreach ([false, true] as $dropTable) {
            if ($dropTable) {
                Schema::drop('web_supervielle_publications');
            }
            $this->inertiaHome($location)->assertOk()
                ->assertJsonPath('props.payment.paymentStatus', 'unavailable')
                ->assertJsonPath('props.payment.canContinue', false);
            $this->post($location)->assertRedirect($location);
        }
        Http::assertSentCount(2);
    }

    public function test_supervielle_expired_published_link_still_shows_return_options_without_resuming(): void
    {
        $this->supervielleSettings();
        $url = $this->fakeSupervielleSuccess();
        $location = $this->prepareSupervielle();
        $this->post($location)->assertRedirect($url);
        $this->travelTo(Carbon::parse('2026-11-06 12:00:00', 'America/Argentina/Buenos_Aires'));
        $this->inertiaHome($location)->assertOk()
            ->assertJsonPath('props.payment.published', true)
            ->assertJsonPath('props.payment.canContinue', false)
            ->assertJsonPath('props.payment.error', 'El enlace venció. Si ya pagaste, revisá Mis pagos antes de generar otro enlace.');
        $this->post($location)->assertRedirect($location);
        Http::assertSentCount(2);
    }

    public function test_supervielle_authorizes_institution_student_user_and_current_relationship(): void
    {
        $this->supervielleSettings();
        $location = $this->prepareSupervielle();
        $this->post(route('family.supervielle.prepare'), ['alumno' => 14, 'importe' => '100', 'metodo' => 'supervielle'])->assertForbidden();
        config(['eureka.client_id' => 'ifesnqn']);
        // An enabled institution can prepare its own payment, but cannot reuse another institution's attempt.
        $this->get($location)->assertStatus(410);
        $this->post($location)->assertStatus(410);
        $other = $this->post(route('cc.pagar'), ['alumno' => 11, 'importe' => '100', 'metodo' => 'supervielle'])->assertRedirect();
        $this->inertiaHome($other->headers->get('Location'))->assertOk()->assertJsonPath('props.payment.canContinue', true);
        config(['eureka.client_id' => 'isi']);
        $id = basename($location);
        $data = Cache::get('supervielle:isi:attempt:'.$id);
        Cache::put('supervielle:isi:attempt:'.$id, array_merge($data, ['user_id' => '999']), 60);
        $this->get($location)->assertForbidden();
        $this->post($location)->assertForbidden();
        Cache::put('supervielle:isi:attempt:'.$id, $data, 60);
        DB::table('Alumnos')->where('Cod_Alumno', 11)->update(['Responsable1' => 8, 'Responsable2' => 8]);
        $this->post($location)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_supervielle_expired_or_missing_attempts_do_not_publish(): void
    {
        $this->supervielleSettings();
        $location = $this->prepareSupervielle();
        $this->travelTo(Carbon::parse('2026-11-05 00:00:00', 'America/Argentina/Buenos_Aires'));
        $this->post($location)->assertRedirect($location);
        $this->inertiaHome($location)->assertOk()->assertJsonPath('props.payment.canContinue', false);
        Cache::forget('supervielle:isi:attempt:'.basename($location));
        $this->post($location)->assertStatus(410);
        Http::assertNothingSent();
    }

    public function test_supervielle_ambiguous_response_is_not_republished_and_keeps_amount(): void
    {
        $this->supervielleSettings();
        Http::fake([
            'bank.example/token' => Http::response(['access_token' => 'test-token']),
            'bank.example/publication' => Http::failedConnection(),
        ]);
        $location = $this->prepareSupervielle();
        $this->post($location)->assertRedirect($location);
        $this->inertiaHome($location)->assertOk()->assertJsonPath('props.payment.amount', 1234.5)
            ->assertJsonPath('props.payment.canContinue', false);
        $this->post($location)->assertRedirect($location);
        $this->assertSame($location, $this->prepareSupervielle());
        $this->assertSame('uncertain', Cache::get('supervielle:isi:attempt:'.basename($location))['state']);
        $this->assertSame('PENDIENTE', DB::table('web_supervielle_publications')->value('status'));
        $this->assertSame('publication_uncertain', DB::table('web_supervielle_publications')->value('last_error'));
        $this->assertNull(DB::table('web_supervielle_publications')->value('hash'));
    }

    public function test_supervielle_rejection_keeps_confirmation_and_hides_bank_response(): void
    {
        $this->supervielleSettings();
        Http::fake([
            'bank.example/token' => Http::response(['access_token' => 'test-token']),
            'bank.example/publication' => Http::response(['detalle' => 'PRIVATE bank details'], 400),
        ]);
        $location = $this->prepareSupervielle();
        $this->post($location)->assertRedirect($location);
        $response = $this->inertiaHome($location)->assertOk()->assertJsonPath('props.payment.canContinue', false)
            ->assertJsonPath('props.payment.amount', 1234.5);
        $this->assertNotEmpty($response->json('props.payment.error'));
        $this->assertStringNotContainsString('PRIVATE', $response->getContent());
        $this->post($location)->assertRedirect($location);
        Http::assertSentCount(2);
    }

    public function test_supervielle_token_error_disables_confirmation_and_prevents_resubmitting(): void
    {
        $this->supervielleSettings();
        Http::fake(['bank.example/token' => Http::response(['error' => 'invalid_grant'], 401)]);
        $location = $this->prepareSupervielle();
        $this->post($location)->assertRedirect($location);
        $this->inertiaHome($location)->assertOk()
            ->assertJsonPath('props.payment.canContinue', false)
            ->assertJsonPath('props.payment.error', 'No pudimos conectar con Supervielle. Intentá más tarde.');
        $this->post($location)->assertRedirect($location);
        Http::assertSentCount(1);
    }

    public function test_supervielle_webhook_mode_persists_publication_before_redirecting(): void
    {
        $this->supervielleSettings();
        config(['supervielle.webhook_enabled' => true]);
        $url = $this->fakeSupervielleSuccess();
        $location = $this->prepareSupervielle();
        $this->post($location)->assertRedirect($url);
        $record = DB::table('web_supervielle_publications')->first();
        $this->assertSame(basename($location), $record->attempt_id);
        $this->assertSame('11111111-1111-4111-8111-111111111111', $record->hash);
        $this->assertSame('11', $record->student_id);
        $this->assertSame('123', $record->agreement);
        $this->assertSame('PENDIENTE', $record->status);
        $this->assertSame($url, $record->payment_url);
        $this->assertNotNull($record->next_check_at);
        $this->post($location)->assertRedirect($url);
        $this->assertSame(1, DB::table('web_supervielle_publications')->count());
        Http::assertSentCount(2);
    }

    public function test_supervielle_webhook_mode_requires_storage_before_calling_bank(): void
    {
        $this->supervielleSettings();
        Schema::drop('web_supervielle_publications');
        config(['supervielle.webhook_enabled' => true]);
        $location = $this->prepareSupervielle();
        $this->post($location)->assertRedirect($location);
        Http::assertNothingSent();
        $this->assertSame('uncertain', Cache::get('supervielle:isi:attempt:'.basename($location))['state']);
        $this->inertiaHome($location)->assertOk()->assertJsonPath('props.payment.canContinue', false);
    }

    public function test_supervielle_log_only_also_persists_the_publication(): void
    {
        $this->supervielleSettings();
        config(['supervielle.webhook_enabled' => true, 'supervielle.webhook_log_only' => true]);
        $url = $this->fakeSupervielleSuccess();
        $location = $this->prepareSupervielle();
        $this->post($location)->assertRedirect($url);
        $this->assertSame('PENDIENTE', DB::table('web_supervielle_publications')->value('status'));
        $this->assertSame($url, DB::table('web_supervielle_publications')->value('payment_url'));
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->url() === 'https://bank.example/publication'
            && ! isset($request['mail']) && ! isset($request['celular']));
    }

    public function test_supervielle_lock_blocks_double_submission_before_any_network_call(): void
    {
        $this->supervielleSettings();
        $location = $this->prepareSupervielle();
        $lock = Cache::lock('supervielle:isi:attempt:'.basename($location).':lock', 60);
        $this->assertTrue($lock->get());
        try {
            $this->post($location)->assertRedirect($location);
            Http::assertNothingSent();
        } finally {
            $lock->release();
        }
    }

    public function test_supervielle_known_bank_response_is_preserved_when_database_completion_fails(): void
    {
        $this->supervielleSettings();
        $this->partialMock(SuperviellePublicationStore::class)->shouldReceive('complete')
            ->once()->andThrow(new \RuntimeException('PRIVATE storage error'));
        $url = $this->fakeSupervielleSuccess();
        $location = $this->prepareSupervielle();
        $this->post($location)->assertRedirect($location);
        $attempt = Cache::get('supervielle:isi:attempt:'.basename($location));
        $this->assertSame('uncertain', $attempt['state']);
        $this->assertSame($url, $attempt['url']);
        $this->assertSame('11111111-1111-4111-8111-111111111111', $attempt['hash']);
        $this->assertSame('publication_storage_failed', DB::table('web_supervielle_publications')->value('last_error'));
        $this->inertiaHome($location)->assertOk()->assertJsonPath('props.payment.canContinue', false)->assertDontSee('PRIVATE');
        $this->post($location)->assertRedirect($location);
        Http::assertSentCount(2);
    }

    public function test_supervielle_does_not_publish_if_it_cannot_persist_the_sending_state(): void
    {
        $this->supervielleSettings();
        $location = $this->prepareSupervielle();
        $cache = \Mockery::mock(Cache::getFacadeRoot());
        Cache::swap($cache);
        $cache->shouldReceive('put')->with('supervielle:isi:attempt:'.basename($location),
            \Mockery::on(fn ($attempt) => $attempt['state'] === 'publishing'), \Mockery::any())->once()->andReturn(false);
        $this->post($location)->assertStatus(503);
        Http::assertNothingSent();
    }
}
