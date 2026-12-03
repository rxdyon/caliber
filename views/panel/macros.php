<?php /** @var array $groups @var ?array $edit @var bool $isNew @var array $agent @var string $csrf */
use Relay\Core\Auth;
use Relay\Domain\Macros;
$canEdit = Auth::can('manager', $agent);
$total = array_sum(array_map('count', $groups));
$form = $edit ?? ($isNew ? ['id' => 0, 'title' => '', 'category' => 'general', 'shortcut' => '', 'description' => '', 'body' => '', 'steps' => '', 'close_after' => 0] : null);
?>
<header class="head">
  <h1>Шаблоны ответов <span class="tag"><?= $total ?></span></h1>
  <div class="head__actions">
    <input type="search" class="search" placeholder="Найти шаблон…" data-filter=".mcard" aria-label="Поиск по шаблонам">
    <?php if ($canEdit): ?>
      <form method="post" action="<?= e(url('panel/macros')) ?>"><input type="hidden" name="_csrf" value="<?= e($csrf) ?>"><button class="btn btn--ghost" name="op" value="seed" title="Добавит недостающие шаблоны из встроенной библиотеки, ваши правки не тронет">↧ Библиотека</button></form>
      <a class="btn btn--primary" href="<?= e(url('panel/macros?new')) ?>">+ Новый шаблон</a>
    <?php endif; ?>
  </div>
</header>

<section class="panel guide">
  <div>
    <h2>Как пользоваться</h2>
    <ol class="guide__steps">
      <li><b>В рабочей группе Telegram</b> — в теме тикета напишите <code>!команда</code>, например <code>!payment</code>. Клиент получит готовый текст с подставленными данными. Просто <code>!</code> — список всех команд.</li>
      <li><b>В панели</b> — в тикете нажмите «▤ Шаблоны»: слева список, справа — когда применять, чек-лист и текст. Можно отправить сразу или вставить и поправить.</li>
      <li><b>Шаги</b> — это инструкция для вас, клиент её не видит. Пройдите их до отправки, чтобы ответ был точным.</li>
    </ol>
  </div>
  <div>
    <h2>Переменные</h2>
    <dl class="vars"><?php foreach (Macros::VARIABLES as $k => $label): ?><dt><code><?= e($k) ?></code></dt><dd><?= e($label) ?></dd><?php endforeach; ?></dl>
  </div>
</section>

<?php if ($form && $canEdit): ?>
<form class="panel stack panel--accent" method="post" action="<?= e(url('panel/macros')) ?>" id="edit">
  <h2><?= $form['id'] ? 'Редактирование шаблона' : 'Новый шаблон' ?></h2>
  <input type="hidden" name="_csrf" value="<?= e($csrf) ?>"><input type="hidden" name="id" value="<?= (int) $form['id'] ?>">
  <div class="cols cols--3">
    <label>Название<input name="title" value="<?= e($form['title']) ?>" maxlength="80" required></label>
    <label>Раздел<select name="category"><?php foreach (Macros::CATEGORIES as $k => $label): ?><option value="<?= $k ?>" <?= $form['category'] === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></label>
    <label>Команда (без «!»)<input name="shortcut" value="<?= e($form['shortcut'] ?? '') ?>" maxlength="32" placeholder="refund" pattern="[a-zA-Z0-9_\-а-яёА-ЯЁ]*"></label>
  </div>
  <label>Когда применять<input name="description" value="<?= e($form['description'] ?? '') ?>" maxlength="255" placeholder="Клиент пишет, что оплатил, но доступа нет"></label>
  <div class="cols">
    <label>Текст для клиента<textarea name="body" rows="9" required data-preview-src><?= e($form['body']) ?></textarea></label>
    <label>Шаги для сотрудника — по одному на строку<textarea name="steps" rows="9" placeholder="1. Найдите платёж по номеру заказа&#10;2. Проверьте статус в кабинете&#10;3. …"><?= e($form['steps'] ?? '') ?></textarea></label>
  </div>
  <label class="check"><input type="checkbox" name="close_after" value="1" <?= !empty($form['close_after']) ? 'checked' : '' ?>> Закрывать тикет после отправки</label>
  <div class="row-gap"><button class="btn btn--primary">Сохранить</button><a class="btn btn--ghost" href="<?= e(url('panel/macros')) ?>">Отмена</a></div>
</form>
<?php endif; ?>

<?php if (!$groups): ?><p class="empty panel">Шаблонов пока нет. Нажмите «↧ Библиотека», чтобы добавить 20 готовых с инструкциями.</p><?php endif; ?>
<?php foreach ($groups as $cat => $list): ?>
  <section class="mgroup">
    <h2 class="mgroup__title"><?= e($cat) ?> <span class="muted small"><?= count($list) ?></span></h2>
    <div class="mgrid">
      <?php foreach ($list as $m): ?>
        <article class="mcard" id="m<?= (int) $m['id'] ?>" data-q="<?= e(mb_strtolower($m['title'] . ' ' . $m['shortcut'] . ' ' . $m['description'] . ' ' . $m['body'])) ?>">
          <header><b><?= e($m['title']) ?></b><?php if ($m['shortcut']): ?><code>!<?= e($m['shortcut']) ?></code><?php endif; ?></header>
          <?php if ($m['description']): ?><p class="mcard__when"><?= e($m['description']) ?></p><?php endif; ?>
          <details>
            <summary>Текст и шаги</summary>
            <div class="mcard__body"><?= nl2br(e($m['body'])) ?></div>
            <?php if ($m['steps']): ?><ol class="mcard__steps"><?php foreach (preg_split('~\R~u', trim($m['steps'])) as $st): if (trim($st) === '') continue; ?><li><?= e(preg_replace('~^\s*(\d+[.)]|[-•])\s*~u', '', $st)) ?></li><?php endforeach; ?></ol><?php endif; ?>
          </details>
          <footer>
            <span class="muted small">использован <?= (int) $m['uses'] ?> раз<?= $m['close_after'] ? ' · закрывает тикет' : '' ?></span>
            <?php if ($canEdit): ?>
              <a class="icon-btn" href="<?= e(url('panel/macros?edit=' . $m['id'])) ?>#edit" title="Изменить">✎</a>
              <form method="post" action="<?= e(url('panel/macros')) ?>" class="inline"><input type="hidden" name="_csrf" value="<?= e($csrf) ?>"><input type="hidden" name="id" value="<?= (int) $m['id'] ?>"><button class="icon-btn" name="op" value="delete" data-confirm="Удалить шаблон «<?= e($m['title']) ?>»?" title="Удалить">✕</button></form>
            <?php endif; ?>
          </footer>
        </article>
      <?php endforeach; ?>
    </div>
  </section>
<?php endforeach; ?>
