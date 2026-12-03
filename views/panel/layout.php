<?php
/** @var array $agent @var string $title @var string $content @var ?string $flash @var string $csrf @var array $counts */
use Relay\Core\Auth;
use Relay\Domain\Agents;
$path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
$active = static fn(string $p) => str_ends_with(rtrim((string) $path, '/'), $p) || ($p !== '/panel' && str_contains((string) $path, $p . '/')) ? ' is-active' : '';
?><!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf" content="<?= e($csrf) ?>">
<meta name="robots" content="noindex">
<title><?= e($title) ?> · Relay</title>
<link rel="icon" href="<?= e(url('favicon.svg')) ?>" type="image/svg+xml">
<link rel="preload" href="<?= e(asset('fonts/onest-cyrillic.woff2')) ?>" as="font" type="font/woff2" crossorigin>
<script>document.documentElement.dataset.theme = localStorage.getItem('relay-theme') || (matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark')</script>
<link rel="stylesheet" href="<?= e(asset('panel.css')) ?>">
<script src="<?= e(asset('panel.js')) ?>" defer></script>
<script src="<?= e(asset('panel-x.js')) ?>" defer></script>
</head>
<body data-base="<?= e(rtrim(url('panel'), '/')) ?>">
<div class="glow" aria-hidden="true"><i></i><i></i></div>
<aside class="side">
  <a class="side__brand" href="<?= e(url('panel')) ?>"><?= logo(32) ?>Relay</a>
  <button class="side__search" type="button" data-palette-open><span>⌕</span>Поиск<kbd>⌘K</kbd></button>
  <nav class="side__nav">
    <a class="<?= $active('/panel') ?>" href="<?= e(url('panel')) ?>"><span>◧</span>Обзор</a>
    <a class="<?= $active('/panel/tickets') ?>" href="<?= e(url('panel/tickets')) ?>"><span>✉</span>Тикеты<?php if ((int) ($counts['open'] ?? 0)): ?><em data-open-count><?= (int) $counts['open'] ?></em><?php endif; ?></a>
    <a class="<?= $active('/panel/macros') ?>" href="<?= e(url('panel/macros')) ?>"><span>▤</span>Шаблоны</a>
    <?php if (Auth::can('manager', $agent)): ?><a class="<?= $active('/panel/flow') ?>" href="<?= e(url('panel/flow')) ?>"><span>⌘</span>Сценарий бота</a><?php endif; ?>
    <a class="<?= $active('/panel/team') ?>" href="<?= e(url('panel/team')) ?>"><span>◎</span>Команда</a>
    <?php if (Auth::can('manager', $agent)): ?><a class="<?= $active('/panel/broadcast') ?>" href="<?= e(url('panel/broadcast')) ?>"><span>➚</span>Рассылка</a><?php endif; ?>
    <?php if (Auth::can('admin', $agent)): ?>
      <a class="<?= $active('/panel/settings') ?>" href="<?= e(url('panel/settings')) ?>"><span>⚙</span>Настройки</a>
      <a class="<?= $active('/panel/audit') ?>" href="<?= e(url('panel/audit')) ?>"><span>☰</span>Журнал</a>
    <?php endif; ?>
  </nav>
  <div class="side__me">
    <img class="ava-img" src="<?= e(Agents::avatarUrl($agent)) ?>" width="36" height="36" alt="">
    <div><b><?= e($agent['name']) ?></b><small><?= e(Agents::tag($agent)) ?> <span class="me__role"><?= e(Agents::ROLE_LABELS[$agent['role']]) ?></span></small></div>
    <button class="icon-btn theme-btn" type="button" data-theme-toggle title="Светлая / тёмная тема" aria-label="Сменить тему"><span class="theme-btn__sun">☀</span><span class="theme-btn__moon">☾</span></button>
    <form method="post" action="<?= e(url('panel/logout')) ?>"><input type="hidden" name="_csrf" value="<?= e($csrf) ?>"><button class="icon-btn" title="Выйти" aria-label="Выйти">⎋</button></form>
  </div>
</aside>
<main class="main">
  <?php if ($flash): ?><div class="toast" role="status" data-toast><?= e($flash) ?></div><?php endif; ?>
  <?= $content ?>
</main>
</body>
</html>
