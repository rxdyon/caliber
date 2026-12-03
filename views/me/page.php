<?php
/** @var string $brand @var string $hours @var ?array $contact @var array $tickets @var ?array $open @var bool $new @var ?array $owner @var bool $pick @var array $messages @var bool $consent @var array $legal @var string $csrf */
use Relay\Domain\Agents;
$flash = \Relay\Core\Response::flash();
$st = ['open' => ['Открыт', 'open'], 'pending' => ['Ждём вас', 'pending'], 'closed' => ['Решён', 'closed']];
$chan = ['telegram' => 'Telegram', 'vk' => 'ВКонтакте', 'web' => 'сайт'];
$months = ['января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];
$dayLabel = static function (int $ts) use ($months): string {
    $d = date('Y-m-d', $ts);
    return $d === date('Y-m-d') ? 'Сегодня' : ($d === date('Y-m-d', strtotime('-1 day')) ? 'Вчера' : (int) date('j', $ts) . ' ' . $months[(int) date('n', $ts) - 1] . (date('Y', $ts) !== date('Y') ? ' ' . date('Y', $ts) : ''));
};
$short = static function (?string $dt): string {
    $ts = strtotime((string) $dt);
    return date('Y-m-d', $ts) === date('Y-m-d') ? date('H:i', $ts) : date('d.m', $ts);
};
$cats = [
    'question' => ['💬', 'Вопрос', 'Как что-то работает'],
    'payment'  => ['💳', 'Оплата', 'Списания, возвраты, чеки'],
    'account'  => ['🔐', 'Аккаунт', 'Вход, доступ, данные'],
    'bug'      => ['🐞', 'Ошибка', 'Что-то сломалось'],
    'idea'     => ['💡', 'Идея', 'Предложение или отзыв'],
];
$closed = $open && !$new && $open['status'] === 'closed';
$view = $contact && ($pick || !$tickets) ? 'chat' : 'list';
?><!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
<title>Личный кабинет · <?= e($brand) ?></title>
<meta name="theme-color" content="#05070B">
<meta name="robots" content="noindex">
<meta name="view-transition" content="same-origin">
<link rel="icon" href="<?= e(url('favicon.svg')) ?>" type="image/svg+xml">
<link rel="preload" href="<?= e(asset('fonts/unbounded-cyrillic.woff2')) ?>" as="font" type="font/woff2" crossorigin>
<link rel="preload" href="<?= e(asset('fonts/onest-cyrillic.woff2')) ?>" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="<?= e(asset('landing.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('me.css')) ?>">
<script src="<?= e(asset('me.js')) ?>" defer></script>
</head>
<body class="cx" data-view="<?= $view ?>">
<div class="cx-bg" aria-hidden="true"><i></i><i></i><i></i></div>
<header class="cx-top">
  <a class="nav__brand cx-brand" href="<?= e(url('')) ?>"><?= logo(30) ?><span><?= e($brand) ?></span></a>
  <?php if ($contact): ?>
  <details class="cx-user">
    <summary aria-label="Профиль">
      <img src="<?= e(url('a/c' . substr(md5((string) $contact['id']), 0, 10) . '.svg')) ?>" alt="" width="36" height="36">
      <span class="cx-user__name"><b><?= e($contact['name']) ?></b><small>вход через <?= e($chan[$contact['channel']] ?? $contact['channel']) ?></small></span>
      <svg class="cx-user__chev" viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><path fill="currentColor" d="M7 10l5 5 5-5z"/></svg>
    </summary>
    <div class="cx-user__menu">
      <p><b><?= e($contact['name']) ?></b><br><small>Ответы приходят сюда и в <?= e($chan[$contact['channel']] ?? 'мессенджер') ?></small></p>
      <form method="post" action="<?= e(url('me/logout')) ?>"><input type="hidden" name="_csrf" value="<?= e($csrf) ?>"><button class="cx-menu-btn">Выйти</button></form>
      <form method="post" action="<?= e(url('me/logout')) ?>"><input type="hidden" name="_csrf" value="<?= e($csrf) ?>"><input type="hidden" name="all" value="1"><button class="cx-menu-btn cx-menu-btn--muted">Выйти на всех устройствах</button></form>
    </div>
  </details>
  <?php endif; ?>
</header>

<?php if ($flash): ?><div class="cx-flash" role="status" data-flash><?= e($flash) ?></div><?php endif; ?>

<?php if (!$contact): ?>
<main class="cx-auth-wrap" id="main">
  <section class="auth" data-auth data-start="<?= e(url('api/me/login')) ?>" data-poll="<?= e(url('api/me/poll')) ?>">
    <div class="auth__orb" aria-hidden="true"><span></span><span></span><span></span></div>
    <p class="eyebrow">Личный кабинет</p>
    <h1>Все обращения<br><span class="shine">в одном окне</span></h1>
    <p class="auth__lead">Войдите через мессенджер, в котором пишете в поддержку. Без паролей и СМС — бот спросит «Это вы?», и кабинет откроется сам.</p>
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
    <ol class="auth__steps">
      <li><b>1</b>Нажмите кнопку</li>
      <li><b>2</b>Подтвердите в боте</li>
      <li><b>3</b>Готово — вы в кабинете</li>
    </ol>
    <div class="auth__wait" data-wait hidden>
      <div class="ring" aria-hidden="true"></div>
      <p><b>Ждём подтверждения в боте…</b><br><span data-wait-text>Нажмите «Да, это я» в открывшемся чате. Ссылка действует 10 минут.</span></p>
      <a class="btn btn--glass btn--sm" data-open target="_blank" rel="noopener">Открыть чат ещё раз</a>
    </div>
    <p class="auth__fine">Входя, вы соглашаетесь с <a href="<?= e($legal['offer'] ?? url('legal/offer')) ?>">офертой</a> и <a href="<?= e($legal['privacy']) ?>">политикой обработки данных</a>.</p>
  </section>
</main>
<?php else: ?>
<main class="cx-app" id="main">
  <aside class="cx-side" aria-label="Обращения">
    <div class="cx-side__head">
      <h1>Обращения</h1>
      <a class="cx-new" href="<?= e(url('me?new=1')) ?>"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path fill="currentColor" d="M11 5h2v6h6v2h-6v6h-2v-6H5v-2h6z"/></svg><span>Новое</span></a>
    </div>
    <?php if (count($tickets) > 3): ?>
    <div class="cx-tools">
      <label class="cx-search"><svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><path fill="currentColor" d="M10 4a6 6 0 1 0 3.9 10.6l4.7 4.7 1.4-1.4-4.7-4.7A6 6 0 0 0 10 4zm0 2a4 4 0 1 1 0 8 4 4 0 0 1 0-8z"/></svg><input type="search" placeholder="Поиск по обращениям" data-search aria-label="Поиск"></label>
      <div class="cx-chips" role="tablist">
        <button type="button" class="is-on" data-filter="all">Все</button>
        <button type="button" data-filter="active">Активные</button>
        <button type="button" data-filter="closed">Решённые</button>
      </div>
    </div>
    <?php endif; ?>
    <div class="cx-list">
      <?php if (!$tickets): ?>
        <div class="cx-empty"><div class="auth__orb auth__orb--sm" aria-hidden="true"><span></span><span></span><span></span></div><p>Пока обращений нет.<br>Задайте вопрос — ответим здесь и в <?= e($chan[$contact['channel']] ?? 'мессенджере') ?>.</p></div>
      <?php endif; ?>
      <?php foreach ($tickets as $i => $t): $s = $st[$t['status']]; $on = $open && $open['id'] === $t['id'] && !$new; ?>
        <a class="cx-tk<?= $on ? ' is-on' : '' ?>" href="<?= e(url('me?t=' . $t['public_id'])) ?>" style="--i:<?= $i ?>" data-st="<?= $t['status'] === 'closed' ? 'closed' : 'active' ?>" data-q="<?= e(mb_strtolower($t['public_id'] . ' ' . $t['subject'] . ' ' . $t['last'])) ?>">
          <span class="cx-tk__dot cx-tk__dot--<?= $s[1] ?>" aria-hidden="true"></span>
          <span class="cx-tk__main">
            <span class="cx-tk__row"><b><?= e(mb_substr((string) $t['subject'], 0, 60)) ?: 'Обращение' ?></b><time><?= e($short($t['last_message_at'] ?? $t['created_at'])) ?></time></span>
            <span class="cx-tk__row"><span class="cx-tk__last"><?= e($t['last']) ?></span><?php if ($t['unread'] && !$on && $t['status'] !== 'closed'): ?><em class="cx-badge"><?= (int) $t['unread'] ?></em><?php endif; ?></span>
            <span class="cx-tk__meta">#<?= e($t['public_id']) ?> · <?= $s[0] ?></span>
          </span>
        </a>
      <?php endforeach; ?>
      <p class="cx-none" data-none hidden>Ничего не нашлось</p>
    </div>
    <footer class="cx-side__foot">
      <span>🕘 <?= e($hours) ?></span>
      <span><a href="<?= e($legal['offer'] ?? url('legal/offer')) ?>">Оферта</a> · <a href="<?= e($legal['privacy']) ?>">Конфиденциальность</a></span>
    </footer>
  </aside>

  <section class="cx-chat" aria-label="Переписка">
    <div class="cx-bar">
      <a class="cx-back" href="<?= e(url('me')) ?>" data-back aria-label="К списку обращений"><svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><path fill="currentColor" d="M15.4 7.4 14 6l-6 6 6 6 1.4-1.4L10.8 12z"/></svg></a>
      <?php if (!$new): ?>
        <div class="cx-bar__info">
          <b><?= e(mb_substr((string) $open['subject'], 0, 70)) ?: 'Обращение' ?></b>
          <small>
            <?php if ($owner): ?><img src="<?= e(Agents::avatarUrl($owner)) ?>" alt="" width="18" height="18">Ведёт <?= e(Agents::publicName($owner)) ?><?php elseif ($closed): ?>#<?= e($open['public_id']) ?><?php else: ?><span class="live-dot"></span>Передали команде — первый свободный ответит<?php endif; ?>
          </small>
        </div>
        <span class="cx-pill cx-pill--<?= $st[$open['status']][1] ?>" data-status><?= $st[$open['status']][0] ?></span>
        <?php if (!$closed): ?><form method="post" action="<?= e(url('me/end')) ?>" class="cx-end"><input type="hidden" name="_csrf" value="<?= e($csrf) ?>"><input type="hidden" name="ticket" value="<?= e($open['public_id']) ?>"><button class="cx-end__btn" title="Завершить диалог" data-confirm="Завершить диалог? Если вопрос вернётся — просто напишите снова.">Завершить</button></form><?php endif; ?>
      <?php else: ?>
        <div class="cx-bar__info"><b>Новое обращение</b><small>Ответ придёт сюда и в <?= e($chan[$contact['channel']] ?? 'мессенджер') ?></small></div>
      <?php endif; ?>
    </div>

    <div class="cx-thread" data-thread<?= !$new ? ' data-updates="' . e(url('api/me/updates?t=' . $open['public_id'])) . '"' : '' ?>>
      <?php if ($new): ?>
        <div class="cx-hello">
          <div class="auth__orb auth__orb--sm" aria-hidden="true"><span></span><span></span><span></span></div>
          <h2>Чем помочь?</h2>
          <p>Выберите тему и опишите ситуацию — чем подробнее, тем быстрее решим. Можно приложить номер заказа или скрин в мессенджере.</p>
        </div>
      <?php else: $prev = ''; foreach ($messages as $m): $day = date('Y-m-d', $m['ts']); ?>
        <?php if ($day !== $prev): $prev = $day; ?><div class="cx-day" data-day="<?= $day ?>"><span><?= e($dayLabel($m['ts'])) ?></span></div><?php endif; ?>
        <div class="cx-msg<?= $m['me'] ? ' cx-msg--me' : '' ?>" data-id="<?= $m['id'] ?>">
          <?php if (!$m['me']): ?><?php if ($m['avatar']): ?><img class="cx-msg__ava" src="<?= e($m['avatar']) ?>" alt="" width="32" height="32"><?php else: ?><span class="cx-msg__ava cx-msg__ava--ai" aria-hidden="true">✦</span><?php endif; ?><?php endif; ?>
          <div class="cx-msg__b"><?php if ($m['name']): ?><small><?= e($m['name']) ?></small><?php endif; ?><p><?= nl2br(e($m['text'])) ?></p><time><?= e($m['time']) ?><?= $m['me'] && $m['via'] !== 'web' ? ' · из ' . e($chan[$m['via']] ?? '') : '' ?><?php if ($m['me']): ?> <i class="cx-tick" aria-label="доставлено">✓✓</i><?php endif; ?></time></div>
        </div>
      <?php endforeach; endif; ?>
      <?php if ($closed): ?>
        <div class="cx-done" data-done>
          <div class="cx-done__icon" aria-hidden="true">✓</div>
          <b>Обращение решено</b>
          <?php if ($open['rating'] === null): ?>
            <p>Как вам ответ? Оценка помогает команде.</p>
            <div class="cx-stars" data-rate="<?= e(url('me/rate')) ?>" data-ticket="<?= e($open['public_id']) ?>" role="radiogroup" aria-label="Оценка">
              <?php for ($i = 1; $i <= 5; $i++): ?><button type="button" data-score="<?= $i ?>" aria-label="<?= $i ?> из 5" style="--i:<?= $i ?>">★</button><?php endfor; ?>
            </div>
          <?php else: ?>
            <p>Ваша оценка: <span class="cx-stars cx-stars--static"><?= str_repeat('★', (int) $open['rating']) ?><span><?= str_repeat('★', 5 - (int) $open['rating']) ?></span></span> — спасибо!</p>
          <?php endif; ?>
          <p class="cx-done__hint">Вопрос остался? Просто напишите ниже — обращение откроется снова.</p>
        </div>
      <?php endif; ?>
      <span id="end"></span>
    </div>

    <form class="cx-composer" method="post" action="<?= e(url('me/send')) ?>" data-composer>
      <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
      <?php if (!$new): ?><input type="hidden" name="ticket" value="<?= e($open['public_id']) ?>"><?php else: ?><input type="hidden" name="new" value="1"><?php endif; ?>
      <?php if ($new): ?>
        <div class="cx-cats" role="radiogroup" aria-label="Тема обращения">
          <?php foreach ($cats as $k => [$ic, $label, $hint]): ?>
            <label style="--i:<?= array_search($k, array_keys($cats), true) ?>"><input type="radio" name="category" value="<?= $k ?>"<?= $k === 'question' ? ' checked' : '' ?>><span><i aria-hidden="true"><?= $ic ?></i><b><?= $label ?></b><small><?= $hint ?></small></span></label>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
      <?php if (!$consent): ?>
        <label class="cx-consent"><input type="checkbox" name="consent" value="1" required><span>Согласен(на) на <a href="<?= e($legal['consent']) ?>" target="_blank">обработку персональных данных</a></span></label>
      <?php endif; ?>
      <div class="cx-composer__row">
        <textarea name="text" rows="1" maxlength="4000" placeholder="<?= $closed ? 'Написать снова…' : ($new ? 'Опишите вопрос…' : 'Сообщение…') ?>" required data-grow enterkeyhint="send" aria-label="Сообщение"></textarea>
        <button class="cx-send" aria-label="Отправить" data-send><svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path fill="currentColor" d="M3.4 20.4 21 12 3.4 3.6 3.4 10l12.6 2-12.6 2z"/></svg></button>
      </div>
      <div class="cx-composer__hint"><span data-hint>Enter — отправить · Shift+Enter — новая строка</span><span data-count hidden></span></div>
    </form>
  </section>
</main>
<?php endif; ?>
</body>
</html>
