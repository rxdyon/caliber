<?php
// Copy to config.php (never commit it). Everything below "brand" can also be changed in the panel → Settings.
return [
    'app' => [
        'url'   => 'https://rxdyon.tech/relay', // public base URL, no trailing slash
        'key'   => 'change-me-to-64-random-hex-chars', // signs visitor cookies; `php -r "echo bin2hex(random_bytes(32));"`
    ],
    'debug'    => false,
    'timezone' => 'Asia/Vladivostok',
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'relay',
        'user' => 'relay',
        'pass' => '',
    ],
    'brand' => [
        'name'    => 'Relay',
        'partner' => 'Halcyon', // shown as "rxdyon × Halcyon"
    ],
    'support' => ['hours' => 'Ежедневно 10:00–22:00 (Владивосток)'],
    'telegram' => [
        'token'      => '',  // from @BotFather; the panel sets the webhook for you
        'staff_chat' => '',  // filled by /bind in the staff group
    ],
    'vk' => [
        'group_id'     => '',
        'token'        => '', // community token with the "messages" permission
        'confirmation' => '', // Callback API confirmation string
        'secret'       => '', // Callback API secret key
    ],
    'ai' => [
        'enabled'  => false,
        'base_url' => 'https://api.deepseek.com/v1', // any OpenAI-compatible API
        'key'      => '',
        'model'    => 'deepseek-chat',
        'knowledge'=> '',
    ],
];
