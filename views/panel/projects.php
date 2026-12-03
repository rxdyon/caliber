<?php /** @var array $projects @var array $preview @var string $current @var bool $rollback @var string $csrf */
$grad = static function (array $c): string {
    $c = $c ?: ['#21A038', '#42E3B4', '#2FC8E8', '#7B61FF'];
    $c = array_pad($c, 4, end($c));
    return "linear-gradient(120deg,{$c[0]},{$c[1]} 35%,{$c[2]} 70%,{$c[3]})";
};
$kinds = ['game' => 'Игровой проект', 'product' => 'Онлайн-сервис', 'shop' => 'Магазин', 'service' => 'Услуги'];
?>
<header class="head">
  <h1>Проекты <span class="tag"><?= count($projects) ?></span></h1>
  <div class="head__actions">
    <?php if ($rollback): ?>
      <form method="post" action="<?= e(url('panel/projects/rollback')) ?>">
        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>"><button class="btn btn--ghost" data-confirm="Вернуть сценарий, который был до последнего применения?">↶ Вернуть прежний сценарий</button>
      </form>
    <?php endif; ?>
  </div>
</header>

<p class="muted pj-lead">Один движок — много проектов. Пресет задаёт бренд, сценарий бота, шаблоны стаффа, названия категорий и знания ИИ. После применения всё правится в «Сценарии» и «Шаблонах» как обычно.</p>

<div class="pj-grid">
  <?php foreach ($projects as $slug => $p): $pv = $preview[$slug] ?? []; $on = $slug === $current; ?>
    <article class="pj<?= $on ? ' is-on' : '' ?>" style="--pj: <?= e($grad($p['palette'])) ?>">
      <div class="pj__hero">
        <div class="pj__mark" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($p['name'], 0, 1))) ?></div>
        <div class="pj__title">
          <h2><?= e($p['name']) ?><?php if ($on): ?> <span class="tag tag--on">активен</span><?php endif; ?></h2>
          <p><?= e($p['tagline'] ?: ($kinds[$p['kind']] ?? $p['kind'])) ?></p>
        </div>
      </div>

      <dl class="pj__stats">
        <div><dt>Экранов</dt><dd><?= ($pv['screens'] ?? 0) < 0 ? 'встр.' : (int) ($pv['screens'] ?? 0) ?></dd></div>
        <div><dt>Шаблонов</dt><dd><?= (int) ($pv['macros'] ?? 0) ?><?php if (!empty($pv['new'])): ?><small>+<?= (int) $pv['new'] ?> новых</small><?php endif; ?></dd></div>
        <div><dt>Ссылок</dt><dd><?= count($p['links']) ?></dd></div>
      </dl>

      <?php if ($p['servers']): ?>
        <ul class="pj__servers">
          <?php foreach ($p['servers'] as $sv): ?>
            <li><span><?= e($sv['name']) ?></span><code><?= e($sv['address']) ?><?= !empty($sv['port']) ? ':' . (int) $sv['port'] : '' ?></code></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>

      <?php if ($p['links']): ?>
        <div class="pj__links">
          <?php foreach ($p['links'] as $l): ?>
            <a href="<?= e($l['url']) ?>" target="_blank" rel="noopener"><?= e(($l['emoji'] ?? '') . ' ' . $l['label']) ?></a>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

      <?php if ($p['categories']): ?>
        <div class="pj__cats">
          <?php foreach ($p['categories'] as $c): ?><span class="tag"><?= e(($c[0] ?? '') . ' ' . ($c[1] ?? '')) ?></span><?php endforeach; ?>
        </div>
      <?php endif; ?>

      <form class="pj__apply" method="post" action="<?= e(url('panel/projects/' . $slug)) ?>">
        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
        <div class="pj__parts">
          <?php if ($p['flow']): ?><label class="check"><input type="checkbox" name="parts[]" value="flow" checked> Сценарий бота</label><?php endif; ?>
          <?php if ($p['macros']): ?><label class="check"><input type="checkbox" name="parts[]" value="macros" checked> Шаблоны</label><?php endif; ?>
          <label class="check"><input type="checkbox" name="parts[]" value="settings" checked> Бренд и ссылки</label>
        </div>
        <button class="btn <?= $on ? 'btn--ghost' : 'btn--primary' ?>" data-confirm="Применить «<?= e($p['name']) ?>»? Текущий сценарий сохранится — его можно будет вернуть."><?= $on ? 'Применить заново' : 'Применить' ?></button>
      </form>
    </article>
  <?php endforeach; ?>

  <article class="pj pj--add">
    <h2>+ Новый проект</h2>
    <ol class="guide__steps">
      <li>Скопируйте <code>projects/_template</code> в <code>projects/&lt;slug&gt;</code>.</li>
      <li>Заполните <code>project.php</code>: бренд, ссылки, сервера, сценарий, шаблоны, знания ИИ.</li>
      <li>Запушьте в main — после деплоя проект появится здесь. Токены в файл не кладите: они только в «Настройках».</li>
    </ol>
    <p class="muted">Подробно — в <code>projects/README.md</code>.</p>
  </article>
</div>
