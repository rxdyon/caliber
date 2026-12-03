<?php /** @var array $ticket @var array $contact @var array $messages @var array $history @var array $agents @var array $macros @var bool $aiReady @var ?array $consent @var string $csrf @var array $agent @var array $rows @var array $f @var int $activeId */
use Relay\Core\Auth;
use Relay\Domain\Contacts;
use Relay\Domain\Macros;
$statusLabel = ['open' => 'Открыт', 'pending' => 'Ждёт клиента', 'closed' => 'Закрыт'];
$channelLabel = ['telegram' => 'Telegram', 'vk' => 'ВКонтакте', 'web' => 'Сайт'];
$action = static fn(string $a) => url('panel/tickets/' . $ticket['id'] . '/' . $a);
$lastId = $messages ? (int) end($messages)['id'] : 0;
$owner = \Relay\Domain\Tickets::lockedBy($ticket, $agent);
$lead = $ticket['assignee_id'] ? \Relay\Domain\Agents::find((int) $ticket['assignee_id']) : null;
$senior = \Relay\Domain\Agents::isSenior($agent);
$desks = \Relay\Domain\Desk::targets($ticket, $contact);
?>
<div class="inbox inbox--open">
<?= \Relay\Core\View::render('panel/_queue', compact('rows', 'f', 'activeId')) ?>
<section class="inbox__pane">
<header class="head tk-head">
  <a class="back" href="<?= e(url('panel/tickets')) ?>" aria-label="К списку"><?= icon('back', 20) ?></a>
  <span class="ava ava--md ch-bg--<?= e($contact['channel']) ?>"><?= e(mb_strtoupper(mb_substr($contact['name'], 0, 1))) ?></span>
  <div class="tk-head__t">
    <h1><?= e($contact['name']) ?> <span class="status status--<?= e($ticket['status']) ?>" data-status><?= $statusLabel[$ticket['status']] ?></span></h1>
    <p class="muted small">#<?= e($ticket['public_id']) ?> · <?= e($channelLabel[$contact['channel']]) ?> · <?= e($ticket['ai_summary'] ?: $ticket['subject']) ?></p>
  </div>
  <button class="icon-btn tk-info-btn" type="button" data-info-toggle aria-label="Карточка клиента" title="Карточка клиента (I)"><?= icon('panel', 20) ?></button>
  <div class="head__actions">
    <?php if ($ticket['status'] === 'closed'): ?>
      <form method="post" action="<?= e($action('reopen')) ?>"><input type="hidden" name="_csrf" value="<?= e($csrf) ?>"><button class="btn btn--ghost">Открыть снова</button></form>
    <?php else: ?>
      <?php if (!$lead || ($senior && (int) $lead['id'] !== (int) $agent['id'])): ?>
        <form method="post" action="<?= e($action('take')) ?>"><input type="hidden" name="_csrf" value="<?= e($csrf) ?>"><button class="btn btn--primary"><?= $lead ? '🛡 Перехватить' : '🙋 Взять' ?></button></form>
      <?php endif; ?>
      <?php if (!$owner && $aiReady): ?><form method="post" action="<?= e($action('ai')) ?>"><input type="hidden" name="_csrf" value="<?= e($csrf) ?>"><button class="btn btn--ghost" title="Закрыть тикет и дальше отвечать ИИ-помощником. Клиент может позвать человека." data-confirm="Передать диалог ИИ-помощнику? Тикет закроется без оценки." aria-label="Передать ИИ">🤖<span class="hide-sm"> Передать ИИ</span></button></form><?php endif; ?>
      <?php if (!$owner): ?><form method="post" action="<?= e($action('close')) ?>"><input type="hidden" name="_csrf" value="<?= e($csrf) ?>"><button class="btn btn--ghost">✓ Закрыть</button></form><?php endif; ?>
    <?php endif; ?>
  </div>
