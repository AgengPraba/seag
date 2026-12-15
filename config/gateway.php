<?php

$keycloakBaseUrl = rtrim((string) env('KEYCLOAK_BASE_URL', 'https://sso.example.id'), '/');
$keycloakRealm = trim((string) env('KEYCLOAK_REALM', 'rsud-dev'), '/');

$parseCsv = static function (?string $value): array {
    if ($value === null || trim($value) === '') {
        return [];
    }

    return array_values(array_filter(
        array_map('trim', explode(',', $value)),
        static fn (string $item): bool => $item !== ''
    ));
};

return [
    'keycloak' => [
        'base_url' => $keycloakBaseUrl,
        'realm' => $keycloakRealm,
        'issuer' => "{$keycloakBaseUrl}/realms/{$keycloakRealm}",
        'client_id' => env('KEYCLOAK_CLIENT_ID', 'simrs-dev'),
    ],

    'simrs' => [
        'base_url' => rtrim((string) env('SIMRS_BASE_URL', 'http://localhost:8080'), '/'),
    ],

    'internal_api' => [
        'service_secret' => env('INTERNAL_API_SERVICE_SECRET'),
        'allowed_ips' => $parseCsv(env('INTERNAL_API_ALLOWED_IPS')),
    ],

    'trusted_proxies' => $parseCsv(env('TRUSTED_PROXIES')),
];

