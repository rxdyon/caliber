<?php
/** @var string $brand @var ?array $contact @var array $tickets @var ?array $open @var array $messages @var bool $consent @var array $legal @var string $csrf */
$flash = \Relay\Core\Response::flash();
$st = ['open' => ['Открыт', 'open'], 'pending' => ['Ждёт вас', 'pending'], 'closed' => ['Закрыт', 'closed']];
$chan = ['telegram' => 'Telegram', 'vk' => 'ВКонтакте', 'web' => 'сайт'];
?><!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>Личный кабинет · <?= e($brand) ?></title>
<meta name="theme-color" content="#05070B">
<meta name="robots" content="noindex">
<meta name="view-transition" content="same-origin">
<link rel="icon" href="<?= e(url('favicon.svg')) ?>" type="image/svg+xml">
<link rel="preload" href="<?= e(asset('fonts/unbounded-cyrillic.woff2')) ?>" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="<?= e(asset('landing.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('me.css')) ?>">
<script src="<?= e(asset('me.js')) ?>" defer></script>
</head>
<body class="me">
<div class="me__bg" aria-hidden="true"><i></i><i></i><i></i></div>
<header class="me__top wrap">
  <a class="nav__brand" href="<?= e(url('')) ?>"><?= logo(32) ?><span><?= e($brand) ?></span></a>
  <?php if ($contact): ?>
  <form method="post" action="<?= e(url('me/logout')) ?>" class="me__who">
    <img src="<?= e(url('a/c' . substr(md5((string) $contact['id']), 0, 10) . '.svg')) ?>" alt="" width="34" height="34">
    <span><b><?= e($contact['name']) ?></b><small>через <?= e($chan[$contact['channel']] ?? $contact['channel']) ?></small></span>
    <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
    <button class="btn btn--glass btn--sm">Выйти</button>
  </form>
  <?php endif; ?>
</header>

<main class="wrap me__main" id="main">
<?php if ($flash): ?><div class="me__flash" role="status"><?= e($flash) ?></div><?php endif; ?>

<?php if (!$contact): ?>
  <section class="auth" data-auth data-start="<?= e(url('api/me/login')) ?>" data-poll="<?= e(url('api/me/poll')) ?>">
    <div class="auth__orb" aria-hidden="true"><span></span><span></span><span></span></div>
    <p class="eyebrow">Личный кабинет</p>
    <h1>Все обращения<br><span class="shine">в одном окне</span></h1>
    <p class="auth__lead">Войдите через мессенджер, в котором пишете в поддержку. Без паролей — бот спросит «Это вы?», и вы сразу окажетесь здесь.</p>
    <div class="auth__btns">
      <button class="auth__btn auth__btn--tg" data-via="telegram" type="button">
        <svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><path fill="currentColor" d="M21.9 4.3 18.7 19.5c-.2 1.1-.9 1.4-1.8.9l-5-3.7-2.4 2.3c-.3.3-.5.5-1 .5l.4-5.1 9.2-8.3c.4-.4-.1-.6-.6-.2L6.2 13 1.3 11.5c-1.1-.3-1.1-1.1.2-1.6L20.6 2.6c.9-.3 1.6.2 1.3 1.7z"/></svg>
        Войти через Telegram
      </button>
      <button class="auth__btn auth__btn--vk" data-via="vk" type="button">
        <svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><path fill="currentColor" d="M12.8 17.5c-5.5 0-8.6-3.8-8.7-10h2.7c.1 4.6 2.1 6.5 3.7 6.9V7.5h2.6v3.9c1.6-.2 3.2-2 3.8-3.9h2.6c-.4 2.4-2.2 4.2-3.5 4.9 1.3.6 3.3 2.2 4.1 5.1h-2.8c-.6-1.9-2.1-3.4-4.2-3.6v3.6h-.3z"/></svg>
        Войти через ВКонтакте
      </button>
    </div>
    <div class="auth__wait" data-wait hidden>
      <div class="ring" aria-hidden="true"></div>
      <p><b>Ждём подтверждения в боте…</b><br><span data-wait-text>Нажмите «Да, это я» в открывшемся чате. Ссылка действует 10 минут.</span></p>
      <a class="btn btn--glass btn--sm" data-open target="_blank" rel="noopener">Открыть чат ещё раз</a>
    </div>
    <p class="auth__fine">Входя, вы соглашаетесь с <a href="<?= e($legal['offer'] ?? url('legal/offer')) ?>">офертой</a> и <a href="<?= e($legal['privacy']) ?>">политикой обработки данных</a>.</p>
  </section>
