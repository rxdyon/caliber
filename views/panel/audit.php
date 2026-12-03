<?php /** @var array $rows @var array $moderation */
$labels = ['login' => 'Вход', 'logout' => 'Выход', 'login_failed' => 'Неудачный вход', 'settings_saved' => 'Настройки', 'broadcast' => 'Рассылка', 'invite_created' => 'Приглашение', 'invite_accepted' => 'Принял приглашение', 'contact_banned' => 'Блокировка', 'contact_unbanned' => 'Разблокировка', 'agent_role' => 'Смена роли', 'agent_toggle' => 'Вкл/выкл сотрудника', 'agent_reset' => 'Сброс пароля', 'password_set' => 'Пароль', 'owner_created' => 'Владелец создан', 'staff_chat_bound' => 'Группа привязана'];
$mod = ['warn' => 'Предупреждение', 'mute' => 'Мут', 'kick' => 'Кик', 'ban' => 'Бан', 'unban' => 'Разбан'];
?>
<header class="head"><h1>Журнал</h1></header>
<section class="grid2 grid2--wide">
  <div class="panel panel--flush">
    <table class="table">
      <thead><tr><th>Когда</th><th>Кто</th><th>Действие</th><th>Детали</th><th>IP</th></tr></thead>
      <tbody><?php foreach ($rows as $r): ?>
        <tr><td class="nowrap muted"><?= e(date('d.m H:i', strtotime($r['created_at']))) ?></td><td><?= e($r['agent_name'] ?? 'система') ?></td><td><?= e($labels[$r['action']] ?? $r['action']) ?></td><td class="muted"><?= e($r['details']) ?></td><td class="muted small"><?= e($r['ip'] ?? '') ?></td></tr>
      <?php endforeach; ?></tbody>
    </table>
    <?php if (!$rows): ?><p class="empty">Пока пусто.</p><?php endif; ?>
  </div>
  <div class="panel">
    <h2>Модерация в группах</h2>
    <?php if (!$moderation): ?><p class="muted">Нарушений не было.</p><?php endif; ?>
    <?php foreach ($moderation as $m): ?>
      <div class="mini"><b><?= e($mod[$m['action']]) ?></b> <?= e($m['user_name'] ?: (string) $m['user_id']) ?><?= $m['minutes'] ? ' · ' . e(human_minutes((float) $m['minutes'])) : '' ?><small><?= e($m['reason']) ?> · <?= e($m['agent_name'] ?? 'бот') ?> · <?= e(date('d.m H:i', strtotime($m['created_at']))) ?></small></div>
    <?php endforeach; ?>
  </div>
</section>
