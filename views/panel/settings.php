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
  <nav class="tabs-mini"><a href="#health">Диагностика</a><a href="#tg">Telegram</a><a href="#desk">Чаты</a><a href="#vk">VK</a><a href="#ai">ИИ</a><a href="#voice">Голос</a><a href="#legal">Документы</a></nav>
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
    <label>Часы работы поддержки (видят клиенты)<input name="support_hours" value="<?= $v('support.hours') ?>" placeholder="Ежедневно 10:00–22:00 (МСК)"></label>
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

  <section class="panel stack" id="desk">
    <h2>Чаты команды</h2>
    <div class="cols cols--3">
      <label>Служебные ответы бота удалять через, сек<input name="desk_ephemeral" value="<?= $v('desk.ephemeral') ?>" inputmode="numeric" placeholder="90 (0 — не удалять)"></label>
      <label>Убирать закрытые тикеты через, часов<input name="desk_autoclean_hours" value="<?= $v('desk.autoclean_hours') ?>" inputmode="numeric" placeholder="0 — вручную"></label>
      <label>Токен для /metrics (Prometheus)<input type="password" name="metrics_token" placeholder="<?= e($secret('metrics.token')) ?>"></label>
    </div>
    <div class="cols cols--3">
      <label class="check"><input type="checkbox" name="ai_triage" <?= $values['ai.triage'] ? 'checked' : '' ?>> ИИ-разбор новых тикетов: суть, настроение, теги</label>
      <label class="check"><input type="checkbox" name="telegram_effects" <?= $values['telegram.effects'] ? 'checked' : '' ?>> Анимированные эффекты сообщений в Telegram</label>
      <label class="check"><input type="checkbox" name="cards_animated" <?= $values['cards.animated'] ? 'checked' : '' ?>> Живые карточки (анимация вместо картинки)</label>
      <label class="check"><input type="checkbox" name="vk_gif" <?= $values['vk.gif'] ? 'checked' : '' ?>> GIF-карточки в VK (VK показывает их документом с кнопкой ▶)</label>
    </div>
    <p class="small muted">Команды в группе Telegram и беседе ВК: <code>/clean</code> — убрать служебное здесь (в теме закрытого тикета — всю тему), <code>/clean all</code> — всё по тикету, <code>/clean 30</code> — последние 30, <code>/cleanall 3d</code> — закрытые старше 3 дней и весь шум. В ВК: <code>/t ID</code> или кнопка «Вести здесь» — писать в тикет без ответов на карточку, <code>/next</code> — взять следующий.</p>
    <div class="row-gap"><button class="btn btn--ghost btn--sm" formaction="<?= e(url('panel/settings/clean')) ?>" data-confirm="Удалить из чатов команды закрытые тикеты и служебные сообщения? История остаётся в панели.">🧹 Очистить чаты сейчас</button></div>
  </section>

  <section class="panel stack" id="ai">
    <h2>ИИ-ассистент</h2>
    <label class="check"><input type="checkbox" name="ai_enabled" <?= $values['ai.enabled'] ? 'checked' : '' ?>> Отвечать клиентам в режиме ИИ, предлагать черновики и помогать в группе</label>
    <p class="small muted">Цепочка как в Полине: если первая нейросеть не ответила, сразу пробуем следующую. Упавший по сети провайдер пропускается 3 минуты, с неверным ключом — час.</p>
    <div class="cols cols--3">
      <label>Порядок<input name="ai_order" value="<?= $v('ai.order') ?>" placeholder="giga,cf,gemini,openai,or"></label>
      <label class="check"><input type="checkbox" name="ai_stream" <?= $values['ai.stream'] ? 'checked' : '' ?>> Печатать ответ вживую в Telegram</label>
      <label class="check"><input type="checkbox" name="ai_proxy_all" <?= $values['ai.proxy_all'] ? 'checked' : '' ?>> Cloudflare и OpenRouter через прокси</label>
    </div>
    <div class="providers">
      <article class="prov"><header><b>GigaChat</b><span class="tag">Сбер · бесплатно · из РФ</span></header>
        <label>Ключ авторизации (Basic)<input type="password" name="ai_giga_key" placeholder="<?= e($secret('ai.giga_key')) ?>"></label>
        <div class="cols"><label>Модель<select name="ai_giga_model"><?php foreach (\Relay\AI\Providers::MODELS['giga'] as $k => $l): ?><option value="<?= e($k) ?>" <?= $v('ai.giga_model') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
        <label>Scope<input name="ai_giga_scope" value="<?= $v('ai.giga_scope') ?>" placeholder="GIGACHAT_API_PERS"></label></div>
        <button type="button" class="btn btn--ghost btn--sm" data-ai-test="<?= e(url('panel/settings/ai-test?p=giga')) ?>">Проверить</button>
      </article>
      <article class="prov"><header><b>Cloudflare AI</b><span class="tag">бесплатный лимит</span></header>
        <div class="cols"><label>Account ID<input type="password" name="ai_cf_account" placeholder="<?= e($secret('ai.cf_account')) ?>"></label>
        <label>Токен<input type="password" name="ai_cf_token" placeholder="<?= e($secret('ai.cf_token')) ?>"></label></div>
        <label>Модель<select name="ai_cf_model"><?php foreach (\Relay\AI\Providers::MODELS['cf'] as $k => $l): ?><option value="<?= e($k) ?>" <?= $v('ai.cf_model') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
        <button type="button" class="btn btn--ghost btn--sm" data-ai-test="<?= e(url('panel/settings/ai-test?p=cf')) ?>">Проверить</button>
      </article>
      <article class="prov"><header><b>Gemini</b><span class="tag">Google · голос Kore</span></header>
        <div class="cols"><label>Ключ<input type="password" name="ai_gemini_key" placeholder="<?= e($secret('ai.gemini_key')) ?>"></label>
        <label>Модель<input name="ai_gemini_model" value="<?= $v('ai.gemini_model') ?>" placeholder="gemini-3.5-flash-lite"></label></div>
        <div class="cols cols--3"><label>Relay<input name="ai_gemini_base" value="<?= $v('ai.gemini_base') ?>" placeholder="https://my-relay.vercel.app"></label>
        <label>Секрет relay<input type="password" name="ai_gemini_relay_secret" placeholder="<?= e($secret('ai.gemini_relay_secret')) ?>"></label>
        <label>Прокси<input type="password" name="ai_proxy" placeholder="<?= e($secret('ai.proxy')) ?>"></label></div>
        <button type="button" class="btn btn--ghost btn--sm" data-ai-test="<?= e(url('panel/settings/ai-test?p=gemini')) ?>">Проверить</button>
      </article>
      <article class="prov"><header><b>DeepSeek / OpenAI</b><span class="tag">OpenAI-совместимый</span></header>
        <div class="cols cols--3"><label>Адрес API<input name="ai_base_url" value="<?= $v('ai.base_url') ?>" placeholder="https://api.deepseek.com/v1"></label>
        <label>Модель<input name="ai_model" value="<?= $v('ai.model') ?>" placeholder="deepseek-chat"></label>
        <label>Ключ<input type="password" name="ai_key" placeholder="<?= e($secret('ai.key')) ?>"></label></div>
        <button type="button" class="btn btn--ghost btn--sm" data-ai-test="<?= e(url('panel/settings/ai-test?p=openai')) ?>">Проверить</button>
      </article>
      <article class="prov"><header><b>OpenRouter</b><span class="tag">бесплатные модели</span></header>
        <div class="cols"><label>Ключ<input type="password" name="ai_or_key" placeholder="<?= e($secret('ai.or_key')) ?>"></label>
        <label>Модель<input name="ai_or_model" value="<?= $v('ai.or_model') ?>" placeholder="openrouter/free"></label></div>
        <button type="button" class="btn btn--ghost btn--sm" data-ai-test="<?= e(url('panel/settings/ai-test?p=or')) ?>">Проверить</button>
      </article>
    </div>
    <label>База знаний — что ИИ должен знать о продукте<textarea name="ai_knowledge" rows="6" placeholder="Тарифы, сроки, частые вопросы, куда эскалировать…"><?= $v('ai.knowledge') ?></textarea></label>
    <div class="row-gap"><button type="button" class="btn btn--ghost btn--sm" data-ai-test="<?= e(url('panel/settings/ai-test')) ?>">Проверить ИИ</button><output class="small muted" data-ai-out></output></div>
  </section>

  <section class="panel stack" id="voice">
    <h2>Голос</h2>
    <label class="check"><input type="checkbox" name="voice_enabled" <?= $values['voice.enabled'] ? 'checked' : '' ?>> Озвучивать ответы ИИ и готовые ответы сценария</label>
    <label class="check"><input type="checkbox" name="voice_auto" <?= $values['voice.auto'] ? 'checked' : '' ?>> Присылать голосовое автоматически, если клиент сам пишет голосовыми</label>
    <div class="cols">
      <label>Голос<select name="voice_name"><?php foreach (['Kore' => 'Kore — спокойный, уверенный', 'Aoede' => 'Aoede — лёгкий', 'Leda' => 'Leda — молодой', 'Charon' => 'Charon — низкий', 'Puck' => 'Puck — бодрый'] as $k => $l): ?><option value="<?= $k ?>" <?= ($values['voice.name'] ?: 'Kore') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
      <label>Манера речи<input name="voice_style" value="<?= $v('voice.style') ?>" placeholder="Говори тепло, спокойно и чуть быстрее обычного"></label>
    </div>
    <div class="cols">
      <label>Движок<select name="voice_engine"><option value="">Авто: Kore-клон → SpeechKit → Gemini</option><?php foreach (\Relay\AI\Voice::ENGINES as $k => $l): ?><option value="<?= $k ?>" <?= $values['voice.engine'] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
      <label>Ключ Яндекс SpeechKit <?= $values['voice.yandex_key'] ? '<span class="ok">✓ задан</span>' : '' ?><input name="voice_yandex_key" type="password" autocomplete="off" placeholder="<?= $values['voice.yandex_key'] ? 'оставьте пустым, чтобы не менять' : 'AQVN…' ?>"></label>
    </div>
    <div class="cols">
      <label>Голос SpeechKit<select name="voice_yandex_voice"><?php foreach (['masha' => 'Маша', 'alena' => 'Алёна', 'jane' => 'Джейн', 'marina' => 'Марина', 'dasha' => 'Даша', 'filipp' => 'Филипп'] as $k => $l): ?><option value="<?= $k ?>" <?= ($values['voice.yandex_voice'] ?: 'masha') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
      <label>Сервис клона тембра<input name="voice_clone_url" value="<?= $v('voice.clone_url') ?>" placeholder="http://127.0.0.1:8790"></label>
    </div>
    <div class="row-gap"><button type="button" class="btn btn--ghost btn--sm" data-voice-test="<?= e(url('panel/settings/voice-test')) ?>">▶ Прослушать</button><audio data-voice-out controls hidden></audio><output class="small muted" data-voice-msg></output></div>
    <p class="small muted">Синтез идёт в фоне и не задерживает текстовый ответ: сначала приходит текст, потом голосовое. Готовые ответы сценария озвучиваются заранее и уходят мгновенно; упавший движок пропускается на 15 минут.</p>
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
