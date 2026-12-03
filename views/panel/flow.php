<?php
/** @var array $tree @var ?array $node @var ?int $new @var array $totals @var string $csrf */
use Relay\Domain\Flow;

$kindIcon = ['menu' => '☰', 'answer' => '✓', 'ticket' => '✎', 'ai' => '✦', 'link' => '↗', 'action' => '⚡'];
$editing = $node ?? ['id' => 0, 'parent_id' => $new ?: null, 'kind' => 'answer', 'emoji' => '', 'title' => '', 'title_en' => '', 'body' => '', 'body_en' => '', 'category' => null, 'target' => '', 'tone' => 'violet', 'is_active' => 1, 'views' => 0, 'helped' => 0, 'escalated' => 0];
$isRoot = $editing['id'] && !$editing['parent_id'];
$render = static function (array $nodes, int $depth = 0) use (&$render, $editing, $kindIcon, $csrf): string {
    $out = '<ul class="ftree' . ($depth ? '' : ' ftree--root') . '">';
    foreach ($nodes as $i => $n) {
        $on = (int) $n['id'] === (int) $editing['id'] ? ' is-on' : '';
        $off = $n['is_active'] ? '' : ' is-off';
        $rate = $n['views'] ? (int) round(100 * $n['helped'] / max(1, $n['views'])) : null;
        $out .= '<li style="--i:' . $i . '"><div class="fnode' . $on . $off . '">'
            . '<a href="' . e(url('panel/flow?n=' . $n['id'])) . '"><i class="fnode__k fnode__k--' . e($n['kind']) . '">' . $kindIcon[$n['kind']] . '</i>'
            . '<span>' . e(trim($n['emoji'] . ' ' . $n['title'])) . '</span></a>'
            . '<small title="показов · помогло">' . (int) $n['views'] . ($rate !== null && $n['kind'] === 'answer' ? ' · ' . $rate . '%' : '') . '</small>';
        if ($n['parent_id']) {
            $out .= '<form method="post" action="' . e(url('panel/flow')) . '" class="fnode__mv"><input type="hidden" name="_csrf" value="' . e($csrf) . '"><input type="hidden" name="id" value="' . (int) $n['id'] . '">'
                . '<button name="op" value="up" title="Выше" aria-label="Выше">↑</button><button name="op" value="down" title="Ниже" aria-label="Ниже">↓</button></form>';
        }
        $out .= '</div>';
        if ($n['children']) {
            $out .= $render($n['children'], $depth + 1);
        }
        if ($n['kind'] === 'menu') {
            $out .= '<a class="fadd" href="' . e(url('panel/flow?add=' . $n['id'])) . '">+ пункт</a>';
        }
        $out .= '</li>';
    }
    return $out . '</ul>';
};
?>
<header class="head">
  <h1>Сценарий бота <span class="pill">Telegram · VK</span></h1>
  <div class="head__actions">
    <div class="kpis">
      <span><b><?= (int) ($totals['v'] ?? 0) ?></b>показов</span>
      <span><b><?= (int) ($totals['h'] ?? 0) ?></b>«помогло»</span>
      <span><b><?= (int) ($totals['e'] ?? 0) ?></b>к оператору</span>
    </div>
  </div>
</header>
<p class="muted lead">Клиент нажимает кнопки — экран меняется в том же сообщении, с картинкой. Готовые ответы закрывают частые вопросы без оператора, формы сразу создают тикет нужной категории с путём «🏠 › Оплата › …».</p>

