<?php /** @var int $code @var string $title */ ?><!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?> · Relay</title><link rel="stylesheet" href="<?= e(asset('panel.css')) ?>"></head>
<body class="auth"><div class="auth__card"><img src="<?= e(asset('logo.svg')) ?>" width="52" height="52" alt="">
<p class="code"><?= (int) $code ?></p><h1><?= e($title) ?></h1><a class="btn btn--ghost btn--block" href="<?= e(url('')) ?>">На главную</a></div></body></html>
