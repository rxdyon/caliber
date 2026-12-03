<?php
/** @var string $brand @var string $partner @var ?string $tgLink @var ?string $vkLink @var array $stats @var string $hours @var bool $aiReady @var array $legal @var array $operator @var string $voice */
$solved = (int) ($stats['solved'] ?? 0);
$median = $stats['median'] ?? null;
$rating = $stats['rating'] ?? null;
$crew = [['Алина', 'a7'], ['Марк', 'k2'], ['Соня', 'q9'], ['Илья', 'm4'], ['Вера', 'z1']];
?><!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= e($brand) ?> — поддержка в Telegram, ВКонтакте и на сайте</title>
<script>document.documentElement.classList.add('js')</script>
<meta name="description" content="<?= e($brand) ?>: поддержка в Telegram, ВКонтакте и на сайте. Живые операторы с номерами, шаблоны ответов, ИИ-помощник с голосом и рабочая группа команды.">
<meta name="theme-color" content="#05070B">
<meta property="og:title" content="<?= e($brand) ?> · rxdyon × <?= e($partner) ?>">
<meta property="og:description" content="Поддержка, которая отвечает. Telegram, ВКонтакте и сайт — в одном окне.">
<meta property="og:image" content="<?= e(\Relay\Core\Config::url('assets/og.png')) ?>">
<meta name="view-transition" content="same-origin">
<link rel="icon" href="<?= e(url('favicon.svg')) ?>" type="image/svg+xml">
<link rel="preload" href="<?= e(asset('fonts/unbounded-cyrillic.woff2')) ?>" as="font" type="font/woff2" crossorigin>
<link rel="preload" href="<?= e(asset('fonts/onest-cyrillic.woff2')) ?>" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="<?= e(asset('landing.css')) ?>">
<script src="<?= e(asset('landing.js')) ?>" defer></script>
</head>
<body>
<a class="skip" href="#main">К содержимому</a>
<div class="grain" aria-hidden="true"></div>

<header class="nav" data-nav>
  <div class="wrap nav__row">
    <a class="nav__brand" href="#top" aria-label="<?= e($brand) ?> — на главную"><?= logo(36) ?><span><?= e($brand) ?></span></a>
    <nav class="nav__links" aria-label="Разделы">
      <a href="#how">Как работает</a>
      <a href="#features">Возможности</a>
      <a href="#team">Команда</a>
      <a href="#faq">Вопросы</a>
      <a href="<?= e(url('status')) ?>" class="nav__status"><i class="live-dot" aria-hidden="true"></i>Статус</a>
    </nav>
    <a class="btn btn--glass btn--sm" href="<?= e(url('me')) ?>" data-magnetic>Кабинет</a>
  </div>
</header>