<div class="flow">
  <section class="panel flow__tree"><?= $render($tree) ?></section>

  <section class="panel flow__edit">
    <h2><?= $editing['id'] ? 'Пункт: ' . e($editing['title']) : 'Новый пункт' ?><?php if ($editing['id']): ?><span class="muted small">· <?= (int) $editing['views'] ?> показов · <?= (int) $editing['helped'] ?> помогло · <?= (int) $editing['escalated'] ?> к оператору</span><?php endif; ?></h2>
    <form method="post" action="<?= e(url('panel/flow')) ?>" class="stack" data-flow-form>
      <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
      <input type="hidden" name="id" value="<?= (int) $editing['id'] ?>">
      <input type="hidden" name="parent_id" value="<?= (int) ($editing['parent_id'] ?? 0) ?>">
      <?php if (!$isRoot): ?>
      <div class="seg" role="radiogroup" aria-label="Тип">
        <?php foreach (Flow::KINDS as $k => $label): ?>
          <label><input type="radio" name="kind" value="<?= $k ?>" <?= $editing['kind'] === $k ? 'checked' : '' ?> data-kind><span><?= $kindIcon[$k] ?> <?= e($label) ?></span></label>
        <?php endforeach; ?>
      </div>
      <?php else: ?><input type="hidden" name="kind" value="menu"><?php endif; ?>
      <div class="cols cols--emoji">
        <label>Эмодзи<input name="emoji" value="<?= e($editing['emoji']) ?>" maxlength="8" placeholder="💳"></label>
        <label>Название (RU)<input name="title" value="<?= e($editing['title']) ?>" maxlength="80" required data-preview-title></label>
      </div>
      <label>Название (EN)<input name="title_en" value="<?= e((string) $editing['title_en']) ?>" maxlength="80" placeholder="необязательно"></label>
      <label><span data-body-label>Текст экрана</span><textarea name="body" rows="6" data-preview-body placeholder="Можно <b>жирный</b>, <i>курсив</i>, <a href=&quot;https://…&quot;>ссылки</a>"><?= e((string) $editing['body']) ?></textarea></label>
      <details><summary class="small muted">Текст на английском</summary><textarea name="body_en" rows="4"><?= e((string) $editing['body_en']) ?></textarea></details>
      <div class="cols">
        <label data-show="ticket">Категория тикета<select name="category"><?php foreach (Flow::categories() as $k => $l): ?><option value="<?= $k ?>" <?= $editing['category'] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
        <label data-show="link">Ссылка<input name="target" value="<?= e((string) $editing['target']) ?>" placeholder="https://"></label>
        <label data-show="action">Действие<select name="target" disabled><?php foreach (Flow::ACTIONS as $k => $l): ?><option value="<?= $k ?>" <?= $editing['target'] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
        <label>Цвет карточки<span class="tones"><?php foreach (Flow::TONES as $t): ?><label class="tone tone--<?= $t ?>"><input type="radio" name="tone" value="<?= $t ?>" <?= ($editing['tone'] ?: 'violet') === $t ? 'checked' : '' ?>><i></i></label><?php endforeach; ?></span></label>
      </div>
      <label class="check"><input type="checkbox" name="is_active" value="1" <?= $editing['is_active'] ? 'checked' : '' ?>> Показывать клиентам</label>
      <div class="row-gap">
        <button class="btn btn--primary">Сохранить</button>
        <?php if ($editing['id'] && !$isRoot): ?><button class="btn btn--ghost" name="op" value="delete" formnovalidate data-confirm="Удалить пункт и всё, что внутри?">Удалить</button><?php endif; ?>
      </div>
    </form>
  </section>

  <aside class="flow__preview" aria-label="Как увидит клиент">
    <div class="phone">
      <div class="phone__bar"><span class="phone__ava"><?= logo(22, false) ?></span><b>Поддержка</b><small>бот</small></div>
      <div class="phone__chat">
        <div class="pvb">
          <?php if ($editing['id']): ?><img src="<?= e(url('panel/flow/card/' . $editing['id'])) ?>?v=<?= e(substr(md5(json_encode($editing)), 0, 8)) ?>" alt="Карточка экрана" loading="lazy" width="1280" height="640"><?php else: ?><div class="pvb__ph">картинка появится после сохранения</div><?php endif; ?>
          <div class="pvb__text"><b data-pv-title><?= e(trim($editing['emoji'] . ' ' . $editing['title'])) ?></b><div data-pv-body><?= \Relay\Bot\Screens::html((string) $editing['body']) ?></div></div>
        </div>
        <div class="kb">
          <?php if ($editing['id'] && $editing['kind'] === 'menu'): foreach (Flow::children((int) $editing['id'], true) as $c): ?>
            <span class="kb__b<?= $c['is_active'] ? '' : ' is-off' ?>"><?= e(Flow::label($c)) ?></span>
          <?php endforeach; elseif ($editing['kind'] === 'answer'): ?>
            <span class="kb__b kb__b--ok">👍 Помогло</span><span class="kb__b kb__b--pri">💬 Позвать оператора</span>
          <?php elseif ($editing['kind'] === 'ticket'): ?>
            <span class="kb__b kb__b--no">✖ Отмена</span>
          <?php endif; ?>
          <?php if (!$isRoot): ?><span class="kb__b kb__b--wide">‹ Назад</span><?php endif; ?>
        </div>
      </div>
    </div>
  </aside>
</div>
