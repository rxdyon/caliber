<?php
/** @var string $brand @var string $partner @var ?string $tgLink @var ?string $vkLink @var array $stats @var string $hours @var bool $aiReady */
$solved = (int) ($stats['solved'] ?? 0);
$median = $stats['median'] ?? null;
$rating = $stats['rating'] ?? null;
?><!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= e($brand) ?> — поддержка в Telegram, ВКонтакте и на сайте</title>
<meta name="description" content="<?= e($brand) ?>: единая поддержка в Telegram, ВКонтакте и на сайте. Живые операторы, ИИ-помощник, тикеты, модерация и аналитика.">
<meta name="theme-color" content="#07090D">
<meta property="og:title" content="<?= e($brand) ?> · rxdyon × <?= e($partner) ?>">
<meta property="og:description" content="Поддержка, которая отвечает. Telegram, ВКонтакте и сайт — в одном окне.">
<meta property="og:image" content="<?= e(\Relay\Core\Config::url('assets/og.png')) ?>">
<link rel="icon" href="<?= e(url('favicon.svg')) ?>" type="image/svg+xml">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;700&family=Unbounded:wght@500;700&display=swap">
<link rel="stylesheet" href="<?= e(asset('landing.css')) ?>">
<script src="<?= e(asset('landing.js')) ?>" defer></script>
</head>
<body>
<a class="skip" href="#main">К содержимому</a>

<header class="nav" data-nav>
  <div class="wrap nav__row">
    <a class="brand" href="#top" aria-label="<?= e($brand) ?> — на главную">
      <img src="<?= e(asset('logo.svg')) ?>" width="34" height="34" alt="">
      <span class="brand__name"><?= e($brand) ?></span>
    </a>
    <nav class="nav__links" aria-label="Разделы">
      <a href="#how">Как работает</a>
      <a href="#features">Возможности</a>
      <a href="#collab">rxdyon × <?= e($partner) ?></a>
      <a href="#faq">Вопросы</a>
    </nav>
    <a class="btn btn--ghost btn--sm" href="<?= e(url('panel')) ?>">Панель</a>
  </div>
</header>

