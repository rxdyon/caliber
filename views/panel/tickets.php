<?php /** @var array $rows @var array $f @var int $activeId */ ?>
<div class="inbox">
  <?= \Relay\Core\View::render('panel/_queue', compact('rows', 'f', 'activeId')) ?>
  <section class="inbox__pane inbox__pane--empty">
    <div class="pick">
      <div class="pick__orb" aria-hidden="true"><?= logo(72) ?></div>
      <h1>Выберите обращение</h1>
      <p class="muted">Слева — очередь: сверху срочные, дальше по времени ожидания. Точка — клиент ждёт ответа.</p>
      <div class="pick__keys"><span><kbd>/</kbd> поиск</span><span><kbd>J</kbd><kbd>K</kbd> по списку</span><span><kbd>Enter</kbd> отправить</span><span><kbd>⌘K</kbd> команды</span></div>
    </div>
  </section>
</div>