</header>
<div class="ticket">
  <section class="convo">
    <div class="thread" data-thread data-poll="<?= e(url('panel/tickets/' . $ticket['id'] . '/poll')) ?>" data-last="<?= $lastId ?>">
      <?php foreach ($messages as $m) { echo \Relay\Core\View::render('panel/_message', ['m' => $m]); } ?>
    </div>
    <?php if ($lead && $ticket['status'] !== 'closed'): ?>
      <div class="lockbar<?= $owner ? ' lockbar--locked' : '' ?>">
        <img src="<?= e(\Relay\Domain\Agents::avatarUrl($lead)) ?>" alt="" width="28" height="28">
        <span><?= $owner ? '🔒 Ведёт <b>' . e(\Relay\Domain\Agents::publicName($lead)) . '</b> — отвечать может только он(а) или старший. Заметки доступны.' : ((int) $lead['id'] === (int) $agent['id'] ? 'Тикет ведёте <b>вы</b> — коллеги не смогут ответить клиенту.' : 'Ведёт <b>' . e(\Relay\Domain\Agents::publicName($lead)) . '</b> · вы старший и можете вмешаться.') ?></span>
      </div>
    <?php endif; ?>
    <form class="composer<?= $owner ? ' composer--note' : '' ?>" method="post" action="<?= e($action('reply')) ?>" data-composer<?= $owner ? ' data-locked' : '' ?>>
      <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
      <input type="hidden" name="macro_id" value="" data-macro-id>
      <div class="composer__tools">
        <?php if ($macros): ?><button type="button" class="btn btn--ghost btn--sm" data-macros-open>▤ Шаблоны</button><?php endif; ?>
        <?php if ($aiReady): ?><button type="button" class="btn btn--ghost btn--sm" data-draft="<?= e($action('draft')) ?>">✨ Черновик ИИ</button><?php endif; ?>
        <label class="check"><input type="checkbox" name="internal" data-internal<?= $owner ? ' checked disabled' : '' ?>> Заметка (клиент не увидит)</label>
        <?php if ($owner): ?><input type="hidden" name="internal" value="1"><?php endif; ?>
        <span class="desks" title="Куда приходят сообщения тикета"><?php foreach ($desks as $d): ?><i class="desk desk--<?= $d ?>"><?= $d === 'tg' ? 'группа TG' : 'беседа VK' ?></i><?php endforeach; ?></span>
      </div>
      <textarea name="text" rows="3" placeholder="Ответ клиенту <?= e(['telegram' => 'в Telegram', 'vk' => 'во ВКонтакте', 'web' => 'в чат на сайте'][$contact['channel']]) ?>… Enter — отправить, Shift+Enter — новая строка" required data-reply></textarea>
      <div class="composer__send">
        <?php if (!$owner): ?><button class="btn btn--ghost" name="close" value="1">Ответить и закрыть</button><?php endif; ?>
        <button class="btn btn--primary"><?= $owner ? 'Оставить заметку' : 'Отправить' ?></button>
      </div>
    </form>
  </section>
  <aside class="info">
    <div class="panel">
      <div class="contact"><span class="ava ava--lg ch-bg--<?= e($contact['channel']) ?>"><?= e(mb_substr($contact['name'], 0, 1)) ?></span><div><b><?= e($contact['name']) ?></b><small><?= e($channelLabel[$contact['channel']]) ?><?= $contact['username'] ? ' · @' . e($contact['username']) : '' ?></small></div></div>
      <?php if ($url = Contacts::profileUrl($contact)): ?><a class="small" href="<?= e($url) ?>" target="_blank" rel="noopener">Профиль ↗</a><?php endif; ?>
      <dl class="facts">
        <dt>Категория</dt><dd><?= e(\Relay\Bot\Texts::get('category.' . $ticket['category'])) ?></dd>
        <?php if (!empty($ticket['flow_path'])): ?><dt>Сценарий</dt><dd><?= e($ticket['flow_path']) ?></dd><?php endif; ?>
        <dt>Создан</dt><dd><?= e(date('d.m.Y H:i', strtotime($ticket['created_at']))) ?></dd>
        <dt>Первый ответ</dt><dd><?= $ticket['first_reply_at'] ? e(human_minutes((strtotime($ticket['first_reply_at']) - strtotime($ticket['created_at'])) / 60)) : '—' ?></dd>
        <dt>Оценка</dt><dd><?= $ticket['rating'] ? str_repeat('★', (int) $ticket['rating']) : '—' ?></dd>
        <dt>Язык</dt><dd><?= e(strtoupper($contact['lang'])) ?></dd>
        <dt>Согласие ПД</dt><dd><?= $consent && !$consent['revoked_at'] ? '✓ ' . e(date('d.m.Y', strtotime($consent['created_at']))) . ' · v' . e($consent['version']) : '<span class="warn">нет</span>' ?></dd>
      </dl>
      <form method="post" action="<?= e($action('assign')) ?>" class="inline-form" data-autosubmit>
        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
        <label>Исполнитель<select name="agent_id"<?= !$senior && $lead && (int) $lead['id'] !== (int) $agent['id'] ? ' disabled' : '' ?>><option value="">— свободен</option><?php foreach ($agents as $a): ?><option value="<?= (int) $a['id'] ?>" <?= (int) $ticket['assignee_id'] === (int) $a['id'] ? 'selected' : '' ?>><?= e($a['name']) ?></option><?php endforeach; ?></select></label>
      </form>
      <form method="post" action="<?= e($action('priority')) ?>" class="inline-form" data-autosubmit>
        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
        <label>Приоритет<select name="priority"><?php foreach (['Обычный', 'Высокий', 'Срочный'] as $i => $p): ?><option value="<?= $i ?>" <?= (int) $ticket['priority'] === $i ? 'selected' : '' ?>><?= $p ?></option><?php endforeach; ?></select></label>
      </form>
      <?php if (Auth::can('manager', $agent)): ?>
        <form method="post" action="<?= e($action('ban')) ?>" class="inline-form">
          <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
          <?php if (Contacts::isBanned($contact)): ?>
            <input type="hidden" name="hours" value="0"><p class="small warn">Заблокирован до <?= e(date('d.m H:i', strtotime($contact['banned_until']))) ?></p><button class="btn btn--ghost btn--sm">Разблокировать</button>
          <?php else: ?>
            <label>Блокировка<select name="hours"><option value="24">на сутки</option><option value="168">на неделю</option><option value="8760">на год</option></select></label><button class="btn btn--ghost btn--sm" data-confirm="Заблокировать клиента?">Заблокировать</button>
          <?php endif; ?>
        </form>
      <?php endif; ?>
    </div>
    <?php if ($history): ?>
      <div class="panel"><h2>Прошлые обращения</h2>
        <?php foreach ($history as $h): ?><a class="mini" href="<?= e(url('panel/tickets/' . $h['id'])) ?>"><b>#<?= e($h['public_id']) ?></b> <?= e(mb_substr($h['subject'], 0, 40)) ?><small><?= e($statusLabel[$h['status']]) ?> · <?= e(date('d.m.y', strtotime($h['created_at']))) ?></small></a><?php endforeach; ?>
      </div>
    <?php endif; ?>
  </aside>
