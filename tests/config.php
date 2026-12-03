<?php
// Test config: a throwaway database whose name must contain "test". CI and local runs share it.
return [
    'app'      => ['url' => 'https://example.test/relay', 'key' => 'test-key'],
    'debug'    => true,
    'timezone' => 'Asia/Vladivostok',
    'db'       => [
        'host' => getenv('DB_HOST') ?: '127.0.0.1',
        'port' => (int) (getenv('DB_PORT') ?: 3306),
        'name' => getenv('DB_NAME') ?: 'relay_test',
        'user' => getenv('DB_USER') ?: 'relay',
        'pass' => getenv('DB_PASS') !== false ? getenv('DB_PASS') : 'devpass',
    ],
    'brand'    => ['name' => 'Relay', 'partner' => 'Halcyon'],
];
