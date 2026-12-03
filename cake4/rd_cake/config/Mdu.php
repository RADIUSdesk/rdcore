<?php
declare(strict_types=1);

return [
    'Mdu' => [
        // Enforce HTTPS (directly or via trusted reverse-proxy X-Forwarded-Proto: https).
        // Set RADIUSDESK_MDU_REQUIRE_HTTPS=false only for isolated local/CI testing without TLS.
        'requireHttps' => filter_var(env('RADIUSDESK_MDU_REQUIRE_HTTPS', 'true'), FILTER_VALIDATE_BOOLEAN),
        'trustForwardedProto' => filter_var(env('RADIUSDESK_MDU_TRUST_PROXY_PROTO', 'true'), FILTER_VALIDATE_BOOLEAN),

        // Optional 32-byte key (raw, hex:..., or base64:...). Falls back to HKDF-SHA256 from Security::getSalt().
        'encryptionKey' => env('RADIUSDESK_MDU_ENCRYPTION_KEY', ''),

        // Optional JSON list of static service clients for bootstrap/CI environments.
        // Prefer DB-managed mdu_service_clients in production.
        'serviceClientsJson' => env('RADIUSDESK_MDU_SERVICE_TOKENS', ''),

        // PPSK generation & PermanentUsers defaults.
        'ppskLength' => (int)env('RADIUSDESK_MDU_PPSK_LENGTH', 16),
        'allowCallerProvidedPpsk' => filter_var(env('RADIUSDESK_MDU_ALLOW_CALLER_PPSK', 'false'), FILTER_VALIDATE_BOOLEAN),
        'defaultProfileId' => env('RADIUSDESK_MDU_DEFAULT_PROFILE_ID', null),
        'defaultProfileName' => env('RADIUSDESK_MDU_DEFAULT_PROFILE_NAME', null),

        // Asynchronous Wi-Fi revocation worker settings.
        'revocation' => [
            'leaseSeconds' => (int)env('RADIUSDESK_MDU_LEASE_SECONDS', 60),
            'maxRetries' => (int)env('RADIUSDESK_MDU_MAX_RETRIES', 5),
            'retryBackoffSeconds' => [5, 15, 30, 60, 120],
            'waitingReconcileSeconds' => (int)env('RADIUSDESK_MDU_WAITING_RECONCILE_SECONDS', 15),
            'radclientPath' => env('RADIUSDESK_RADCLIENT_PATH', '/usr/bin/radclient'),
            'coaTimeoutSeconds' => (int)env('RADIUSDESK_COA_TIMEOUT_SECONDS', 3),
            'coaRetries' => (int)env('RADIUSDESK_COA_RETRIES', 2),
            'defaultCoaPort' => (int)env('RADIUSDESK_COA_DEFAULT_PORT', 3799),
            // Disconnect-ACK alone is never sufficient proof of isolation without session stop or verified isolation.
            'requireSessionStopAfterAck' => true,
            // Optional OWPROV topology/disconnect endpoint when conditional discovery/delivery is enabled.
            'owprovBaseUrl' => env('RADIUSDESK_OWPROV_BASE_URL', ''),
            'owprovToken' => env('RADIUSDESK_OWPROV_TOKEN', ''),
        ],
    ],
];
