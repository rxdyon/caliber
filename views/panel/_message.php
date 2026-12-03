<?php /** @var array $m */
$cls = $m['is_internal'] ? 'note' : ($m['author'] === 'contact' ? 'in' : ($m['author'] === 'system' ? 'sys' : 'out'));
$via = ['telegram' => 'Telegram', 'vk' => 'VK', 'web' => 'сайт', 'panel' => 'панель', 'staff_chat' => 'группа', 'system' => ''][$m['via']] ?? '';
$files = $m['attachments'] ? json_decode($m['attachments'], true) : [];
?>
<div class="bubble bubble--<?= $cls ?>" data-id="<?= (int) $m['id'] ?>">
  <?php if ($cls === 'sys'): ?>
    <span><?= e($m['body']) ?> · <?= e(date('d.m H:i', strtotime($m['created_at']))) ?></span>
  <?php else: ?>
    <div class="bubble__text"><?= nl2br(e($m['body'])) ?></div>
    <?php foreach ($files as $f): ?><span class="file">📎 <?= e($f['name'] ?? $f['type']) ?></span><?php endforeach; ?>
    <small><?= $m['author'] === 'agent' ? e($m['agent_name'] ?? 'Оператор') . ' · ' : ($m['author'] === 'ai' ? 'ИИ · ' : '') ?><?= $m['is_internal'] ? 'заметка · ' : '' ?><?= e($via) ?> · <?= e(date('d.m H:i', strtotime($m['created_at']))) ?><?= !$m['delivered'] ? ' · <b class="warn">не доставлено, повторим</b>' : '' ?></small>
  <?php endif; ?>
</div>
