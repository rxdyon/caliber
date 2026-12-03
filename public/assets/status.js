// Relay status page: count-up numbers, live refresh every 30 s while visible.
(() => {
  const root = document.querySelector('[data-status-url]');
  if (!root) return;
  const reduce = matchMedia('(prefers-reduced-motion: reduce)').matches;
  document.querySelectorAll('[data-count]').forEach((el) => {
    const to = +el.dataset.count || 0;
    if (reduce || !to) { el.textContent = to.toLocaleString('ru-RU'); return; }
    const t0 = performance.now(), d = 1100;
    const step = (t) => { const k = Math.min(1, (t - t0) / d), e = 1 - Math.pow(1 - k, 3); el.textContent = Math.round(to * e).toLocaleString('ru-RU'); k < 1 && requestAnimationFrame(step); };
    requestAnimationFrame(step);
  });
  const labels = { ok: 'Работает', degraded: 'С задержками', down: 'Недоступно', off: 'Не подключено' };
  const heads = { ok: 'Все системы работают', degraded: 'Часть систем работает с задержками', down: 'Есть сбой — мы уже чиним' };
  const updated = document.querySelector('[data-updated]');
  let last = Date.now();
  const tick = () => { const s = Math.round((Date.now() - last) / 1000); updated.textContent = s < 5 ? 'только что' : s + ' с назад'; };
  setInterval(tick, 1000);
  const refresh = async () => {
    if (document.hidden) return;
    try {
      const r = await fetch(root.dataset.statusUrl, { cache: 'no-store' });
      const j = await r.json();
      let worst = 'ok';
      for (const [k, s] of Object.entries(j.now)) {
        const el = document.querySelector(`[data-comp="${k}"]`);
        if (s === 'down') worst = 'down'; else if (s === 'degraded' && worst === 'ok') worst = 'degraded';
        if (!el || el.dataset.state === s) continue;
        el.dataset.state = s;
        el.querySelector('[data-state-label]').textContent = labels[s];
        el.classList.remove('flash'); void el.offsetWidth; el.classList.add('flash');
      }
      document.body.dataset.state = worst;
      document.querySelector('[data-headline]').textContent = heads[worst];
      last = Date.now(); tick();
    } catch (e) { /* offline: keep the last state */ }
  };
  setInterval(refresh, 30000);
  document.addEventListener('visibilitychange', refresh);
})();
