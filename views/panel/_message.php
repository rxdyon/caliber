<?php /** @var array $m */
$cls = $m['is_internal'] ? 'note' : ($m['author'] === 'contact' ? 'in' : ($m['author'] === 'system' ? 'sys' : 'out'));
$via = ['telegram' => 'Telegram', 'vk' => 'VK', 'web' => 'сайт', 'panel' => 'панель', 'staff_chat' => 'группа TG', 'staff_vk' => 'беседа VK', 'system' => ''][$m['via']] ?? '';
$files = $m['attachments'] ? (json_decode($m['attachments'], true) ?: []) : [];
$icons = ['photo' => '🖼', 'document' => '📄', 'video' => '🎬', 'voice' => '🎙', 'audio' => '🎵', 'video_note' => '⏺', 'sticker' => '✦', 'animation' => '🎞', 'doc' => '📄', 'audio_message' => '🎙'];
?>
<div class="bubble bubble--<?= $cls ?>" data-id="<?= (int) $m['id'] ?>">
  <?php if ($cls === 'sys'): ?>
    <span><?= e($m['body']) ?> · <?= e(date('d.m H:i', strtotime($m['created_at']))) ?></span>
  <?php else: ?>
    <?php if ($m['author'] === 'agent' && !empty($m['agent_seed'])): ?><img class="bubble__ava" src="<?= e(url('a/' . $m['agent_seed'] . '.svg')) ?>" width="28" height="28" alt="" loading="lazy"><?php endif; ?>
    <?php if ($m['body'] !== ''): ?><div class="bubble__text"><?= nl2br(e($m['body'])) ?></div><?php endif; ?>
    <?php foreach ($files as $i => $f): $href = url('panel/file/' . $m['id'] . '/' . $i); ?>
      <?php if (($f['type'] ?? '') === 'photo'): ?>
        <a class="media" href="<?= e($href) ?>" target="_blank" rel="noopener"><img src="<?= e($href) ?>" alt="Фото от клиента" loading="lazy"></a>
      <?php elseif (in_array($f['type'] ?? '', ['voice', 'audio', 'audio_message'], true)): ?>
        <audio class="media media--audio" controls preload="none" src="<?= e($href) ?>"></audio>
      <?php else: ?>
        <a class="file" href="<?= e($href) ?>" target="_blank" rel="noopener"><?= $icons[$f['type'] ?? ''] ?? '📎' ?> <?= e($f['name'] ?? $f['title'] ?? $f['type'] ?? 'файл') ?></a>
      <?php endif; ?>
    <?php endforeach; ?>
    <small><?= $m['author'] === 'agent' ? e($m['agent_name'] ?? 'Оператор') . (!empty($m['agent_number']) ? ' · #' . str_pad((string) $m['agent_number'], 3, '0', STR_PAD_LEFT) : '') . ' · ' : ($m['author'] === 'ai' ? 'ИИ · ' : '') ?><?= $m['is_internal'] ? 'заметка · ' : '' ?><?= e($via) ?> · <?= e(date('d.m H:i', strtotime($m['created_at']))) ?><?= !$m['delivered'] ? ' · <b class="warn">не доставлено, повторим</b>' : '' ?></small>
  <?php endif; ?>
</div>
