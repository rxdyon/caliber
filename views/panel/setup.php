<?php /** @var string $token @var string $csrf @var ?string $error @var string $mode @var ?array $agent @var ?array $invite */
use Relay\Domain\Agents;
$valid = $mode === 'setup' ? !empty($agent) : !empty($invite);
?><!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
<title><?= $mode === 'join' ? 'Приглашение' : 'Пароль' ?> · Relay</title>
<link rel="icon" href="<?= e(url('favicon.svg')) ?>" type="image/svg+xml">
<link rel="stylesheet" href="<?= e(asset('panel.css')) ?>">
</head>
<body class="auth">
<?php if (!$valid): ?>
  <div class="auth__card"><img src="<?= e(asset('logo.svg')) ?>" width="52" height="52" alt=""><h1>Ссылка устарела</h1><p class="muted">Попросите руководителя прислать новую.</p></div>
<?php else: ?>
<form class="auth__card" method="post">
  <img src="<?= e(asset('logo.svg')) ?>" width="52" height="52" alt="">
  <h1><?= $mode === 'join' ? 'Добро пожаловать' : 'Вход в панель' ?></h1>
  <p class="muted"><?= $mode === 'join'
      ? 'Вас пригласили в команду: ' . e(Agents::ROLE_LABELS[$invite['role']]) . '.'
      : e($agent['name']) . ', задайте логин и пароль.' ?></p>
  <?php if ($error): ?><p class="alert"><?= e($error) ?></p><?php endif; ?>
  <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
  <?php if ($mode === 'join'): ?><label>Имя (видят клиенты)<input name="name" required maxlength="80" autocomplete="name"></label><?php endif; ?>
  <label>Логин<input name="login" value="<?= e($agent['login'] ?? '') ?>" required pattern="[a-z0-9._\-]{3,32}" autocomplete="username"></label>
  <label>Пароль (от 10 символов)<input name="password" type="password" minlength="10" required autocomplete="new-password"></label>
  <button class="btn btn--primary btn--block">Сохранить и войти</button>
</form>
<?php endif; ?>
</body>
</html>
