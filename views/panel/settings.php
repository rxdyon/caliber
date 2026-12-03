<?php /** @var array $values @var array $health @var string $vkUrl @var array $legal @var string $csrf */
$secret = static fn(string $k) => !empty($values[$k]) ? '•••••• задан — пусто = не менять, «-» = удалить' : 'не задан';
$v = static fn(string $k) => e((string) ($values[$k] ?? ''));
$fails = count(array_filter($health, static fn($h) => $h['state'] === 'fail'));
$warns = count(array_filter($health, static fn($h) => $h['state'] === 'warn'));
$areas = ['telegram' => 'Telegram', 'vk' => 'ВКонтакте', 'core' => 'Сервер', 'ai' => 'ИИ', 'voice' => 'Голос', 'legal' => '152-ФЗ', 'web' => 'Сайт'];
$op = \Relay\Domain\Consent::operator();
$stateLabel = ['ok' => 'работает', 'warn' => 'внимание', 'fail' => 'ошибка', 'off' => 'выключено'];
?>
<header class="head">
  <h1>Настройки</h1>
  <nav class="tabs-mini"><a href="#health">Диагностика</a><a href="#tg">Telegram</a><a href="#vk">VK</a><a href="#ai">ИИ</a><a href="#voice">Голос</a><a href="#legal">Документы</a></nav>
</header>

<section class="panel health" id="health">
  <div class="health__head">
    <h2>Диагностика</h2>
    <span class="pill pill--<?= $fails ? 'fail' : ($warns ? 'warn' : 'ok') ?>"><?= $fails ? "ошибок: $fails" : ($warns ? "замечаний: $warns" : 'всё работает') ?></span>
  </div>
  <ul class="health__list">
    <?php foreach ($health as $h): ?>
      <li class="hl hl--<?= e($h['state']) ?>">
        <i aria-hidden="true"></i>
        <div><b><?= e($areas[$h['area']] ?? $h['area']) ?> · <?= e($h['label']) ?></b><?php if ($h['detail'] !== ''): ?><span><?= e($h['detail']) ?></span><?php endif; ?><?php if ($h['fix'] !== '' && $h['state'] !== 'ok'): ?><em>Что сделать: <?= e($h['fix']) ?></em><?php endif; ?></div>
        <small><?= $stateLabel[$h['state']] ?? e($h['state']) ?></small>
      </li>
    <?php endforeach; ?>
  </ul>
</section>

