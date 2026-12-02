<?php

declare(strict_types=1);

require_once __DIR__ . '/env.php';

$aptosPhoneId = sendra_env_required('WHATSAPP_APTOS_PHONE_NUMBER_ID');
$logisticsPhoneId = sendra_env_required('WHATSAPP_LOGISTICS_PHONE_NUMBER_ID');

$aptosUser = sendra_env_required('APTOS_DB_USER');
$aptosPass = sendra_env('APTOS_DB_PASS'); // may be empty only if DB allows it
$aptosHost = sendra_env_required('APTOS_DB_HOST');
$aptosName = sendra_env_required('APTOS_DB_NAME');
$aptosReplica = sendra_env_required('APTOS_DB_REPLICA_NAME');

$logUser = sendra_env_required('LOGISTICS_DB_USER');
$logPass = sendra_env('LOGISTICS_DB_PASS');
$logHost = sendra_env_required('LOGISTICS_DB_HOST');
$logName = sendra_env_required('LOGISTICS_DB_NAME');
$logReplica = sendra_env_required('LOGISTICS_DB_REPLICA_NAME');

return [
    $aptosPhoneId => [
        'name' => 'aptos',
        'controller' => 'AptosV2Kernel',
        'db_config' => [
            'live' => [
                'host' => $aptosHost,
                'name' => $aptosName,
                'user' => $aptosUser,
                'pass' => $aptosPass,
            ],
            'replica' => [
                'host' => $aptosHost,
                'name' => $aptosReplica,
                'user' => $aptosUser,
                'pass' => $aptosPass,
            ],
        ],
    ],
    $logisticsPhoneId => [
        'name' => 'logistics',
        'controller' => 'LogisticsMessageController',
        'db_config' => [
            'live' => [
                'host' => $logHost,
                'name' => $logName,
                'user' => $logUser,
                'pass' => $logPass,
            ],
            'replica' => [
                'host' => $logHost,
                'name' => $logReplica,
                'user' => $logUser,
                'pass' => $logPass,
            ],
        ],
    ],
];
