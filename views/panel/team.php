<?php /** @var array $agents @var array $invites @var ?array $newLink @var array $agent @var string $csrf */
use Relay\Core\Auth;
use Relay\Domain\Agents;
?>
<header class="head"><h1>Команда</h1></header>
<?php if ($newLink): ?>
  <div class="panel panel--accent">
    <h2><?= isset($newLink['reset']) ? 'Ссылка для смены пароля: ' . e($newLink['reset']) : (!empty($newLink['vk']) ? 'Привязка VK' : (!empty($newLink['link']) ? 'Привязка Telegram' : 'Ссылка-приглашение')) ?></h2>
    <?php if (!empty($newLink['vk'])): ?>
      <p class="small muted">Откройте ссылку в VK и отправьте сообществу любое сообщение. Если не сработало — отправьте сообществу команду ниже. Ссылка действует час.</p>
      <div class="copy"><input readonly value="<?= e($newLink['telegram']) ?>"><button type="button" class="btn btn--ghost btn--sm" data-copy>Копировать</button><a class="btn btn--primary btn--sm" href="<?= e($newLink['telegram']) ?>" target="_blank" rel="noopener">Открыть VK</a></div>
      <div class="copy"><input readonly value="<?= e($newLink['vk']) ?>"><button type="button" class="btn btn--ghost btn--sm" data-copy>Копировать</button></div>
    <?php elseif (!empty($newLink['link'])): ?>
      <p class="small muted">Откройте ссылку с телефона или компьютера, где установлен ваш Telegram, и нажмите «Запустить». Ссылка одноразовая и действует час.</p>
      <div class="copy"><input readonly value="<?= e($newLink['telegram']) ?>"><button type="button" class="btn btn--ghost btn--sm" data-copy>Копировать</button><a class="btn btn--primary btn--sm" href="<?= e($newLink['telegram']) ?>" target="_blank" rel="noopener">Открыть Telegram</a></div>
    <?php else: ?>
      <?php if (!empty($newLink['telegram'])): ?><p class="small muted">Через Telegram (сразу привяжет аккаунт):</p><div class="copy"><input readonly value="<?= e($newLink['telegram']) ?>"><button type="button" class="btn btn--ghost btn--sm" data-copy>Копировать</button></div><?php endif; ?>
      <?php if (!empty($newLink['web'])): ?><p class="small muted">Через браузер:</p><div class="copy"><input readonly value="<?= e($newLink['web']) ?>"><button type="button" class="btn btn--ghost btn--sm" data-copy>Копировать</button></div><?php endif; ?>
    <?php endif; ?>
  </div>