<form method="post" action="<?= e(url('panel/settings')) ?>" class="settings" autocomplete="off">
  <input type="hidden" name="_csrf" value="<?= e($csrf) ?>"><input type="hidden" name="_flags" value="1">

  <section class="panel stack">
    <h2>Бренд и часы</h2>
    <div class="cols">
      <label>Название продукта<input name="brand_name" value="<?= $v('brand.name') ?>" placeholder="Relay"></label>
      <label>Партнёр в «rxdyon ×»<input name="brand_partner" value="<?= $v('brand.partner') ?>" placeholder="Halcyon"></label>
    </div>
    <label>Часы работы поддержки (видят клиенты)<input name="support_hours" value="<?= $v('support.hours') ?>" placeholder="Ежедневно 10:00–22:00 (Владивосток)"></label>
    <div class="cols">
      <label>Напомнить в группе, если нет ответа, минут<input name="sla_minutes" value="<?= $v('sla.minutes') ?>" inputmode="numeric" placeholder="15"></label>
      <label>Автозакрытие без ответа клиента, часов<input name="sla_autoclose_hours" value="<?= $v('sla.autoclose_hours') ?>" inputmode="numeric" placeholder="72"></label>
    </div>
  </section>

  <section class="panel stack" id="tg">
    <h2>Telegram</h2>
    <label>Токен бота от @BotFather<input type="password" name="telegram_token" placeholder="<?= e($secret('telegram.token')) ?>"></label>
    <div class="cols cols--3">
      <label>Username бота<input name="telegram_bot_username" value="<?= $v('telegram.bot_username') ?>" placeholder="заполнится сам"></label>
      <label>ID рабочей группы<input name="telegram_staff_chat" value="<?= $v('telegram.staff_chat') ?>" placeholder="-100… или /bind в группе"></label>
      <label>Режим получения<select name="telegram_mode"><option value="polling" <?= ($values['telegram.mode'] ?: 'polling') === 'polling' ? 'selected' : '' ?>>Polling — надёжно, без входящих</option><option value="webhook" <?= $values['telegram.mode'] === 'webhook' ? 'selected' : '' ?>>Webhook</option></select></label>
    </div>
    <details class="adv"><summary>Сеть и прокси</summary>
      <div class="cols">
        <label>Bot API адрес<input name="telegram_api_base" value="<?= $v('telegram.api_base') ?>" placeholder="https://api.telegram.org"></label>
        <label>Прокси (socks5h://… или http://…)<input type="password" name="telegram_proxy" placeholder="<?= e($secret('telegram.proxy')) ?>"></label>
      </div>
    </details>
    <p class="small muted">Группа должна быть с темами (Topics), бот — администратор с правом «Управление темами». Каждый тикет станет отдельной темой; там же работает системный менеджер: <code>@бот сводка</code>, <code>/ask очередь</code>, <code>!</code> — шаблоны.</p>
    <?php if (!empty($values['telegram.token'])): ?><button class="btn btn--ghost btn--sm" formaction="<?= e(url('panel/settings/telegram')) ?>">Проверить и переподключить</button><?php endif; ?>
  </section>

  <section class="panel stack" id="ai">
    <h2>ИИ-ассистент</h2>
    <label class="check"><input type="checkbox" name="ai_enabled" <?= $values['ai.enabled'] ? 'checked' : '' ?>> Отвечать клиентам в режиме ИИ, предлагать черновики и помогать в группе</label>
    <div class="cols cols--3">
      <label>Основной провайдер<select name="ai_provider"><option value="gemini" <?= ($values['ai.provider'] ?: 'gemini') === 'gemini' ? 'selected' : '' ?>>Google Gemini</option><option value="openai" <?= $values['ai.provider'] === 'openai' ? 'selected' : '' ?>>OpenAI-совместимый</option></select></label>
      <label>Модель Gemini<input name="ai_gemini_model" value="<?= $v('ai.gemini_model') ?>" placeholder="gemini-3.5-flash-lite"></label>
      <label>Ключ Gemini<input type="password" name="ai_gemini_key" placeholder="<?= e($secret('ai.gemini_key')) ?>"></label>
    </div>
    <details class="adv" <?= empty($values['ai.gemini_base']) ? '' : 'open' ?>><summary>Доступ к Google из РФ — relay или прокси</summary>
      <p class="small muted">Google не принимает запросы с российских IP. Разверните мини-relay из <code>deploy/gemini-relay</code> на Vercel (бесплатно, регион Франкфурт) или укажите прокси.</p>
      <div class="cols cols--3">
        <label>Адрес relay<input name="ai_gemini_base" value="<?= $v('ai.gemini_base') ?>" placeholder="https://my-relay.vercel.app"></label>
        <label>Секрет relay<input type="password" name="ai_gemini_relay_secret" placeholder="<?= e($secret('ai.gemini_relay_secret')) ?>"></label>
        <label>Прокси<input type="password" name="ai_proxy" placeholder="<?= e($secret('ai.proxy')) ?>"></label>
      </div>
    </details>
    <details class="adv"><summary>Запасной провайдер (OpenAI-совместимый)</summary>
      <div class="cols cols--3">
        <label>Адрес API<input name="ai_base_url" value="<?= $v('ai.base_url') ?>" placeholder="https://api.deepseek.com/v1"></label>
        <label>Модель<input name="ai_model" value="<?= $v('ai.model') ?>" placeholder="deepseek-chat"></label>
        <label>Ключ<input type="password" name="ai_key" placeholder="<?= e($secret('ai.key')) ?>"></label>
      </div>
    </details>
    <label>База знаний — что ИИ должен знать о продукте<textarea name="ai_knowledge" rows="6" placeholder="Тарифы, сроки, частые вопросы, куда эскалировать…"><?= $v('ai.knowledge') ?></textarea></label>
    <div class="row-gap"><button type="button" class="btn btn--ghost btn--sm" data-ai-test="<?= e(url('panel/settings/ai-test')) ?>">Проверить ИИ</button><output class="small muted" data-ai-out></output></div>
  </section>

  <section class="panel stack" id="voice">
    <h2>Голос</h2>
    <label class="check"><input type="checkbox" name="voice_enabled" <?= $values['voice.enabled'] ? 'checked' : '' ?>> Озвучивать ответы ИИ (Gemini TTS)</label>
    <label class="check"><input type="checkbox" name="voice_auto" <?= $values['voice.auto'] ? 'checked' : '' ?>> Присылать голосовое автоматически, если клиент сам пишет голосовыми</label>
    <div class="cols">
      <label>Голос<select name="voice_name"><?php foreach (['Kore' => 'Kore — спокойный, уверенный', 'Aoede' => 'Aoede — лёгкий', 'Leda' => 'Leda — молодой', 'Charon' => 'Charon — низкий', 'Puck' => 'Puck — бодрый'] as $k => $l): ?><option value="<?= $k ?>" <?= ($values['voice.name'] ?: 'Kore') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
      <label>Манера речи<input name="voice_style" value="<?= $v('voice.style') ?>" placeholder="Говори тепло, спокойно и чуть быстрее обычного"></label>
    </div>
    <div class="row-gap"><button type="button" class="btn btn--ghost btn--sm" data-voice-test="<?= e(url('panel/settings/voice-test')) ?>">▶ Прослушать</button><audio data-voice-out controls hidden></audio><output class="small muted" data-voice-msg></output></div>
    <p class="small muted">Синтез идёт в фоне и не задерживает текстовый ответ — клиент сначала получает текст, затем голосовое.</p>
  </section>

  <section class="panel stack" id="legal">
    <h2>Документы и 152-ФЗ</h2>
    <label class="check"><input type="checkbox" name="legal_consent_required" <?= $values['legal.consent_required'] ? 'checked' : '' ?>> Запрашивать отдельное согласие на обработку данных перед первым обращением</label>
    <div class="cols cols--3">
      <label>Оператор (полностью)<input name="legal_operator" value="<?= $v('legal.operator') ?>" placeholder="<?= e((string) ($op['name'] ?? '')) ?>"></label>
      <label>Кратко<input name="legal_operator_short" value="<?= $v('legal.operator_short') ?>" placeholder="<?= e((string) ($op['short'] ?? '')) ?>"></label>
      <label>Статус<input name="legal_status" value="<?= $v('legal.status') ?>" placeholder="<?= e((string) ($op['status'] ?? '')) ?>"></label>
      <label>ИНН<input name="legal_inn" value="<?= $v('legal.inn') ?>" placeholder="<?= e((string) ($op['inn'] ?? '')) ?>" inputmode="numeric"></label>
      <label>E-mail для запросов<input name="legal_email" value="<?= $v('legal.email') ?>" placeholder="<?= e((string) ($op['email'] ?? '')) ?>" type="email"></label>
      <label>Telegram<input name="legal_telegram" value="<?= $v('legal.telegram') ?>" placeholder="<?= e((string) ($op['telegram'] ?? '')) ?>"></label>
      <label>Сайт<input name="legal_site" value="<?= $v('legal.site') ?>" placeholder="<?= e((string) ($op['site'] ?? '')) ?>"></label>
      <label>Город<input name="legal_city" value="<?= $v('legal.city') ?>" placeholder="<?= e((string) ($op['city'] ?? '')) ?>"></label>
    </div>
    <p class="small">Документы: <a href="<?= e($legal['offer']) ?>" target="_blank">Оферта</a> · <a href="<?= e($legal['privacy']) ?>" target="_blank">Политика</a> · <a href="<?= e($legal['consent']) ?>" target="_blank">Согласие</a></p>
  </section>
  <div class="sticky-save"><button class="btn btn--primary">Сохранить</button></div>
</form>

<form class="panel stack" id="vk" method="post" action="<?= e(url('panel/settings/vk')) ?>" autocomplete="off">
  <h2>ВКонтакте — подключение в один клик</h2>
  <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
  <p class="small muted">Сообщество → Управление → Работа с API → Создать ключ: права «сообщения», «управление». Бот сам включит сообщения, Long Poll и подпишется на события — вебхук не нужен.</p>
  <div class="copy"><input type="password" name="vk_token" placeholder="<?= e(!empty($values['vk.token']) ? 'подключено к сообществу ' . ($values['vk.group_id'] ?? '') . ' — вставьте новый ключ, чтобы сменить' : 'vk1.a.…') ?>" required><button class="btn btn--primary btn--sm">Подключить</button></div>
  <details class="adv"><summary>Callback API вместо Long Poll</summary><div class="copy"><input readonly value="<?= e($vkUrl) ?>"><button type="button" class="btn btn--ghost btn--sm" data-copy>Копировать</button></div></details>
</form>
