<?php
/** @var string $brand @var array $now @var array $history @var array $stats */
use Relay\Domain\Status;
$labels = ['ok' => 'Работает', 'degraded' => 'С задержками', 'down' => 'Недоступно', 'off' => 'Не подключено'];
$live = array_filter($now, static fn($s) => $s !== 'off');
$worst = in_array('down', $live, true) ? 'down' : (in_array('degraded', $live, true) ? 'degraded' : 'ok');
$headline = ['ok' => 'Все системы работают', 'degraded' => 'Часть систем работает с задержками', 'down' => 'Есть сбой — мы уже чиним'][$worst];
?><!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>Статус · <?= e($brand) ?></title>
<meta name="description" content="Текущее состояние бота поддержки <?= e($brand) ?> и доступность за 30 дней.">
<meta name="theme-color" content="#05070B">
<link rel="icon" href="<?= e(url('favicon.svg')) ?>" type="image/svg+xml">
<link rel="preload" href="<?= e(asset('fonts/unbounded-cyrillic.woff2')) ?>" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="<?= e(asset('status.css')) ?>">
<script src="<?= e(asset('status.js')) ?>" defer></script>
</head>
<body data-state="<?= e($worst) ?>">
<div class="aura" aria-hidden="true"><i></i><i></i><i></i></div>
<main class="st" data-status-url="<?= e(url('status.json')) ?>">
  <header class="st__top">
    <a class="st__brand" href="<?= e(url('')) ?>"><?= logo(30) ?><?= e($brand) ?></a>
    <a class="st__back" href="<?= e(url('')) ?>">На главную →</a>
  </header>

  <section class="hero">
    <div class="orb" aria-hidden="true"><span></span><span></span><span></span><b></b></div>
    <p class="hero__eyebrow">Статус сервиса</p>
    <h1 data-headline><?= e($headline) ?></h1>
    <p class="hero__sub">Обновляется автоматически · <time data-updated>только что</time></p>
  </section>

  <section class="kpis">
    <div class="kpi"><b data-count="<?= (int) ($stats['solved'] ?? 0) ?>">0</b><span>обращений решено</span></div>
    <div class="kpi"><b><?= e(human_minutes($stats['median'] ?? null)) ?></b><span>медиана первого ответа</span></div>
    <div class="kpi"><b><?= $stats['rating'] !== null ? e(number_format((float) $stats['rating'], 1, ',', '')) : '—' ?></b><span>средняя оценка</span></div>
  </section>

  <section class="comps">
    <?php $i = 0; foreach (Status::COMPONENTS as $key => $title): $state = $now[$key] ?? 'off'; $h = $history[$key]; ?>
      <article class="comp" style="--i:<?= $i++ ?>" data-comp="<?= e($key) ?>" data-state="<?= e($state) ?>">
        <div class="comp__head">
          <span class="dot" aria-hidden="true"></span>
          <h2><?= e($title) ?></h2>
          <span class="comp__state" data-state-label><?= e($labels[$state]) ?></span>
          <span class="comp__up"><?= $h['uptime'] !== null ? e(number_format($h['uptime'], 2, ',', '')) . '%' : '—' ?></span>
        </div>
        <div class="bars" role="img" aria-label="Доступность за 30 дней">
          <?php foreach ($h['bars'] as $j => $b): $p = $b['pct']; $cls = $p === null ? 'na' : ($p >= 99.5 ? 'ok' : ($p >= 95 ? 'warn' : 'bad')); ?>
            <i class="<?= $cls ?>" style="--j:<?= $j ?>" title="<?= e(date('d.m', strtotime($b['date']))) ?>: <?= $p === null ? 'нет данных' : e(number_format($p, 2, ',', '')) . '%' ?>"></i>
          <?php endforeach; ?>
        </div>
        <div class="comp__axis"><span>30 дней назад</span><span>сегодня</span></div>
      </article>
    <?php endforeach; ?>
  </section>

  <footer class="st__foot">
    <span>Данные собираются раз в минуту по пульсу сервисов.</span>
    <a href="<?= e(url('status.json')) ?>">status.json</a>
  </footer>
</main>
</body>
</html>
