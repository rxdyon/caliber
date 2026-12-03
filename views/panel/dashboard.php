<?php /** @var array $stats @var array $insights @var array $pulse @var array $queue @var array $agent */
use Relay\Domain\Agents;
use Relay\AI\Triage;
$series = array_values($stats['series']);
$max = max(1, ...array_map(static fn($d) => max($d['created'], $d['closed']), $series));
$channels = ['telegram' => 'Telegram', 'vk' => 'ВКонтакте', 'web' => 'Сайт'];
$total = max(1, array_sum($stats['by_channel']));
$h = (int) date('G');
$hello = $h < 5 ? 'Доброй ночи' : ($h < 12 ? 'Доброе утро' : ($h < 18 ? 'Добрый день' : 'Добрый вечер'));
$first = explode(' ', (string) $agent['name'])[0];
$months = ['января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];
$week = ['воскресенье', 'понедельник', 'вторник', 'среда', 'четверг', 'пятница', 'суббота'];
// sparkline path for created tickets
$spark = static function (array $vals, int $w = 120, int $hgt = 34): string {
    $n = count($vals); $m = max(1, ...$vals);
    $pts = [];
    foreach ($vals as $i => $v) {
        $pts[] = round($i * $w / max(1, $n - 1), 1) . ',' . round($hgt - 3 - ($v / $m) * ($hgt - 6), 1);
    }
    return 'M' . implode(' L', $pts);
};
$created = array_map(static fn($d) => $d['created'], $series);
$closed = array_map(static fn($d) => $d['closed'], $series);
$sla = $insights['sla'];
$circ = 2 * M_PI * 42;
$heatMax = max(1, ...array_merge(...$insights['heat']));
$days = ['Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс'];
$csatTotal = max(1, array_sum($insights['csat']));
$moodTotal = array_sum($insights['mood']);
?>
<section class="bn-hero" data-tilt>
  <div class="bn-hero__text">
    <p class="bn-eyebrow"><?= e(mb_convert_case($week[(int) date('w')], MB_CASE_TITLE)) ?>, <?= (int) date('j') ?> <?= $months[(int) date('n') - 1] ?> · <span data-clock><?= date('H:i') ?></span> МСК</p>
    <h1 class="bn-hello"><?= e($hello) ?>, <span class="grad-text"><?= e($first) ?></span></h1>
    <p class="muted"><?php if ($pulse['waiting']): ?>Клиенты ждут ответа в <b data-pulse="waiting"><?= $pulse['waiting'] ?></b> <?= e(plural($pulse['waiting'], 'тикете', 'тикетах', 'тикетах')) ?>.<?php else: ?>Сейчас никто не ждёт ответа — можно разобрать шаблоны или сценарий.<?php endif; ?></p>
    <div class="bn-hero__actions">
      <a class="btn btn--primary" href="<?= e(url('panel/tickets')) ?>">Открыть очередь</a>
      <button class="btn btn--ghost" type="button" data-palette-open>Поиск <kbd>⌘K</kbd></button>
    </div>
  </div>
  <div class="bn-live">
    <div class="bn-live__item"><b data-pulse="open" data-count="<?= $pulse['open'] ?>">0</b><small>открыто</small></div>
    <div class="bn-live__item"><b data-pulse="unassigned" data-count="<?= $pulse['unassigned'] ?>">0</b><small>без исполнителя</small></div>
    <div class="bn-live__item"><b data-pulse="today" data-count="<?= $pulse['today'] ?>">0</b><small>сегодня</small></div>
    <div class="bn-team" data-online>
      <?php foreach (array_slice($pulse['online'], 0, 6) as $i => $a): ?><img src="<?= e(Agents::avatarUrl(['avatar_seed' => $a['seed'], 'id' => $a['id']])) ?>" width="34" height="34" alt="" title="<?= e($a['name']) ?> · <?= e(Agents::tag($a)) ?>" style="--i:<?= $i ?>"><?php endforeach; ?>
      <small><span class="live-dot"></span><span data-online-count><?= count($pulse['online']) ?></span> в сети</small>
    </div>
  </div>
  <div class="bn-hero__orb" aria-hidden="true"><i></i><i></i><i></i><b></b></div>
</section>

<section class="bento">
  <article class="tile tile--kpi" style="--d:0">
    <small>Первый ответ · p50</small>
    <b><?= e(human_minutes($insights['p50'])) ?></b>
    <span>p90 — <?= e(human_minutes($insights['p90'])) ?></span>
    <svg class="spark" viewBox="0 0 120 34" preserveAspectRatio="none" aria-hidden="true"><path d="<?= $spark($closed) ?>" pathLength="1"/></svg>
  </article>
  <article class="tile tile--kpi" style="--d:1">
    <small>Новых за 14 дней</small>
    <b data-count="<?= array_sum($created) ?>">0</b>
    <span>закрыто <?= $stats['closed_period'] ?></span>
    <svg class="spark spark--b" viewBox="0 0 120 34" preserveAspectRatio="none" aria-hidden="true"><path d="<?= $spark($created) ?>" pathLength="1"/></svg>
  </article>
  <article class="tile tile--ring" style="--d:2">
    <svg viewBox="0 0 100 100" class="ring" aria-hidden="true">
      <circle cx="50" cy="50" r="42" class="ring__bg"/>
      <circle cx="50" cy="50" r="42" class="ring__fg" style="--c:<?= round($circ, 2) ?>;--v:<?= round($circ * (1 - ($sla ?? 0) / 100), 2) ?>"/>
    </svg>
    <div><b><?= $sla !== null ? $sla . '%' : '—' ?></b><small>в SLA · <?= (int) $insights['sla_min'] ?> мин</small></div>
  </article>
  <article class="tile tile--csat" style="--d:3">
    <small>Удовлетворённость</small>
    <b><?= $insights['csat_pct'] !== null ? $insights['csat_pct'] . '%' : '—' ?></b>
    <div class="csat"><?php for ($s = 5; $s >= 1; $s--): $n = $insights['csat'][$s]; ?>
      <div><span><?= $s ?>★</span><i style="--w:<?= round($n / $csatTotal, 3) ?>"></i><em><?= $n ?></em></div>
    <?php endfor; ?></div>
  </article>

  <article class="tile tile--chart" style="--d:4">
    <h2>Нагрузка за 14 дней</h2>
    <div class="chart" role="img" aria-label="Новые и закрытые тикеты по дням">
      <?php foreach ($stats['series'] as $day => $d): ?>
        <div class="chart__col" title="<?= e(date('d.m', strtotime($day))) ?>: новых <?= $d['created'] ?>, закрыто <?= $d['closed'] ?>">
          <i style="--h:<?= round($d['created'] / $max, 3) ?>"></i><i class="alt" style="--h:<?= round($d['closed'] / $max, 3) ?>"></i>
          <span><?= e(date('d', strtotime($day))) ?></span>
        </div>
      <?php endforeach; ?>
    </div>
    <p class="legend"><span class="sw"></span>новые <span class="sw alt"></span>закрытые</p>
  </article>

  <article class="tile tile--feed" style="--d:5">
    <h2><span class="live-dot"></span>Прямо сейчас</h2>
    <ol class="feed" data-feed>
      <?php foreach ($pulse['events'] as $ev): ?>
        <li data-id="<?= $ev['id'] ?>" class="feed__<?= e($ev['kind']) ?>"><a href="<?= e(url('panel/tickets/' . $ev['tid'])) ?>"><b><?= e($ev['who']) ?></b><span><?= e($ev['text']) ?></span><time data-ts="<?= $ev['at'] ?>"><?= e(ago(date('Y-m-d H:i:s', $ev['at']))) ?></time></a></li>
      <?php endforeach; ?>
      <?php if (!$pulse['events']): ?><li class="feed__empty">Событий пока нет.</li><?php endif; ?>
    </ol>
  </article>

  <article class="tile tile--heat" style="--d:6">
    <h2>Когда пишут клиенты <small class="muted">28 дней, МСК</small></h2>
    <div class="heat" role="img" aria-label="Сообщения клиентов по дням недели и часам">
      <?php foreach ($insights['heat'] as $d => $hours): ?>
        <span class="heat__day"><?= $days[$d] ?></span>
        <?php foreach ($hours as $hr => $n): ?><i style="--a:<?= round($n / $heatMax, 3) ?>;--k:<?= $d * 24 + $hr ?>" title="<?= $days[$d] ?> <?= sprintf('%02d:00', $hr) ?> — <?= $n ?>"></i><?php endforeach; ?>
      <?php endforeach; ?>
      <span></span><?php for ($hr = 0; $hr < 24; $hr++): ?><span class="heat__hr"><?= $hr % 6 === 0 ? $hr : '' ?></span><?php endfor; ?>
    </div>
  </article>

  <article class="tile tile--side" style="--d:7">
    <h2>Каналы</h2>
    <?php foreach ($channels as $k => $label): $n = (int) ($stats['by_channel'][$k] ?? 0); ?>
      <div class="bar"><span><?= $label ?></span><b><?= $n ?></b><i style="--w:<?= round($n / $total, 3) ?>" class="ch-<?= $k ?>"></i></div>
    <?php endforeach; ?>
    <h2 class="mt">Настроение клиентов</h2>
    <?php if ($moodTotal): ?>
      <div class="mood"><?php foreach ($insights['mood'] as $m => $n): if (!$n) continue; ?><i class="mood--<?= $m + 2 ?>" style="--w:<?= round($n / $moodTotal, 3) ?>" title="<?= Triage::MOODS[$m] ?> <?= $n ?>"><?= Triage::MOODS[$m] ?></i><?php endforeach; ?></div>
      <p class="muted small">По ИИ-разбору новых тикетов</p>
    <?php else: ?><p class="muted small">Появится после первых тикетов с ИИ-разбором.</p><?php endif; ?>
  </article>

  <article class="tile tile--team" style="--d:8">
    <h2>Команда <small class="muted">28 дней</small></h2>
    <div class="team-rows">
      <?php foreach ($insights['agents'] as $a): $on = $a['last_seen_at'] && strtotime($a['last_seen_at']) > time() - 300; ?>
        <div class="team-row">
          <span class="team-row__ava<?= $on ? ' is-on' : '' ?>"><img src="<?= e(Agents::avatarUrl(['avatar_seed' => $a['seed'], 'id' => $a['id']])) ?>" width="32" height="32" alt=""></span>
          <span class="team-row__name"><b><?= e($a['name']) ?></b><small><?= e(Agents::tag($a)) ?></small></span>
          <span title="Ответов"><b><?= (int) $a['replies'] ?></b><small>ответов</small></span>
          <span title="Закрыто"><b><?= (int) $a['closed'] ?></b><small>закрыто</small></span>
          <span title="Оценка"><b><?= $a['rating'] !== null ? e(number_format((float) $a['rating'], 1, ',', '')) : '—' ?></b><small>оценка</small></span>
        </div>
      <?php endforeach; ?>
    </div>
  </article>

  <article class="tile tile--queue" style="--d:9">
    <h2>Ждут ответа дольше всех</h2>
    <?php if (!$queue): ?><p class="empty">Очередь пуста. Отличная работа ✦</p><?php endif; ?>
    <div class="rows"><?php foreach ($queue as $t): ?>
      <a class="row" href="<?= e(url('panel/tickets/' . $t['id'])) ?>">
        <span class="ch ch--<?= e($t['channel']) ?>"></span><b>#<?= e($t['public_id']) ?></b>
        <span class="row__sub"><?php if ($t['sentiment'] !== null): ?><?= Triage::MOODS[(int) $t['sentiment']] ?> <?php endif; ?><?= e($t['ai_summary'] ?: $t['subject']) ?></span>
        <span class="muted"><?= e($t['contact_name']) ?></span><time><?= e(ago($t['last_message_at'])) ?></time>
      </a>
    <?php endforeach; ?></div>
  </article>
</section>
<script type="application/json" data-pulse-url><?= json_encode(url('panel/pulse')) ?></script>
