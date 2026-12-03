<?php /** @var array $rows @var string $status @var string $channel @var bool $mine @var string $q */
$link = static fn(array $over) => url('panel/tickets') . '?' . http_build_query(array_filter(array_merge(['status' => $status, 'channel' => $channel, 'mine' => $mine ? 1 : null, 'q' => $q], $over), static fn($v) => $v !== null && $v !== ''));
$cat = ['question' => 'Вопрос', 'bug' => 'Ошибка', 'complaint' => 'Жалоба', 'ai' => 'После ИИ'];
?>
<header class="head">
  <h1>Тикеты</h1>
  <form class="search" method="get"><input type="hidden" name="status" value="<?= e($status) ?>"><input name="q" value="<?= e($q) ?>" placeholder="Поиск: #ID, тема, имя" aria-label="Поиск"></form>
</header>
<nav class="tabs">
  <?php foreach (['open' => 'Открытые', 'pending' => 'Ждут клиента', 'closed' => 'Закрытые', 'all' => 'Все'] as $k => $label): ?>
    <a class="<?= $status === $k ? 'is-active' : '' ?>" href="<?= e($link(['status' => $k])) ?>"><?= $label ?></a>
  <?php endforeach; ?>
  <span class="tabs__sep"></span>
  <?php foreach (['' => 'Все каналы', 'telegram' => 'Telegram', 'vk' => 'VK', 'web' => 'Сайт'] as $k => $label): ?>
    <a class="<?= $channel === $k ? 'is-active' : '' ?>" href="<?= e($link(['channel' => $k])) ?>"><?= $label ?></a>
  <?php endforeach; ?>
  <a class="<?= $mine ? 'is-active' : '' ?>" href="<?= e($link(['mine' => $mine ? null : 1])) ?>">Мои</a>
</nav>
<div class="panel panel--flush">
  <?php if (!$rows): ?><p class="empty">Здесь пусто.</p><?php endif; ?>
  <div class="rows"><?php foreach ($rows as $t): ?>
    <a class="row row--ticket<?= $t['priority'] ? ' is-hot' : '' ?>" href="<?= e(url('panel/tickets/' . $t['id'])) ?>">
      <span class="ch ch--<?= e($t['channel']) ?>" title="<?= e($t['channel']) ?>"></span>
      <b>#<?= e($t['public_id']) ?></b>
      <span class="row__main"><span class="row__sub"><?= e($t['contact_name']) ?> · <?= e($t['subject']) ?></span><span class="row__last"><?= e(mb_substr((string) $t['last_body'], 0, 110)) ?></span></span>
      <span class="tag tag--<?= e($t['category']) ?>"><?= $cat[$t['category']] ?></span>
      <span class="muted nowrap"><?= e($t['assignee_name'] ?? '—') ?></span>
      <time><?= e(ago($t['last_message_at'])) ?></time>
    </a>
  <?php endforeach; ?></div>
</div>
