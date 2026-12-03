<?php /** @var array $ticket @var array $contact @var array $messages @var array $history @var array $agents @var array $macros @var bool $aiReady @var string $csrf @var array $agent */
use Relay\Core\Auth;
use Relay\Domain\Contacts;
$statusLabel = ['open' => 'Открыт', 'pending' => 'Ждёт клиента', 'closed' => 'Закрыт'];
$channelLabel = ['telegram' => 'Telegram', 'vk' => 'ВКонтакте', 'web' => 'Сайт'];
$action = static fn(string $a) => url('panel/tickets/' . $ticket['id'] . '/' . $a);
$lastId = $messages ? (int) end($messages)['id'] : 0;
?>
<header class="head">
  <a class="back" href="<?= e(url('panel/tickets')) ?>">←</a>
  <h1>#<?= e($ticket['public_id']) ?> <span class="status status--<?= e($ticket['status']) ?>" data-status><?= $statusLabel[$ticket['status']] ?></span></h1>
  <div class="head__actions">
    <?php if ($ticket['status'] === 'closed'): ?>
      <form method="post" action="<?= e($action('reopen')) ?>"><input type="hidden" name="_csrf" value="<?= e($csrf) ?>"><button class="btn btn--ghost">Открыть снова</button></form>
    <?php else: ?>
      <form method="post" action="<?= e($action('close')) ?>"><input type="hidden" name="_csrf" value="<?= e($csrf) ?>"><button class="btn btn--ghost">✓ Закрыть</button></form>
    <?php endif; ?>
  </div>
</header>
<div class="ticket">
  <section class="convo">
    <div class="thread" data-thread data-poll="<?= e(url('panel/tickets/' . $ticket['id'] . '/poll')) ?>" data-last="<?= $lastId ?>">
      <?php foreach ($messages as $m) { echo \Relay\Core\View::render('panel/_message', ['m' => $m]); } ?>
    </div>
    <form class="composer" method="post" action="<?= e($action('reply')) ?>" data-composer>
      <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
      <div class="composer__tools">
        <?php if ($macros): ?>
          <select data-macro aria-label="Шаблон ответа"><option value="">Шаблоны…</option><?php foreach ($macros as $mc): ?><option value="<?= e($mc['body']) ?>"><?= e($mc['title']) ?></option><?php endforeach; ?></select>
        <?php endif; ?>
        <?php if ($aiReady): ?><button type="button" class="btn btn--ghost btn--sm" data-draft="<?= e($action('draft')) ?>">✨ Черновик ИИ</button><?php endif; ?>
        <label class="check"><input type="checkbox" name="internal" data-internal> Заметка (клиент не увидит)</label>
      </div>
      <textarea name="text" rows="3" placeholder="Ответ клиенту <?= e(['telegram' => 'в Telegram', 'vk' => 'во ВКонтакте', 'web' => 'в чат на сайте'][$contact['channel']]) ?>… (Ctrl+Enter — отправить)" required data-reply></textarea>
      <div class="composer__send">
        <button class="btn btn--ghost" name="close" value="1">Ответить и закрыть</button>
        <button class="btn btn--primary">Отправить</button>
      </div>
    </form>
  </section>
  <aside class="info">
    <div class="panel">
      <div class="contact"><span class="ava ava--lg ch-bg--<?= e($contact['channel']) ?>"><?= e(mb_substr($contact['name'], 0, 1)) ?></span><div><b><?= e($contact['name']) ?></b><small><?= e($channelLabel[$contact['channel']]) ?><?= $contact['username'] ? ' · @' . e($contact['username']) : '' ?></small></div></div>
      <?php if ($url = Contacts::profileUrl($contact)): ?><a class="small" href="<?= e($url) ?>" target="_blank" rel="noopener">Профиль ↗</a><?php endif; ?>
      <dl class="facts">
        <dt>Категория</dt><dd><?= e(['question' => 'Вопрос', 'bug' => 'Ошибка', 'complaint' => 'Жалоба', 'ai' => 'После ИИ'][$ticket['category']]) ?></dd>
        <dt>Создан</dt><dd><?= e(date('d.m.Y H:i', strtotime($ticket['created_at']))) ?></dd>
        <dt>Первый ответ</dt><dd><?= $ticket['first_reply_at'] ? e(human_minutes((strtotime($ticket['first_reply_at']) - strtotime($ticket['created_at'])) / 60)) : '—' ?></dd>
        <dt>Оценка</dt><dd><?= $ticket['rating'] ? str_repeat('★', (int) $ticket['rating']) : '—' ?></dd>
        <dt>Язык</dt><dd><?= e(strtoupper($contact['lang'])) ?></dd>
      </dl>
      <form method="post" action="<?= e($action('assign')) ?>" class="inline-form" data-autosubmit>
        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
        <label>Исполнитель<select name="agent_id"><option value="">—</option><?php foreach ($agents as $a): ?><option value="<?= (int) $a['id'] ?>" <?= (int) $ticket['assignee_id'] === (int) $a['id'] ? 'selected' : '' ?>><?= e($a['name']) ?></option><?php endforeach; ?></select></label>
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
