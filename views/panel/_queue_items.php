<?php /** @var array $rows @var int $activeId */
$cat = ['question' => 'Вопрос', 'bug' => 'Ошибка', 'complaint' => 'Жалоба', 'ai' => 'После ИИ'];
$chLabel = ['telegram' => 'Telegram', 'vk' => 'ВКонтакте', 'web' => 'Сайт'];
if (!$rows): ?>
  <div class="q-empty"><?= icon('inbox', 34) ?><b>Здесь пусто</b><span>Новые обращения появятся сами — список обновляется в реальном времени.</span></div>
<?php endif;
foreach ($rows as $i => $t):
    $waiting = $t['status'] !== 'closed' && ($t['last_author'] ?? '') === 'contact';
?>
  <a class="q-item<?= (int) $t['id'] === $activeId ? ' is-active' : '' ?><?= $t['priority'] ? ' is-hot' : '' ?><?= $waiting ? ' is-waiting' : '' ?>" href="<?= e(url('panel/tickets/' . $t['id'])) ?>" data-id="<?= (int) $t['id'] ?>" style="--i:<?= min($i, 12) ?>">
    <span class="q-item__ava ch-bg--<?= e($t['channel']) ?>" title="<?= e($chLabel[$t['channel']] ?? '') ?>"><?= e(mb_strtoupper(mb_substr((string) $t['contact_name'], 0, 1))) ?><i class="q-item__ch ch--<?= e($t['channel']) ?>"></i></span>
    <span class="q-item__body">
      <span class="q-item__top"><b><?= e($t['contact_name']) ?></b><time><?= e(ago($t['last_message_at'])) ?></time></span>
      <span class="q-item__subj"><?= e($t['subject'] ?: 'Без темы') ?></span>
      <span class="q-item__last"><?= e(mb_substr((string) $t['last_body'], 0, 120)) ?></span>
      <span class="q-item__meta">
        <span class="q-id">#<?= e($t['public_id']) ?></span>
        <?php if ($t['category'] !== 'question'): ?><span class="tag tag--<?= e($t['category']) ?>"><?= e($cat[$t['category']] ?? \Relay\Bot\Texts::get('category.' . $t['category'])) ?></span><?php endif; ?>
        <?php if ($t['priority']): ?><span class="tag tag--hot">Срочно</span><?php endif; ?>
        <span class="q-who"><?= $t['assignee_name'] ? e($t['assignee_name']) : '<i>свободен</i>' ?></span>
      </span>
    </span>
    <?php if ($waiting): ?><span class="q-item__dot" title="Ждёт ответа"></span><?php endif; ?>
  </a>
<?php endforeach;