</div>
</section>
</div>

<?php if ($macros): ?>
<div class="drawer" data-macros hidden>
  <div class="drawer__panel" role="dialog" aria-label="Шаблоны ответов">
    <div class="drawer__head">
      <h2>Шаблоны ответов</h2>
      <input type="search" placeholder="Поиск: возврат, оплата, !refund…" data-macro-search aria-label="Поиск шаблона">
      <button type="button" class="icon-btn" data-macros-close aria-label="Закрыть">✕</button>
    </div>
    <div class="drawer__body">
      <nav class="mlist" data-macro-list>
        <?php foreach ($macros as $cat => $list): ?>
          <div class="mlist__group"><p class="mlist__cat"><?= e($cat) ?></p>
          <?php foreach ($list as $mc): ?>
            <button type="button" class="mlist__item" data-macro-pick="<?= (int) $mc['id'] ?>" data-q="<?= e(mb_strtolower($mc['title'] . ' ' . $mc['shortcut'] . ' ' . $mc['description'])) ?>">
              <b><?= e($mc['title']) ?></b><span><?= $mc['shortcut'] ? '!' . e($mc['shortcut']) : '' ?><?= $mc['close_after'] ? ' · закроет тикет' : '' ?></span>
            </button>
          <?php endforeach; ?></div>
        <?php endforeach; ?>
      </nav>
      <div class="mprev" data-macro-preview><p class="empty">Выберите шаблон слева — здесь будет инструкция и текст для клиента.</p></div>
    </div>
  </div>
</div>
<?php foreach ($macros as $list): foreach ($list as $mc): ?>
<template data-macro-tpl="<?= (int) $mc['id'] ?>">
  <h3><?= e($mc['title']) ?></h3>
  <?php if ($mc['description']): ?><p class="mprev__when"><b>Когда применять:</b> <?= e($mc['description']) ?></p><?php endif; ?>
  <?php if ($mc['steps']): ?>
    <div class="mprev__steps"><p><b>Шаги для сотрудника</b> <span class="muted small">клиент их не видит</span></p>
      <?php foreach (preg_split('~\R~u', trim($mc['steps'])) as $i => $step): if (trim($step) === '') continue; ?>
        <label class="check"><input type="checkbox"> <?= e(preg_replace('~^\s*(\d+[.)]|[-•])\s*~u', '', $step)) ?></label>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
  <p class="mprev__label">Клиент получит:</p>
  <div class="mprev__body" data-body><?= nl2br(e(Macros::render($mc['body'], $ticket, $contact, $agent))) ?></div>
  <div class="mprev__actions">
    <button type="button" class="btn btn--ghost" data-macro-insert="<?= (int) $mc['id'] ?>">Вставить и отредактировать</button>
    <form method="post" action="<?= e($action('macro')) ?>"><input type="hidden" name="_csrf" value="<?= e($csrf) ?>"><input type="hidden" name="macro_id" value="<?= (int) $mc['id'] ?>"><button class="btn btn--primary"><?= $mc['close_after'] ? 'Отправить и закрыть' : 'Отправить сразу' ?></button></form>
  </div>
  <textarea hidden data-raw><?= e(Macros::render($mc['body'], $ticket, $contact, $agent)) ?></textarea>
</template>
<?php endforeach; endforeach; ?>
<?php endif; ?>
