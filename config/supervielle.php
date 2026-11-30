<?php

return [
    // Web payment availability is controlled by the environment, not the institution name.
    'enabled' => strtoupper(trim((string) env('EURE_SUPERVIELLE', 'N'))) === 'S',
    'test_mode' => env('EURE_SUPERVIELLE_TEST_MODE', false),
    'test_logins' => array_values(array_filter(array_map('trim', explode(',', (string) env(
        'EURE_SUPERVIELLE_TEST_LOGINS', ''
    ))), static fn (string $login): bool => $login !== '')),
    // Log-only reception needs no SQL. Generating a button always requires the publications table.
    // Full processing additionally calls dbo.SP_WEB_CobroWeb.
    'webhook_enabled' => env('EURE_SUPERVIELLE_WEBHOOK_ENABLED', false),
    'webhook_log_only' => env('EURE_SUPERVIELLE_WEBHOOK_LOG_ONLY', false),
    'consult_scope' => env('EURE_SUPERVIELLE_CONSULT_SCOPE', 'boton-pago.consultar'),
    'reconciliation_enabled' => env('EURE_SUPERVIELLE_BARRIDO_ENABLED', false),
    // When omitted, derive /rendiciones/pagos from the configured publication endpoint.
    'payments_url' => env('EURE_SUPERVIELLE_PAGOS_URL'),
    'payments_scope' => env('EURE_SUPERVIELLE_PAGOS_SCOPE', 'boton-pago.consultar'),
    'token_url' => env('EURE_SUPERVIELLE_TOKEN_URL'),
    'publication_url' => env('EURE_SUPERVIELLE_PUBLICACION_URL'),
    'username' => env('EURE_SUPERVIELLE_USERNAME'),
    'password' => env('EURE_SUPERVIELLE_PASSWORD'),
    'client_id' => env('EURE_SUPERVIELLE_CLIENT_ID'),
    'client_secret' => env('EURE_SUPERVIELLE_CLIENT_SECRET'),
    'ibm_client_id' => env('EURE_SUPERVIELLE_IBM_CLIENT_ID'),
    'forwarded_host' => env('EURE_SUPERVIELLE_FORWARDED_HOST'),
    'forwarded_for' => env('EURE_SUPERVIELLE_FORWARDED_FOR'),
    'agreement' => env('EURE_SUPERVIELLE_CONVENIO'),
    'publication_type' => env('EURE_SUPERVIELLE_TIPO_PUBLICACION', 'Deuda'),
    'modality' => env('EURE_SUPERVIELLE_MODALIDAD', 'Cerrada'),
    'scope' => env('EURE_SUPERVIELLE_SCOPE', 'boton-pago.publicar'),
    'timeout' => (int) env('EURE_SUPERVIELLE_TIMEOUT_SECONDS', 30),
    'expires_after_days' => (int) env('EURE_SUPERVIELLE_VENCIMIENTO_DIAS', 1),
    'certificate' => env('EURE_SUPERVIELLE_CERT_PATH'),
    'ca_bundle' => env('EURE_SUPERVIELLE_CA_BUNDLE'),
    'private_key' => env('EURE_SUPERVIELLE_KEY_PATH'),
    'private_key_password' => env('EURE_SUPERVIELLE_KEY_PASSWORD'),
    'checkout_hosts' => array_filter(array_map('trim', explode(',', env(
        'EURE_SUPERVIELLE_CHECKOUT_HOSTS', 'recaudaciones.supervielle.com.ar'
    )))),
];
