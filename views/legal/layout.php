<?php /** @var string $doc @var string $title @var string $body @var array $op @var string $brand @var array $docs */ ?><!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?> · <?= e($brand) ?></title>
<meta name="description" content="<?= e($title) ?> — сервис поддержки <?= e($brand) ?>, оператор <?= e($op['short']) ?>.">
<link rel="icon" href="<?= e(url('favicon.svg')) ?>" type="image/svg+xml">
<link rel="preload" href="<?= e(asset('fonts/onest-cyrillic.woff2')) ?>" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="<?= e(asset('landing.css')) ?>">
</head>
<body class="legal">
<div class="aurora" aria-hidden="true"><i></i><i></i><i></i></div>
<header class="nav nav--solid">
  <a class="nav__brand" href="<?= e(url('')) ?>"><?= logo(28) ?><span><?= e($brand) ?></span></a>
  <nav class="legal__tabs" aria-label="Документы">
    <?php foreach ($docs as $k => $t): ?><a href="<?= e(url('legal/' . $k)) ?>"<?= $k === $doc ? ' aria-current="page"' : '' ?>><?= e(['offer' => 'Соглашение', 'privacy' => 'Политика', 'consent' => 'Согласие'][$k]) ?></a><?php endforeach; ?>
  </nav>
</header>
<main class="doc">
  <p class="eyebrow">Правовая информация · редакция от <?= e(date('d.m.Y', strtotime($op['version']))) ?></p>
  <h1><?= e($title) ?></h1>
  <?= $body ?>
  <section class="doc__req">
    <h2>Реквизиты оператора</h2>
    <dl>
      <dt>Оператор</dt><dd><?= e($op['name']) ?>, <?= e($op['status']) ?></dd>
      <dt>ИНН</dt><dd><?= e($op['inn']) ?></dd>
      <dt>Почта для обращений</dt><dd><a href="mailto:<?= e($op['email']) ?>"><?= e($op['email']) ?></a></dd>
      <dt>Telegram</dt><dd><a href="https://t.me/<?= e(ltrim($op['telegram'], '@')) ?>"><?= e($op['telegram']) ?></a></dd>
      <dt>Сайт</dt><dd><a href="<?= e($op['site']) ?>"><?= e(preg_replace('~^https?://~', '', $op['site'])) ?></a></dd>
      <dt>Место нахождения</dt><dd><?= e($op['city']) ?></dd>
    </dl>
  </section>
  <p class="doc__back"><a class="btn btn--ghost" href="<?= e(url('')) ?>">← На главную</a> <button class="btn btn--ghost" type="button" onclick="print()">Распечатать / PDF</button></p>
</main>
</body>
</html>
