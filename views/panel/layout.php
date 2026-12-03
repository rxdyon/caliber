<?php
/** @var array $agent @var string $title @var string $content @var ?string $flash @var string $csrf @var array $counts */
use Relay\Core\Auth;
use Relay\Domain\Agents;
$path = rtrim((string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), '/');
$is = static fn(string $p) => $p === '/panel' ? str_ends_with($path, '/panel') : str_contains($path . '/', $p . '/');
$nav = [
    ['/panel', 'home', 'Обзор', true],
    ['/panel/tickets', 'inbox', 'Тикеты', true],
    ['/panel/macros', 'macros', 'Шаблоны', true],
    ['/panel/flow', 'flow', 'Сценарий', Auth::can('manager', $agent)],
    ['/panel/team', 'team', 'Команда', true],
    ['/panel/broadcast', 'send', 'Рассылка', Auth::can('manager', $agent)],
    ['/panel/projects', 'projects', 'Проекты', Auth::can('admin', $agent)],
    ['/panel/settings', 'settings', 'Настройки', Auth::can('admin', $agent)],
    ['/panel/audit', 'log', 'Журнал', Auth::can('admin', $agent)],
];
$wide = $is('/panel/tickets');
?><!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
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
<body class="shell<?= $wide ? ' shell--wide' : '' ?>" data-base="<?= e(rtrim(url('panel'), '/')) ?>">
<div class="glow" aria-hidden="true"><i></i><i></i></div>
<nav class="rail" aria-label="Разделы">
  <a class="rail__logo" href="<?= e(url('panel')) ?>" aria-label="Relay — обзор"><?= logo(36) ?></a>
  <div class="rail__nav">
    <?php foreach ($nav as [$href, $ic, $label, $show]): if (!$show) continue; ?>
      <a class="rail__item<?= $is($href) ? ' is-active' : '' ?>" href="<?= e(url(ltrim($href, '/'))) ?>"<?= $is($href) ? ' aria-current="page"' : '' ?>>
        <?= icon($ic, 22) ?><span><?= $label ?></span>
        <?php if ($href === '/panel/tickets' && (int) ($counts['open'] ?? 0)): ?><em data-open-count><?= (int) $counts['open'] ?></em><?php endif; ?>
      </a>
    <?php endforeach; ?>
  </div>
  <div class="rail__foot">
    <button class="rail__item rail__btn" type="button" data-theme-toggle aria-label="Сменить тему"><span class="theme-btn__sun"><?= icon('sun', 20) ?></span><span class="theme-btn__moon"><?= icon('moon', 20) ?></span></button>
    <form method="post" action="<?= e(url('panel/logout')) ?>"><input type="hidden" name="_csrf" value="<?= e($csrf) ?>"><button class="rail__item rail__btn" aria-label="Выйти" title="Выйти"><?= icon('logout', 20) ?></button></form>
  </div>
</nav>
<div class="frame">
  <header class="topbar">
    <button class="topbar__search" type="button" data-palette-open><?= icon('search', 18) ?><span>Тикет, клиент, шаблон или команда…</span><kbd>⌘K</kbd></button>
    <div class="topbar__live">
      <a class="chip chip--live" href="<?= e(url('panel/tickets?status=open')) ?>" title="Открытые тикеты"><i class="live-dot"></i><b data-pulse-top="open"><?= (int) ($counts['open'] ?? 0) ?></b><span>открыто</span></a>
      <a class="chip" href="<?= e(url('panel/tickets?status=open&free=1')) ?>" title="Без исполнителя"><b data-pulse-top="unassigned"><?= (int) ($counts['unassigned'] ?? 0) ?></b><span>свободно</span></a>
      <span class="chip chip--clock" title="Время команды — Москва"><span data-clock><?= date('H:i') ?></span><small>МСК</small></span>
    </div>
    <a class="topbar__me" href="<?= e(url('panel/team')) ?>" title="<?= e(Agents::ROLE_LABELS[$agent['role']]) ?>">
      <img src="<?= e(Agents::avatarUrl($agent)) ?>" width="36" height="36" alt="">
      <span><b><?= e($agent['name']) ?></b><small><?= e(Agents::tag($agent)) ?> · <?= e(Agents::ROLE_LABELS[$agent['role']]) ?></small></span>
    </a>
  </header>
  <main class="main" id="main">
    <?php if ($flash): ?><div class="toast" role="status" data-toast><?= e($flash) ?></div><?php endif; ?>
    <?= $content ?>
  </main>
</div>
</body>
</html>
