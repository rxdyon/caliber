<?php /** @var array $reach @var int $queued @var string $csrf */ ?>
<header class="head"><h1>Рассылка</h1></header>
<section class="grid2">
  <form class="panel stack" method="post" action="<?= e(url('panel/broadcast')) ?>">
    <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
    <label>Сообщение<textarea name="text" rows="7" maxlength="3500" required placeholder="Например: сегодня с 02:00 до 03:00 плановые работы…" data-count></textarea></label>
    <div class="row-gap">
      <label class="check"><input type="checkbox" name="channels[]" value="telegram" checked> Telegram · <?= (int) ($reach['telegram'] ?? 0) ?></label>
      <label class="check"><input type="checkbox" name="channels[]" value="vk" checked> ВКонтакте · <?= (int) ($reach['vk'] ?? 0) ?></label>
    </div>
    <button class="btn btn--primary" data-confirm="Отправить всем выбранным получателям?">Отправить</button>
  </form>
  <div class="panel">
    <h2>Как это работает</h2>
    <p class="muted">Сообщения уходят через очередь — около 20 в секунду, чтобы не упереться в лимиты Telegram и VK. Заблокировавшие бота и забаненные пропускаются.</p>
    <div class="kpi kpi--flat"><small>Сейчас в очереди</small><b><?= $queued ?></b></div>
  </div>
</section>
