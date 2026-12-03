<?php /** @var string $csrf @var ?string $error */ ?><!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
<title>Вход · Relay</title>
<link rel="icon" href="<?= e(url('favicon.svg')) ?>" type="image/svg+xml">
<link rel="stylesheet" href="<?= e(asset('panel.css')) ?>">
</head>
<body class="auth">
<form class="auth__card" method="post" action="<?= e(url('panel/login')) ?>">
  <img src="<?= e(asset('logo.svg')) ?>" width="52" height="52" alt="">
  <h1>Relay</h1>
  <p class="muted">Панель команды поддержки</p>
  <?php if ($error): ?><p class="alert"><?= e($error) ?></p><?php endif; ?>
  <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
  <label>Логин<input name="login" autocomplete="username" required autofocus></label>
  <label>Пароль<input name="password" type="password" autocomplete="current-password" required></label>
  <button class="btn btn--primary btn--block">Войти</button>
  <a class="muted small" href="<?= e(url('')) ?>">← на сайт</a>
</form>
</body>
</html>