<?php else: ?>
  <div class="cab">
    <aside class="cab__list" aria-label="Обращения">
      <div class="cab__head"><h2>Обращения</h2><a class="btn btn--glass btn--sm" href="<?= e(url('me?new=1')) ?>">+ Новое</a></div>
      <?php if (!$tickets): ?><p class="cab__empty">Пока пусто. Напишите вопрос справа — создадим обращение.</p><?php endif; ?>
      <?php foreach ($tickets as $i => $t): $s = $st[$t['status']]; ?>
        <a class="tk<?= $open && $open['id'] === $t['id'] && empty($_GET['new']) ? ' is-on' : '' ?>" href="<?= e(url('me?t=' . $t['public_id'])) ?>" style="--i:<?= $i ?>">
          <span class="tk__id">#<?= e($t['public_id']) ?></span>
          <span class="tk__st tk__st--<?= $s[1] ?>"><?= $s[0] ?></span>
          <span class="tk__sub"><?= e(mb_substr((string) $t['subject'], 0, 70)) ?></span>
          <span class="tk__time"><?= e(date('d.m H:i', strtotime((string) ($t['last_message_at'] ?? $t['created_at'])))) ?></span>
        </a>
      <?php endforeach; ?>
    </aside>

    <section class="cab__chat" aria-label="Переписка">
      <?php $new = !$open || !empty($_GET['new']); ?>
      <div class="cab__bar">
        <?php if (!$new): ?>
          <div><b>#<?= e($open['public_id']) ?></b> · <?= e(mb_substr((string) $open['subject'], 0, 60)) ?></div>
          <span class="tk__st tk__st--<?= $st[$open['status']][1] ?>" data-status><?= $st[$open['status']][0] ?></span>
        <?php else: ?>
          <div><b>Новое обращение</b> · ответ придёт сюда и в <?= e($chan[$contact['channel']] ?? 'мессенджер') ?></div>
        <?php endif; ?>
      </div>
      <div class="thread" data-thread<?= !$new ? ' data-updates="' . e(url('api/me/updates?t=' . $open['public_id'])) . '"' : '' ?>>
        <?php if ($new): ?>
          <div class="thread__hello"><div class="auth__orb auth__orb--sm" aria-hidden="true"><span></span><span></span><span></span></div><p>Опишите вопрос — команда увидит его сразу и ответит здесь и в <?= e($chan[$contact['channel']] ?? 'мессенджере') ?>.</p></div>
        <?php else: foreach ($messages as $m): ?>
          <div class="msg<?= $m['me'] ? ' msg--me' : '' ?>" data-id="<?= $m['id'] ?>">
            <?php if (!$m['me'] && $m['avatar']): ?><img class="msg__ava" src="<?= e($m['avatar']) ?>" alt="" width="30" height="30"><?php endif; ?>
            <div class="msg__b"><?php if ($m['name']): ?><small><?= e($m['name']) ?></small><?php endif; ?><?= nl2br(e($m['text'])) ?><time><?= e($m['time']) ?><?= $m['me'] && $m['via'] !== 'web' ? ' · ' . e($chan[$m['via']] ?? '') : '' ?></time></div>
          </div>
        <?php endforeach; endif; ?>
        <span id="end"></span>
      </div>
      <form class="composer" method="post" action="<?= e(url('me/send')) ?>">
        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
        <?php if (!$new): ?><input type="hidden" name="ticket" value="<?= e($open['public_id']) ?>"><?php endif; ?>
        <?php if ($new): ?>
          <div class="composer__cats" role="radiogroup" aria-label="Тема">
            <?php foreach (['question' => '💬 Вопрос', 'payment' => '💳 Оплата', 'account' => '🔐 Аккаунт', 'bug' => '🐞 Ошибка', 'idea' => '💡 Идея'] as $k => $label): ?>
              <label><input type="radio" name="category" value="<?= $k ?>"<?= $k === 'question' ? ' checked' : '' ?>><span><?= $label ?></span></label>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
        <?php if (!$consent): ?>
          <label class="composer__consent"><input type="checkbox" name="consent" value="1" required> Согласен(на) на <a href="<?= e($legal['consent']) ?>" target="_blank">обработку персональных данных</a></label>
        <?php endif; ?>
        <div class="composer__row">
          <textarea name="text" rows="1" maxlength="4000" placeholder="<?= $open && $open['status'] === 'closed' && !$new ? 'Напишите — обращение откроется снова' : 'Сообщение…' ?>" required data-grow></textarea>
          <button class="btn btn--primary" aria-label="Отправить"><svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path fill="currentColor" d="M3.4 20.4 21 12 3.4 3.6 3.4 10l12.6 2-12.6 2z"/></svg></button>
        </div>
      </form>
    </section>
  </div>
<?php endif; ?>
</main>
</body>
</html>