<main id="main">
  <!-- HERO: raymarched liquid-glass orb (WebGL) + kinetic headline -->
  <section class="hero" id="top">
    <canvas class="hero__gl" data-gl aria-hidden="true"></canvas>
    <div class="hero__fallback" aria-hidden="true"><i></i><i></i><i></i></div>
    <div class="wrap hero__inner">
      <p class="lockup" data-rise><span>rxdyon</span><b>×</b><span><?= e($partner) ?></span></p>
      <h1 class="kinetic" data-kinetic aria-label="Поддержка, которая отвечает">
        <span class="kinetic__line">Поддержка,</span>
        <span class="kinetic__line">которая <em>отвечает</em></span>
      </h1>
      <p class="lead" data-rise>Telegram, ВКонтакте и чат на сайте — в одной очереди. Живые люди с именами и номерами, подробные шаблоны ответов и ИИ-помощник, который говорит голосом <?= e($voice) ?>.</p>
      <div class="cta" data-rise>
        <?php if ($tgLink): ?><a class="btn btn--primary" href="<?= e($tgLink) ?>" target="_blank" rel="noopener" data-magnetic><svg width="18" height="18" aria-hidden="true"><use href="#i-tg"/></svg>Написать в Telegram</a><?php endif; ?>
        <?php if ($vkLink): ?><a class="btn btn--vk" href="<?= e($vkLink) ?>" target="_blank" rel="noopener" data-magnetic><svg width="18" height="18" aria-hidden="true"><use href="#i-vk"/></svg>ВКонтакте</a><?php endif; ?>
        <button class="btn btn--glass" type="button" data-chat-open data-magnetic><svg width="18" height="18" aria-hidden="true"><use href="#i-chat"/></svg>Чат на сайте</button>
      </div>
      <p class="hours" data-rise><span class="pulse"></span><?= e($hours) ?></p>
    </div>
    <a class="hero__scroll" href="#numbers" aria-label="Листать дальше"><span></span></a>
  </section>

  <!-- NUMBERS -->
  <section class="numbers wrap" id="numbers">
    <div class="num reveal"><b data-count="<?= $solved ?>">0</b><span>обращений решено</span></div>
    <div class="num reveal"><b><?= $median === null ? '&lt;5' : e(max(1, (int) round((float) $median))) ?><small>мин</small></b><span>медиана первого ответа</span></div>
    <div class="num reveal"><b><?= $rating === null ? '—' : e(number_format((float) $rating, 1)) ?></b><span>средняя оценка клиентов</span></div>
    <div class="num reveal"><b>24/7</b><span>ИИ-помощник на связи</span></div>
  </section>

  <!-- HOW: sticky 3D stack, the active card follows the scroll -->
  <section class="how" id="how" data-how>
    <div class="wrap how__grid">
      <div class="how__copy">
        <p class="eyebrow">Как это работает</p>
        <h2>Три шага — и клиент <span class="shine">услышан</span></h2>
        <ol class="how__steps">
          <li data-step="0"><b>01</b><div><h3>Клиент пишет, где удобно</h3><p>Бот в Telegram, сообщения сообщества ВКонтакте или чат на сайте. Один раз — согласие на обработку данных, дальше никаких форм.</p></div></li>
          <li data-step="1"><b>02</b><div><h3>Relay собирает тикет</h3><p>Номер, категория, вложения и голосовые с расшифровкой. В рабочей группе у тикета своя тема — команда видит всё сразу.</p></div></li>
          <li data-step="2"><b>03</b><div><h3>Команда отвечает за минуты</h3><p>Реплаем в Telegram, командой <code>!payment</code> или из панели. Клиент видит имя и номер сотрудника, а потом оценивает ответ.</p></div></li>
        </ol>
      </div>
      <div class="how__stage" aria-hidden="true">
        <div class="stack" data-stack>
          <div class="sc sc--0">
            <div class="sc__bar"><span class="chip chip--tg">Telegram</span><span class="chip chip--vk">VK</span><span class="chip chip--web">Сайт</span></div>
            <div class="sc__msg sc__msg--in">Здравствуйте! Оплатил подписку, но доступ не появился</div>
            <div class="sc__msg sc__msg--in sc__msg--file">📎 чек.pdf</div>
            <div class="sc__consent"><i></i>Согласие на обработку ПД · принято</div>
          </div>
          <div class="sc sc--1">
            <div class="sc__ticket"><b>#K7Q2MX</b><span>Оплата · высокий приоритет</span></div>
            <div class="sc__row"><i class="dot dot--g"></i>Тема создана в группе «Поддержка»</div>
            <div class="sc__row"><i class="dot dot--c"></i>Вложение и голосовое — расшифровано</div>
            <div class="sc__row"><i class="dot dot--v"></i>🧭 Подсказка: шаблон <code>!payment</code></div>
          </div>
          <div class="sc sc--2">
            <div class="sc__agent"><img src="<?= e(url('a/a7.svg')) ?>" width="40" height="40" alt="" loading="lazy"><div><b>Алина · #007</b><small>отвечает</small></div></div>
            <div class="sc__msg sc__msg--out">Алина, #007: Нашла платёж — доступ уже открыт. Перезапустите приложение, пожалуйста.</div>
            <div class="sc__stars">★★★★★</div>
          </div>
        </div>
      </div>
    </div>
  </section>

  <!-- FEATURES: bento with 3D tilt and glare -->
  <section class="features wrap" id="features">
    <p class="eyebrow reveal">Возможности</p>
    <h2 class="reveal">Всё, что нужно <span class="shine">поддержке</span></h2>
    <div class="bento">
      <article class="card card--xl reveal" data-tilt>
        <div class="card__art art-macros" aria-hidden="true">
          <span><code>!hi</code> Приветствие и взятие в работу</span><span><code>!payment</code> Проверка платежа</span><span><code>!refund</code> Возврат оформлен</span><span><code>!pd_delete</code> Отзыв согласия по 152-ФЗ</span>
        </div>
        <h3>Шаблоны с инструкцией</h3>
        <p>20+ готовых ответов по категориям. У каждого — когда применять, чек-лист шагов для сотрудника и переменные: имя клиента, номер тикета, ваш номер. В группе достаточно написать <code>!payment</code>.</p>
      </article>
      <article class="card card--tall reveal" data-tilt>
        <div class="card__art art-manager" aria-hidden="true">
          <span class="bub bub--me">Релей, что в очереди?</span>
          <span class="bub">🧭 Открыто 4, без исполнителя 1. Дольше всех ждёт #K7Q2MX — 12 мин.</span>
        </div>
        <h3>Чат-менеджер команды</h3>
        <p>Работает только в группе поддержки: сводка, очередь, поиск тикета, подсказка шаблона и разбор сложного случая по запросу.</p>
      </article>
      <article class="card reveal" data-tilt>
        <div class="card__art art-voice" aria-hidden="true"><?php for ($i = 0; $i < 18; $i++): ?><i style="--i:<?= $i ?>"></i><?php endfor; ?></div>
        <h3>Голос <?= e($voice) ?></h3>
        <p>ИИ-ответ можно послушать: озвучка Gemini, кэш фраз, отправка как голосовое — за доли секунды.</p>
      </article>
      <article class="card reveal" data-tilt>
        <div class="card__icon">#</div>
        <h3>Тема на каждый тикет</h3>
        <p>Форум-группа Telegram: ответили в теме — клиент получил. Без прав на темы — карточки и реплаи.</p>
      </article>
      <article class="card reveal" data-tilt>
        <div class="card__icon">§</div>
        <h3>152-ФЗ из коробки</h3>
        <p>Отдельное согласие, журнал с версией документа, отзыв командой /revoke и автоудаление через 30 дней.</p>
      </article>
      <article class="card card--wide reveal" data-tilt>
        <div class="card__art art-chart" aria-hidden="true"><i style="--h:.42"></i><i style="--h:.66"></i><i style="--h:.5"></i><i style="--h:.84"></i><i style="--h:.62"></i><i style="--h:.95"></i><i style="--h:.74"></i><i style="--h:.88"></i></div>
        <h3>SLA, аналитика и порядок</h3>
        <p>Напоминание в группу, если клиент ждёт дольше 15 минут, автозакрытие молчащих тикетов, скорость ответа, оценки и лидеры недели.</p>
      </article>
    </div>
  </section>

  <!-- TEAM: numbered staff with generated avatars -->
  <section class="crew wrap" id="team">
    <div class="crew__copy reveal">
      <p class="eyebrow">Команда</p>
      <h2>У каждого — <span class="shine">номер и лицо</span></h2>
      <p>Сотрудник получает персональный номер и сгенерированную аватарку. Клиент видит, кто ему ответил, а руководитель — кто сколько закрыл.</p>
    </div>
    <ul class="crew__list" aria-label="Пример карточек сотрудников">
      <?php foreach ($crew as $i => [$n, $seed]): ?>
        <li class="reveal" data-tilt style="--d:<?= $i * 0.06 ?>s"><img src="<?= e(url('a/' . $seed . '.svg')) ?>" width="64" height="64" alt="" loading="lazy"><b><?= e($n) ?></b><span>#<?= str_pad((string) ($i * 3 + 1), 3, '0', STR_PAD_LEFT) ?></span></li>
      <?php endforeach; ?>
    </ul>
  </section>

  <!-- COLLAB -->
  <section class="collab" id="collab">
    <div class="wrap collab__inner reveal">
      <p class="eyebrow">Совместный проект</p>
      <p class="collab__lockup"><span>rxdyon</span><b>×</b><span><?= e($partner) ?></span></p>
      <p class="collab__text">rxdyon отвечает за движок: PHP, базу, ботов и инфраструктуру. <?= e($partner) ?> — за продукт и сценарии поддержки.</p>
    </div>
  </section>

  <!-- FAQ -->
  <section class="faq wrap" id="faq">
    <p class="eyebrow reveal">Вопросы</p>
    <h2 class="reveal">Частые вопросы</h2>
    <details class="reveal"><summary>Кто отвечает — бот или человек?</summary><p>Человек. ИИ-помощник включается, только если вы сами выбрали «Спросить ИИ», и в любой момент передаёт разговор сотруднику.</p></details>
    <details class="reveal"><summary>Как быстро ответят?</summary><p><?= e($hours) ?>. Номер обращения приходит сразу, ответ — в тот же чат.</p></details>
    <details class="reveal"><summary>Что с моими данными?</summary><p>Данные хранятся на сервере в России и используются только для ответа на обращение. Условия — в <a href="<?= e($legal['privacy']) ?>">политике</a> и <a href="<?= e($legal['consent']) ?>">согласии</a>. Отозвать согласие можно командой /revoke.</p></details>
    <details class="reveal"><summary>Можно прислать скриншот или голосовое?</summary><p>Да: фото, файлы и голосовые сообщения. Голосовые расшифровываются, чтобы сотрудник быстрее понял суть.</p></details>
  </section>

  <section class="final wrap reveal">
    <h2>Есть вопрос? <span class="shine">Напишите.</span></h2>
    <div class="cta">
      <?php if ($tgLink): ?><a class="btn btn--primary" href="<?= e($tgLink) ?>" target="_blank" rel="noopener" data-magnetic>Telegram</a><?php endif; ?>
      <?php if ($vkLink): ?><a class="btn btn--vk" href="<?= e($vkLink) ?>" target="_blank" rel="noopener" data-magnetic>ВКонтакте</a><?php endif; ?>
      <button class="btn btn--glass" type="button" data-chat-open data-magnetic>Чат на сайте</button>
    </div>
  </section>
