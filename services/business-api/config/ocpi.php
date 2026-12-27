<?php

// Metadata contains only approved origins and credential variable NAMES. Values must
// be securely injected. The API cannot provision endpoints or read credential values.
$metadata = json_decode(env('OCPI_CONNECTIONS_JSON', '{}'), true, flags: JSON_THROW_ON_ERROR);
if (! is_array($metadata)) {
    throw new RuntimeException('OCPI_CONNECTIONS_JSON must be a connection metadata object.');
}
$connections = [];
foreach ($metadata as $key => $connection) {
    if (! is_string($key) || ! preg_match('/^[A-Za-z0-9_-]{1,80}$/', $key) || ! is_array($connection)) {
        throw new RuntimeException('Invalid OCPI connection metadata.');
    }
    $direction = $connection['registration_direction'] ?? 'outbound';
    if (! in_array($direction, ['outbound', 'incoming'], true) || ($direction === 'incoming' && ($connection['managed_credentials'] ?? false) !== true)) {
        throw new RuntimeException('Invalid managed OCPI registration direction.');
    }
    $tokenVariable = $connection['token_env'] ?? null;
    $inboundVariable = $connection['inbound_token_env'] ?? null;
    foreach ([$tokenVariable, $inboundVariable] as $variable) {
        if ($variable !== null && (! is_string($variable) || ! preg_match('/^OCPI_[A-Z0-9_]+_TOKEN$/D', $variable))) {
            throw new RuntimeException('OCPI credentials must reference OCPI_*_TOKEN server variables.');
        }
    }
    if (($direction === 'outbound' && $tokenVariable === null) || ($direction === 'incoming' && $inboundVariable === null)) {
        throw new RuntimeException('OCPI bootstrap credential variable is required.');
    }
    $connections[$key] = [
        'registration_direction' => $direction,
        'read_modules' => array_key_exists('read_modules', $connection) ? $connection['read_modules'] : ['locations', 'tariffs', 'sessions', 'cdrs'],
        'inbound_authorization_token' => $inboundVariable === null ? null : env($inboundVariable),
        'managed_credentials' => ($connection['managed_credentials'] ?? false) === true,
        'local_credential_profile' => $connection['local_credential_profile'] ?? null,
        'cpo_catalog' => $connection['cpo_catalog'] ?? null,
        'incoming_modules' => $connection['incoming_modules'] ?? [],
        'test_commands' => ($connection['test_commands'] ?? false) === true,
        'test_command_contract' => $connection['test_command_contract'] ?? null,
        'test_reservations' => ($connection['test_reservations'] ?? false) === true,
        'test_reservation_contract' => $connection['test_reservation_contract'] ?? null,
        'test_token_receiver_contract' => $connection['test_token_receiver_contract'] ?? null,
        'test_billing_contract' => $connection['test_billing_contract'] ?? null,
        'party_country' => $connection['party_country'] ?? null,
        'party_id' => $connection['party_id'] ?? null,
        'party_role' => $connection['party_role'] ?? null,
        'origin' => $connection['origin'] ?? null,
        'versions_path' => $connection['versions_path'] ?? '/ocpi/versions',
        'environment' => $connection['environment'] ?? 'unverified',
        'authorization_token' => $tokenVariable === null ? null : env($tokenVariable),
    ];
}

return ['contract_review_authorization_required' => env('OCPI_CONTRACT_REVIEW_AUTHORIZATION_REQUIRED', false), 'catalog_quality_sampling_enabled' => env('OCPI_CATALOG_QUALITY_SAMPLING_ENABLED', false), 'cpo_push_enabled' => env('OCPI_CPO_PUSH_ENABLED', false), 'scheduled_sync_enabled' => env('OCPI_SCHEDULED_SYNC_ENABLED', false), 'test_billing_enabled' => env('OCPI_TEST_BILLING_ENABLED', false), 'test_commands_enabled' => env('OCPI_TEST_COMMANDS_ENABLED', false), 'local_credentials' => json_decode(env('OCPI_LOCAL_CREDENTIALS_JSON', '{}'), true, flags: JSON_THROW_ON_ERROR), 'local_credential_profiles' => json_decode(env('OCPI_LOCAL_CREDENTIAL_PROFILES_JSON', '{}'), true, flags: JSON_THROW_ON_ERROR), 'connections' => $connections, 'max_pages' => 20, 'max_records' => 1000];