<?php endif; ?>
<section class="grid2 grid2--wide">
  <div class="panel panel--flush">
    <table class="table">
      <thead><tr><th>Сотрудник</th><th>Роль</th><th>Ответов</th><th>В работе</th><th>Оценка</th><th>Был</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($agents as $a): $manage = Agents::canManage($agent, $a); ?>
        <tr class="<?= $a['is_active'] ? '' : 'is-off' ?>">
          <td><span class="who"><img class="ava-img" src="<?= e(Agents::avatarUrl($a)) ?>" width="34" height="34" alt="" loading="lazy"><span><b><?= e($a['name']) ?></b><small><?= e(Agents::tag($a)) ?><?= $a['telegram_id'] ? ' · <span title="Telegram привязан">✈ TG</span>' : ' · <span class="warn" title="Не сможет отвечать из группы">без TG</span>' ?><?= !empty($a['vk_id']) ? ' · <span title="VK привязан">VK</span>' : '' ?></small></span></span></td>
          <td>
            <?php if ($manage): ?>
              <form method="post" action="<?= e(url('panel/team/' . $a['id'])) ?>" data-autosubmit><input type="hidden" name="_csrf" value="<?= e($csrf) ?>"><input type="hidden" name="op" value="role">
                <select name="role" aria-label="Роль"><?php foreach (['agent', 'manager', 'admin'] as $r): if (!Agents::canGrant($agent, $r)) continue; ?><option value="<?= $r ?>" <?= $a['role'] === $r ? 'selected' : '' ?>><?= Agents::ROLE_LABELS[$r] ?></option><?php endforeach; ?></select>
              </form>
            <?php else: ?><span class="tag"><?= Agents::ROLE_LABELS[$a['role']] ?></span><?php endif; ?>
          </td>
          <td><?= (int) $a['replies'] ?></td><td><?= (int) $a['open_tickets'] ?></td><td><?= $a['rating'] ?? '—' ?></td>
          <td class="muted nowrap"><?= e(ago($a['last_seen_at'])) ?></td>
          <td class="nowrap">
            <?php if ($manage): ?>
              <form method="post" action="<?= e(url('panel/team/' . $a['id'])) ?>" class="inline"><input type="hidden" name="_csrf" value="<?= e($csrf) ?>"><button name="op" value="reset" class="icon-btn" title="Ссылка для смены пароля">⟲</button><button name="op" value="toggle" class="icon-btn" title="<?= $a['is_active'] ? 'Отключить' : 'Включить' ?>"><?= $a['is_active'] ? '⏻' : '↺' ?></button></form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <div>
    <?php if (Auth::can('manager', $agent)): ?>
    <form class="panel stack" method="post" action="<?= e(url('panel/team/invite')) ?>">
      <h2>Пригласить</h2>
      <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
      <label>Роль<select name="role"><?php foreach (['agent', 'manager', 'admin'] as $r): if (!Agents::canGrant($agent, $r)) continue; ?><option value="<?= $r ?>"><?= Agents::ROLE_LABELS[$r] ?></option><?php endforeach; ?></select></label>
      <label>Срок действия<select name="hours"><option value="24">24 часа</option><option value="48" selected>48 часов</option><option value="168">неделя</option></select></label>
      <button class="btn btn--primary">Создать ссылку</button>
      <?php if ($invites): ?><p class="small muted">Активных приглашений: <?= count($invites) ?></p><?php endif; ?>
    </form>
    <?php endif; ?>
    <form class="panel stack" method="post" action="<?= e(url('panel/team/profile')) ?>">
      <h2>Мой профиль</h2>
      <div class="me-card"><img src="<?= e(Agents::avatarUrl($agent)) ?>" width="64" height="64" alt=""><div><b><?= e($agent['name']) ?></b><span><?= e(Agents::tag($agent)) ?> · <?= e(Agents::ROLE_LABELS[$agent['role']]) ?></span></div><button class="icon-btn" name="op" value="avatar" title="Сгенерировать новую аватарку">⟳</button></div>
      <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
      <label>Имя (видят клиенты вместе с номером)<input name="name" value="<?= e($agent['name']) ?>" maxlength="80"></label>
      <label>Подпись в конце ответа (необязательно)<input name="signature" value="<?= e($agent['signature'] ?? '') ?>" maxlength="120" placeholder="Хорошего дня!"></label>
      <?php if ($agent['telegram_id']): ?>
        <p class="small">Telegram привязан ✓ <button class="btn btn--ghost btn--sm" name="op" value="unlink_telegram" data-confirm="Отвязать Telegram?">Отвязать</button></p>
      <?php else: ?>
        <button class="btn btn--primary" name="op" value="link_telegram">Привязать Telegram</button>
        <p class="small muted">Без привязки нельзя отвечать клиентам из рабочей группы.</p>
      <?php endif; ?>
      <?php if (!empty($agent['vk_id'])): ?>
        <p class="small">VK привязан ✓ <button class="btn btn--ghost btn--sm" name="op" value="unlink_vk" data-confirm="Отвязать VK?">Отвязать</button></p>
      <?php else: ?>
        <button class="btn btn--ghost" name="op" value="link_vk">Привязать VK</button>
        <p class="small muted">Нужно, чтобы отвечать клиентам из беседы поддержки ВКонтакте.</p>
      <?php endif; ?>
      <button class="btn btn--ghost">Сохранить</button>
    </form>
  </div>
</section>
