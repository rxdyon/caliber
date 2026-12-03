<?php /** @var array $stats @var array $queue */
$max = max(1, ...array_values(array_map(static fn($d) => max($d['created'], $d['closed']), $stats['series'])));
$channels = ['telegram' => 'Telegram', 'vk' => 'ВКонтакте', 'web' => 'Сайт'];
$total = max(1, array_sum($stats['by_channel']));
?>
<header class="head"><h1>Обзор</h1><a class="btn btn--primary" href="<?= e(url('panel/tickets')) ?>">Открыть очередь</a></header>
<section class="kpis">
  <div class="kpi"><small>Открыто</small><b><?= $stats['open'] ?></b><span><?= $stats['unassigned'] ?> без исполнителя</span></div>
  <div class="kpi"><small>Ждут клиента</small><b><?= $stats['pending'] ?></b><span>после ответа команды</span></div>
  <div class="kpi"><small>Первый ответ</small><b><?= e(human_minutes($stats['median_first_reply_min'])) ?></b><span>медиана за 14 дней</span></div>
  <div class="kpi"><small>Оценка</small><b><?= $stats['rating'] ?? '—' ?></b><span>закрыто за 14 дней: <?= $stats['closed_period'] ?></span></div>
</section>
<section class="grid2">
  <div class="panel">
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
  </div>
  <div class="panel">
    <h2>Каналы</h2>
    <?php foreach ($channels as $k => $label): $n = (int) ($stats['by_channel'][$k] ?? 0); ?>
      <div class="bar"><span><?= $label ?></span><b><?= $n ?></b><i style="--w:<?= round($n / $total, 3) ?>" class="ch-<?= $k ?>"></i></div>
    <?php endforeach; ?>
    <h2 class="mt">Лидеры недели</h2>
    <?php if (!$stats['leaders']): ?><p class="muted">Пока никто не отвечал.</p><?php endif; ?>
    <ol class="leaders"><?php foreach ($stats['leaders'] as $l): ?><li><?= e($l['name']) ?><b><?= (int) $l['replies'] ?></b></li><?php endforeach; ?></ol>
  </div>
</section>
<section class="panel">
  <h2>Ждут ответа дольше всех</h2>
  <?php if (!$queue): ?><p class="empty">Очередь пуста. Отличная работа ✦</p><?php endif; ?>
  <div class="rows"><?php foreach ($queue as $t): ?>
    <a class="row" href="<?= e(url('panel/tickets/' . $t['id'])) ?>">
      <span class="ch ch--<?= e($t['channel']) ?>"></span><b>#<?= e($t['public_id']) ?></b><span class="row__sub"><?= e($t['subject']) ?></span><span class="muted"><?= e($t['contact_name']) ?></span><time><?= e(ago($t['last_message_at'])) ?></time>
    </a>
  <?php endforeach; ?></div>
</section>