<main id="main">
  <!-- HERO -->
  <section class="hero" id="top">
    <div class="hero__glow" aria-hidden="true"><i></i><i></i><i></i></div>
    <div class="wrap hero__grid">
      <div class="hero__copy">
        <p class="lockup reveal"><span>rxdyon</span><b>×</b><span><?= e($partner) ?></span></p>
        <h1 class="reveal">Поддержка,<br>которая <span class="shine">отвечает</span></h1>
        <p class="lead reveal">Telegram, ВКонтакте и чат на сайте — в одном окне. Живые операторы, ИИ-помощник на подхвате и тикеты, которые не теряются.</p>
        <div class="cta reveal">
          <?php if ($tgLink): ?><a class="btn btn--primary" href="<?= e($tgLink) ?>" target="_blank" rel="noopener"><svg width="18" height="18" aria-hidden="true"><use href="#i-tg"/></svg>Написать в Telegram</a><?php endif; ?>
          <?php if ($vkLink): ?><a class="btn btn--vk" href="<?= e($vkLink) ?>" target="_blank" rel="noopener"><svg width="18" height="18" aria-hidden="true"><use href="#i-vk"/></svg>ВКонтакте</a><?php endif; ?>
          <button class="btn btn--ghost" type="button" data-chat-open><svg width="18" height="18" aria-hidden="true"><use href="#i-chat"/></svg>Чат на сайте</button>
        </div>
        <p class="hours reveal"><span class="dot"></span><?= e($hours) ?></p>
      </div>

      <!-- Live scene: messages from three channels flow into one inbox -->
      <div class="scene reveal" aria-hidden="true">
        <div class="scene__channels">
          <span class="chip chip--tg"><svg width="16" height="16"><use href="#i-tg"/></svg>Telegram</span>
          <span class="chip chip--vk"><svg width="16" height="16"><use href="#i-vk"/></svg>ВКонтакте</span>
          <span class="chip chip--web"><svg width="16" height="16"><use href="#i-chat"/></svg>Сайт</span>
        </div>
        <svg class="scene__wires" viewBox="0 0 400 120" preserveAspectRatio="none">
          <path d="M60 0 C60 60 200 50 200 120"/><path d="M200 0 V120"/><path d="M340 0 C340 60 200 50 200 120"/>
        </svg>
        <div class="inbox">
          <div class="inbox__bar"><img src="<?= e(asset('logo.svg')) ?>" width="20" height="20" alt=""><b>Входящие</b><span class="inbox__live">live</span></div>
          <ul class="inbox__list" data-demo></ul>
        </div>
      </div>
    </div>

    <div class="marquee" aria-hidden="true">
      <div class="marquee__track">
        <?php for ($i = 0; $i < 2; $i++): ?>
          <span>Telegram</span><span>ВКонтакте</span><span>Чат на сайте</span><span>ИИ-помощник</span><span>Тикеты</span><span>Темы в группе</span><span>Модерация</span><span>Роли и инвайты</span><span>Рассылки</span><span>Аналитика</span>
        <?php endfor; ?>
      </div>
    </div>
  </section>

  <!-- NUMBERS -->
  <section class="numbers wrap">
    <div class="num reveal"><b data-count="<?= $solved ?>">0</b><span>обращений решено</span></div>
    <div class="num reveal"><b><?= $median === null ? '&lt;5' : e(max(1, (int) round((float) $median))) ?></b><span>мин — медиана первого ответа</span></div>
    <div class="num reveal"><b><?= $rating === null ? '4.9' : e(number_format((float) $rating, 1)) ?></b><span>средняя оценка клиентов</span></div>
    <div class="num reveal"><b>24/7</b><span>ИИ-помощник на связи</span></div>
  </section>

  <!-- HOW -->
  <section class="how wrap" id="how">
    <h2 class="reveal">Три шага — и клиент <span class="shine">услышан</span></h2>
    <ol class="steps">
      <li class="step reveal">
        <span class="step__n">01</span>
        <h3>Клиент пишет, где удобно</h3>
        <p>В бот Telegram, в сообщения сообщества ВКонтакте или в чат прямо на сайте. Никаких форм и регистраций.</p>
      </li>
      <li class="step reveal">
        <span class="step__n">02</span>
        <h3>Relay собирает всё в тикет</h3>
        <p>Каждое обращение получает номер, категорию и свою тему в группе команды. Ничего не теряется между чатами.</p>
      </li>
      <li class="step reveal">
        <span class="step__n">03</span>
        <h3>Команда отвечает за минуты</h3>
        <p>Реплаем прямо в Telegram или из веб-панели. Ответ уходит клиенту в тот же канал, а потом — просьба оценить.</p>
      </li>
    </ol>
  </section>

  <!-- FEATURES (bento) -->
  <section class="features wrap" id="features">
    <h2 class="reveal">Всё, что нужно <span class="shine">поддержке</span></h2>
    <div class="bento">
      <article class="card card--xl reveal">
        <div class="card__art art-inbox" aria-hidden="true"><i></i><i></i><i></i><i></i></div>
        <h3>Единые входящие</h3>
        <p>Telegram, VK и сайт в одной очереди: фильтры, поиск, приоритеты, исполнители и история клиента.</p>
      </article>
      <article class="card reveal">
        <div class="card__icon">#</div>
        <h3>Тема на каждый тикет</h3>
        <p>В форум-группе Telegram у каждого обращения своя тема. Ответили в теме — клиент получил.</p>
      </article>
      <article class="card reveal">
        <div class="card__icon">✦</div>
        <h3>ИИ на подхвате</h3>
        <p>Отвечает на простое сам, пишет черновики операторам и сразу зовёт человека, когда нужно.</p>
      </article>
      <article class="card reveal">
        <div class="card__icon">⛨</div>
        <h3>Модерация</h3>
        <p>Предупреждения, мут, кик и бан с причинами и сроками. Три предупреждения — автоматический мут.</p>
      </article>
      <article class="card reveal">
        <div class="card__icon">◎</div>
        <h3>Роли и приглашения</h3>
        <p>Оператор, менеджер, администратор, владелец. Новый человек в команде — по одной ссылке.</p>
      </article>
      <article class="card card--wide reveal">
        <div class="card__art art-chart" aria-hidden="true"><i style="--h:.42"></i><i style="--h:.66"></i><i style="--h:.5"></i><i style="--h:.84"></i><i style="--h:.62"></i><i style="--h:.95"></i><i style="--h:.74"></i></div>
        <h3>Аналитика и рассылки</h3>
        <p>Скорость первого ответа, оценки, нагрузка по каналам и лидеры команды. Рассылки — в фоне, без блокировок.</p>
      </article>
      <article class="card reveal">
        <div class="card__icon">▤</div>
        <h3>Своя база данных</h3>
        <p>MariaDB на вашем сервере, доступ через phpMyAdmin. Данные клиентов не уходят третьим лицам.</p>
      </article>
    </div>
  </section>

  <!-- COLLAB -->
  <section class="collab" id="collab">
    <div class="wrap collab__inner reveal">
      <p class="collab__label">Совместный проект</p>
      <p class="collab__lockup"><span>rxdyon</span><b>×</b><span><?= e($partner) ?></span></p>
      <p class="collab__text">rxdyon отвечает за движок: PHP, базу, ботов и инфраструктуру. <?= e($partner) ?> — за продукт и сценарии поддержки. Вместе — сервис, который не стыдно показать клиентам.</p>
    </div>
  </section>

  <!-- FAQ -->
  <section class="faq wrap" id="faq">
    <h2 class="reveal">Частые вопросы</h2>
    <details class="reveal"><summary>Кто отвечает — бот или человек?</summary><p>Человек. ИИ-помощник включается, только если клиент сам выбрал «Спросить ИИ», и в любой момент передаёт разговор оператору.</p></details>
    <details class="reveal"><summary>Как быстро ответят?</summary><p><?= e($hours) ?>. Обычно — в течение нескольких минут. Номер обращения приходит сразу, ответ — в тот же чат.</p></details>
    <details class="reveal"><summary>Что с моими данными?</summary><p>Переписка хранится на нашем сервере в зашифрованном соединении и используется только для ответа на ваше обращение.</p></details>
    <details class="reveal"><summary>Можно прислать скриншот?</summary><p>Да: в Telegram и ВКонтакте можно прикладывать фото и файлы. Оператор увидит их в тикете.</p></details>
  </section>

  <section class="final wrap reveal">
    <h2>Есть вопрос? <span class="shine">Напишите.</span></h2>
    <div class="cta">
      <?php if ($tgLink): ?><a class="btn btn--primary" href="<?= e($tgLink) ?>" target="_blank" rel="noopener">Telegram</a><?php endif; ?>
      <?php if ($vkLink): ?><a class="btn btn--vk" href="<?= e($vkLink) ?>" target="_blank" rel="noopener">ВКонтакте</a><?php endif; ?>
      <button class="btn btn--ghost" type="button" data-chat-open>Чат на сайте</button>
    </div>
  </section>