</main>

<footer class="foot">
  <div class="wrap foot__grid">
    <div class="foot__brand"><?= logo(30, false) ?><div><b><?= e($brand) ?></b><span>rxdyon × <?= e($partner) ?> · <?= date('Y') ?></span></div></div>
    <nav class="foot__links" aria-label="Документы">
      <a href="<?= e($legal['offer']) ?>">Пользовательское соглашение</a>
      <a href="<?= e($legal['privacy']) ?>">Политика обработки ПД</a>
      <a href="<?= e($legal['consent']) ?>">Согласие на обработку ПД</a>
      <a href="<?= e(url('status')) ?>">Статус систем</a>
    </nav>
    <p class="foot__req"><?= e($operator['name']) ?>, <?= e($operator['status']) ?> · ИНН <?= e($operator['inn']) ?> · <a href="mailto:<?= e($operator['email']) ?>"><?= e($operator['email']) ?></a> · <a href="<?= e($operator['site']) ?>"><?= e(preg_replace('~^https?://~', '', $operator['site'])) ?></a></p>
  </div>
</footer>

<!-- Web chat widget -->
<div class="chat" data-chat hidden>
  <div class="chat__head">
    <?= logo(30) ?>
    <div><b><?= e($brand) ?></b><small>Обычно отвечаем за несколько минут</small></div>
    <button class="chat__close" type="button" data-chat-close aria-label="Закрыть чат">×</button>
  </div>
  <div class="chat__body" data-chat-body aria-live="polite">
    <div class="msg msg--support">Здравствуйте! Опишите вопрос — сотрудник ответит прямо здесь.</div>
  </div>
  <form class="chat__form" data-chat-form>
    <input name="name" placeholder="Как к вам обращаться?" maxlength="60" autocomplete="name" data-chat-name>
    <label class="chat__consent" data-chat-consent><input type="checkbox" name="consent" value="1"> <span>Даю <a href="<?= e($legal['consent']) ?>" target="_blank">согласие на обработку персональных данных</a> и принимаю <a href="<?= e($legal['offer']) ?>" target="_blank">соглашение</a></span></label>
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
