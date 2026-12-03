<?php /** @var array $rows @var array $f @var int $activeId */
$link = static fn(array $over) => url('panel/tickets') . '?' . http_build_query(array_filter(array_merge(['status' => $f['status'], 'channel' => $f['channel'], 'mine' => $f['mine'] ? 1 : null, 'free' => $f['free'] ? 1 : null, 'q' => $f['q']], $over), static fn($v) => $v !== null && $v !== '' && $v !== false));
?>
<section class="queue" aria-label="Очередь тикетов">
  <div class="queue__head">
    <div class="queue__title"><h2>Тикеты <span class="muted" data-q-count><?= count($rows) ?></span></h2>
      <div class="seg seg--mini">
        <a class="<?= $f['mine'] ? 'is-active' : '' ?>" href="<?= e($link(['mine' => $f['mine'] ? null : 1, 'free' => null])) ?>">Мои</a>
        <a class="<?= $f['free'] ? 'is-active' : '' ?>" href="<?= e($link(['free' => $f['free'] ? null : 1, 'mine' => null])) ?>">Свободные</a>
      </div>
    </div>
    <form class="queue__search" method="get" action="<?= e(url('panel/tickets')) ?>">
      <?= icon('search', 16) ?>
      <?php foreach (['status', 'channel'] as $k): if ($f[$k] !== ''): ?><input type="hidden" name="<?= $k ?>" value="<?= e($f[$k]) ?>"><?php endif; endforeach; ?>
      <input type="search" name="q" value="<?= e($f['q']) ?>" placeholder="#ID, имя, тема" aria-label="Поиск по тикетам" data-q-search>
      <kbd>/</kbd>
    </form>
    <nav class="seg" aria-label="Статус">
      <?php foreach (['open' => 'Открытые', 'pending' => 'Ждут', 'closed' => 'Закрытые', 'all' => 'Все'] as $k => $label): ?>
        <a class="<?= $f['status'] === $k ? 'is-active' : '' ?>" href="<?= e($link(['status' => $k])) ?>"><?= $label ?></a>
      <?php endforeach; ?>
    </nav>
    <nav class="chans" aria-label="Канал">
      <?php foreach (['' => 'Все', 'telegram' => 'Telegram', 'vk' => 'VK', 'web' => 'Сайт'] as $k => $label): ?>
        <a class="<?= $f['channel'] === $k ? 'is-active' : '' ?>" href="<?= e($link(['channel' => $k])) ?>"><?php if ($k): ?><i class="ch ch--<?= $k ?>"></i><?php endif; ?><?= $label ?></a>
      <?php endforeach; ?>
    </nav>
  </div>
  <div class="queue__list" data-queue="<?= e(url('panel/queue')) ?>" data-active="<?= (int) $activeId ?>">
    <?= \Relay\Core\View::render('panel/_queue_items', ['rows' => $rows, 'activeId' => $activeId]) ?>
  </div>
</section>
