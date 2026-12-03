<?php
/**
 * Copy this folder to projects/<slug>/ (lowercase, digits, dashes) and fill it in.
 * Folders starting with "_" are ignored. Never put tokens or passwords here — the repository is public.
 */
return [
    'name'    => 'Мой проект',            // brand in bot texts, cards and the web cabinet
    'tagline' => 'одна строка о проекте', // the AI uses it too
    'kind'    => 'product',               // product | game | shop | service — only a label
    'order'   => 50,                      // position in the panel list
    'palette' => ['#21A038', '#42E3B4', '#2FC8E8', '#7B61FF'], // gradient of the web cabinet

    'links' => [
        ['label' => 'Сайт', 'url' => 'https://example.com', 'emoji' => '🌐'],
    ],
    'servers' => [ // optional: game servers, API hosts — anything the AI should know by heart
        // ['name' => 'Основной', 'address' => 'play.example.com', 'port' => 19132, 'note' => 'Bedrock'],
    ],

    // Keys are fixed (question, payment, account, bug, idea, complaint); names and hints are yours.
    'categories' => [
        'payment' => ['💳', 'Оплата', 'Списания, возвраты, чеки'],
    ],

    // Only safe keys: brand.name, brand.partner, support.hours, legal.site, legal.email, legal.telegram, legal.city, ai.knowledge
    'settings' => [
        'support.hours' => 'Ежедневно 10:00–22:00 (МСК)',
    ],

    // Bot scenario. The top node is the start screen. kind: menu | answer | ticket | ai | link | action
    // ticket → category; link → target URL; action → target tickets | terms | lang | human. tone: violet green sky amber rose mint
    'flow' => [
        'emoji' => '🏠', 'title' => 'Чем можем помочь?', 'body' => 'Выберите тему или просто напишите вопрос.',
        'children' => [
            ['kind' => 'answer', 'emoji' => '❓', 'title' => 'Частый вопрос', 'category' => 'question', 'body' => 'Готовый ответ.'],
            ['kind' => 'ticket', 'emoji' => '💬', 'title' => 'Написать оператору', 'category' => 'question', 'body' => 'Опишите вопрос одним сообщением.'],
            ['kind' => 'ai', 'emoji' => '🤖', 'title' => 'Спросить ИИ'],
            ['kind' => 'action', 'emoji' => '📂', 'title' => 'Мои обращения', 'target' => 'tickets'],
        ],
    ],

    // Staff templates (!shortcut). category: start tech account billing conflict privacy handoff finish general
    'macros' => [
        ['category' => 'start', 'shortcut' => 'hello', 'title' => 'Приветствие', 'body' => 'Здравствуйте, {first_name}! Это {agent}, поддержка {brand}.'],
    ],

    'knowledge' => 'Факты для ИИ: что продаёте, как оплатить, куда писать. Чего тут нет — ИИ отправит к оператору.',
];