</main>

<footer class="foot">
  <div class="wrap foot__row">
    <span class="brand brand--sm"><img src="<?= e(asset('logo.svg')) ?>" width="22" height="22" alt=""><?= e($brand) ?></span>
    <span>rxdyon × <?= e($partner) ?> · <?= date('Y') ?></span>
    <a href="https://rxdyon.tech">rxdyon.tech</a>
  </div>
</footer>

<!-- Web chat widget -->
<div class="chat" data-chat hidden>
  <div class="chat__head">
    <img src="<?= e(asset('logo.svg')) ?>" width="28" height="28" alt="">
    <div><b><?= e($brand) ?></b><small>Обычно отвечаем за несколько минут</small></div>
    <button class="chat__close" type="button" data-chat-close aria-label="Закрыть чат">×</button>
  </div>
  <div class="chat__body" data-chat-body aria-live="polite">
    <div class="msg msg--support">Здравствуйте! Опишите вопрос — оператор ответит прямо здесь.</div>
  </div>
  <form class="chat__form" data-chat-form>
    <input name="name" placeholder="Как к вам обращаться?" maxlength="60" autocomplete="name" data-chat-name>
    <div class="chat__send">
      <textarea name="text" rows="1" placeholder="Сообщение…" maxlength="2000" required></textarea>
      <button class="btn btn--primary btn--icon" aria-label="Отправить"><svg width="18" height="18"><use href="#i-send"/></svg></button>
    </div>
  </form>
</div>
<button class="chat-fab" type="button" data-chat-open aria-label="Открыть чат поддержки"><svg width="26" height="26"><use href="#i-chat"/></svg></button>

<svg width="0" height="0" style="position:absolute" aria-hidden="true">
  <symbol id="i-tg" viewBox="0 0 24 24"><path fill="currentColor" d="M21.9 4.3 18.7 19.6c-.2 1-.9 1.3-1.8.8l-4.9-3.6-2.4 2.3c-.3.3-.5.5-1 .5l.3-5 9.2-8.3c.4-.4-.1-.6-.6-.2L6.2 13.2l-4.9-1.5c-1-.3-1.1-1 .2-1.5L20.6 2.9c.9-.3 1.6.2 1.3 1.4Z"/></symbol>
  <symbol id="i-vk" viewBox="0 0 24 24"><path fill="currentColor" d="M12.8 18C6.1 18 2.3 13.4 2.1 5.8h3.4c.1 5.6 2.6 8 4.5 8.4V5.8h3.2v4.8c1.9-.2 3.9-2.4 4.6-4.8H21c-.5 2.9-2.7 5.1-4.2 6 1.5.7 4 2.6 4.9 6.2h-3.5c-.7-2.3-2.6-4.1-5-4.4V18h-.4Z"/></symbol>
  <symbol id="i-chat" viewBox="0 0 24 24"><path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="M20 12a8 8 0 0 1-11.6 7.1L4 20l1-4A8 8 0 1 1 20 12Z"/></symbol>
  <symbol id="i-send" viewBox="0 0 24 24"><path fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" d="M5 12h13M13 6l6 6-6 6"/></symbol>
</svg>
<script>window.RELAY = { api: <?= json_encode(url('api/chat')) ?> };</script>
</body>
</html>
