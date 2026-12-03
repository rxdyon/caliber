<?php
/** Relay — the engine's universal preset: any online service (payments, account, tech issues). */
return [
    'name'    => 'Relay',
    'tagline' => 'универсальная поддержка онлайн-сервиса',
    'kind'    => 'product',
    'order'   => 0,
    'flow'    => 'builtin', // the scenario from Flow::seed()
    'settings' => ['brand.name' => 'Relay'],
    'categories' => [
        'question' => ['💬', 'Вопрос', 'Как что-то работает'], 'payment' => ['💳', 'Оплата', 'Списания, возвраты, чеки'],
        'account' => ['🔐', 'Аккаунт', 'Вход, доступ, данные'], 'bug' => ['🐞', 'Ошибка', 'Что-то сломалось'],
        'idea' => ['💡', 'Идея', 'Предложение или отзыв'], 'complaint' => ['📢', 'Жалоба', 'Что-то пошло не так'],
    ],
];
