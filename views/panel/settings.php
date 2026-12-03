<?php /** @var array $values @var array $macros @var ?array $webhook @var string $vkUrl @var string $csrf */
$secret = static fn(string $k) => $values[$k] ? 'задан — оставьте пустым, чтобы не менять' : 'не задан';
?>
<header class="head"><h1>Настройки</h1></header>
<form method="post" action="<?= e(url('panel/settings')) ?>" class="settings" autocomplete="off">
  <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
  <section class="panel stack">
    <h2>Бренд</h2>
    <div class="cols">
      <label>Название продукта<input name="brand_name" value="<?= e($values['brand.name']) ?>" placeholder="Relay"></label>
      <label>Партнёр в «rxdyon ×»<input name="brand_partner" value="<?= e($values['brand.partner']) ?>" placeholder="Halcyon"></label>
    </div>
    <label>Часы работы поддержки (показываются клиентам)<input name="support_hours" value="<?= e($values['support.hours']) ?>" placeholder="Ежедневно 10:00–22:00 (Владивосток)"></label>
  </section>

  <section class="panel stack">
    <h2>Telegram <span class="dot <?= $webhook && ($webhook['url'] ?? '') ? 'dot--ok' : '' ?>"></span></h2>
    <label>Токен бота от @BotFather<input type="password" name="telegram_token" placeholder="<?= e($secret('telegram.token')) ?>"></label>
    <div class="cols">
      <label>Username бота<input name="telegram_bot_username" value="<?= e($values['telegram.bot_username']) ?>" placeholder="заполнится сам"></label>
      <label>ID группы команды<input name="telegram_staff_chat" value="<?= e($values['telegram.staff_chat']) ?>" placeholder="напишите /bind в группе"></label>
    </div>
    <?php if ($webhook): ?>
      <p class="small muted">Вебхук: <?= $webhook['url'] ? e($webhook['url']) : 'не установлен' ?><?= !empty($webhook['pending_update_count']) ? ' · в очереди ' . (int) $webhook['pending_update_count'] : '' ?><?= !empty($webhook['last_error_message']) ? ' · <span class="warn">' . e($webhook['last_error_message']) . '</span>' : '' ?></p>
    <?php endif; ?>
    <p class="small muted">Добавьте бота в группу с включёнными темами (Topics), сделайте админом и отправьте <code>/bind</code> — каждый тикет станет отдельной темой.</p>
    <?php if ($values['telegram.token']): ?><button class="btn btn--ghost btn--sm" formaction="<?= e(url('panel/settings/telegram')) ?>">Переустановить вебхук</button><?php endif; ?>
  </section>

  <section class="panel stack">
    <h2>ВКонтакте</h2>
    <div class="copy"><input readonly value="<?= e($vkUrl) ?>" aria-label="Адрес для Callback API"><button type="button" class="btn btn--ghost btn--sm" data-copy>Копировать</button></div>
    <p class="small muted">Сообщество → Управление → Работа с API → Callback API: вставьте адрес, версия 5.199, событие «Входящее сообщение». Ключ доступа — с правом «сообщения сообщества».</p>
    <div class="cols">
      <label>ID сообщества<input name="vk_group_id" value="<?= e($values['vk.group_id']) ?>" inputmode="numeric"></label>
      <label>Строка подтверждения<input name="vk_confirmation" value="<?= e($values['vk.confirmation']) ?>"></label>
    </div>
    <div class="cols">
      <label>Ключ доступа сообщества<input type="password" name="vk_token" placeholder="<?= e($secret('vk.token')) ?>"></label>
      <label>Секретный ключ<input type="password" name="vk_secret" placeholder="<?= e($secret('vk.secret')) ?>"></label>
    </div>
  </section>

  <section class="panel stack">
    <h2>ИИ-ассистент</h2>
    <label class="check"><input type="checkbox" name="ai_enabled" <?= $values['ai.enabled'] === '1' ? 'checked' : '' ?>> Отвечать клиентам в режиме ИИ и предлагать черновики</label>
    <div class="cols">
      <label>API (OpenAI-совместимый)<input name="ai_base_url" value="<?= e($values['ai.base_url']) ?>" placeholder="https://api.deepseek.com/v1"></label>
      <label>Модель<input name="ai_model" value="<?= e($values['ai.model']) ?>" placeholder="deepseek-chat"></label>
    </div>
    <label>Ключ API<input type="password" name="ai_key" placeholder="<?= e($secret('ai.key')) ?>"></label>
    <label>База знаний — что ИИ должен знать о продукте<textarea name="ai_knowledge" rows="6"><?= e($values['ai.knowledge']) ?></textarea></label>
  </section>
  <div class="sticky-save"><button class="btn btn--primary">Сохранить</button></div>
</form>

<section class="panel stack" id="macros">
  <h2>Шаблоны ответов</h2>
  <p class="small muted">Подстановки: <code>{name}</code> — имя клиента, <code>{agent}</code> — ваше имя.</p>
  <?php foreach ($macros as $mc): ?>
    <form method="post" action="<?= e(url('panel/macros')) ?>" class="macro">
      <input type="hidden" name="_csrf" value="<?= e($csrf) ?>"><input type="hidden" name="id" value="<?= (int) $mc['id'] ?>">
      <input name="title" value="<?= e($mc['title']) ?>" aria-label="Название">
      <textarea name="body" rows="2" aria-label="Текст"><?= e($mc['body']) ?></textarea>
      <div><button class="btn btn--ghost btn--sm">Сохранить</button><button class="icon-btn" name="delete" value="1" data-confirm="Удалить шаблон?" title="Удалить">✕</button></div>
    </form>
  <?php endforeach; ?>
  <form method="post" action="<?= e(url('panel/macros')) ?>" class="macro macro--new">
    <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
    <input name="title" placeholder="Новый шаблон" required>
    <textarea name="body" rows="2" placeholder="Текст ответа" required></textarea>
    <div><button class="btn btn--primary btn--sm">Добавить</button></div>
  </form>
</section>
