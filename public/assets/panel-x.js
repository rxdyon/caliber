// Relay panel extras: ⌘K command palette, keyboard shortcuts, live dashboard pulse, count-ups, 3D tilt.
// Plain JS, ~5 KB, no dependencies. Every animation uses transform/opacity and respects reduced motion.
(() => {
  'use strict';
  const base = document.body.dataset.base || '/panel';
  const reduce = matchMedia('(prefers-reduced-motion: reduce)').matches;
  const esc = (s) => String(s ?? '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
  const typing = (el) => el && (el.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(el.tagName));

  /* count-up */
  const countUp = (el, to) => {
    const from = +el.textContent.replace(/\D/g, '') || 0;
    if (reduce || from === to) { el.textContent = to.toLocaleString('ru-RU'); return; }
    const t0 = performance.now(), d = 700 + Math.min(600, Math.abs(to - from) * 30);
    const step = (t) => { const k = Math.min(1, (t - t0) / d), e = 1 - Math.pow(1 - k, 3); el.textContent = Math.round(from + (to - from) * e).toLocaleString('ru-RU'); k < 1 && requestAnimationFrame(step); };
    requestAnimationFrame(step);
  };
  document.querySelectorAll('[data-count]').forEach((el) => countUp(el, +el.dataset.count || 0));

  /* 3D tilt for hero / tiles (pointer devices only) */
  if (!reduce && matchMedia('(hover: hover)').matches) {
    document.querySelectorAll('[data-tilt], .tile').forEach((el) => {
      el.addEventListener('pointermove', (e) => {
        const r = el.getBoundingClientRect(), x = (e.clientX - r.left) / r.width - .5, y = (e.clientY - r.top) / r.height - .5;
        el.style.setProperty('--rx', (-y * 4).toFixed(2) + 'deg'); el.style.setProperty('--ry', (x * 5).toFixed(2) + 'deg');
        el.style.setProperty('--mx', (x + .5) * 100 + '%'); el.style.setProperty('--my', (y + .5) * 100 + '%');
      });
      el.addEventListener('pointerleave', () => { el.style.removeProperty('--rx'); el.style.removeProperty('--ry'); });
    });
  }

  /* live clock + dashboard pulse */
  const clocks = document.querySelectorAll('[data-clock]');
  const tick = () => { const t = new Date().toLocaleTimeString('ru-RU', { hour: '2-digit', minute: '2-digit', timeZone: 'Europe/Moscow' }); clocks.forEach((c) => { c.textContent = t; }); };
  if (clocks.length) { tick(); setInterval(tick, 15000); }
  const pulseUrl = document.querySelector('[data-pulse-url]');
  const ago = (ts) => { const s = Math.max(0, Date.now() / 1000 - ts); return s < 60 ? 'только что' : s < 3600 ? Math.floor(s / 60) + ' мин назад' : s < 86400 ? Math.floor(s / 3600) + ' ч назад' : Math.floor(s / 86400) + ' дн назад'; };
  if (pulseUrl) {
    const url = JSON.parse(pulseUrl.textContent);
    const feed = document.querySelector('[data-feed]');
    let busy = false;
    const pulse = async () => {
      if (busy || document.hidden) return;
      busy = true;
      try {
        const r = await fetch(url, { headers: { Accept: 'application/json' }, cache: 'no-store' });
        if (!r.ok) return;
        const p = await r.json();
        for (const k of ['open', 'unassigned', 'today', 'waiting']) document.querySelectorAll(`[data-pulse="${k}"]`).forEach((el) => countUp(el, p[k]));
        const oc = document.querySelector('[data-online-count]'); if (oc) oc.textContent = p.online.length;
        const badge = document.querySelector('[data-open-count]'); if (badge) badge.textContent = p.open || '';
        if (feed) {
          const known = new Set([...feed.querySelectorAll('li[data-id]')].map((li) => +li.dataset.id));
          const fresh = p.events.filter((e) => !known.has(e.id)).reverse();
          if (fresh.length) feed.querySelector('.feed__empty')?.remove();
          for (const ev of fresh) {
            feed.insertAdjacentHTML('afterbegin', `<li data-id="${ev.id}" class="feed__${esc(ev.kind)} is-new"><a href="${base}/tickets/${ev.tid}"><b>${esc(ev.who)}</b><span>${esc(ev.text)}</span><time data-ts="${ev.at}">${ago(ev.at)}</time></a></li>`);
          }
          [...feed.children].slice(8).forEach((li) => li.remove());
          feed.querySelectorAll('time[data-ts]').forEach((t) => { t.textContent = ago(+t.dataset.ts); });
        }
      } catch { /* offline */ } finally { busy = false; }
    };
    setInterval(pulse, 5000);
    document.addEventListener('visibilitychange', pulse);
  }

  /* command palette */
  const pages = [...document.querySelectorAll('.side__nav a')].map((a) => ({ title: a.textContent.replace(/\d+$/, '').trim(), href: a.href, icon: a.querySelector('span')?.textContent || '→' }));
  const actions = [
    { title: 'Мои тикеты', href: `${base}/tickets?mine=1`, icon: '◉' },
    { title: 'Без исполнителя', href: `${base}/tickets?status=open`, icon: '◌' },
    { title: 'Сменить тему', run: () => document.querySelector('[data-theme-toggle]')?.click(), icon: '◐' },
    { title: 'Горячие клавиши', run: () => help(), icon: '?' },
  ];
  let dlg, input, list, items = [], sel = 0, timer, ctrl;
  const build = () => {
    dlg = document.createElement('dialog');
    dlg.className = 'palette';
    dlg.innerHTML = '<div class="palette__box"><div class="palette__in"><span aria-hidden="true">⌕</span><input type="search" placeholder="Тикет, клиент, шаблон или раздел…" aria-label="Поиск" autocomplete="off"><kbd>esc</kbd></div><ul class="palette__list" role="listbox"></ul><p class="palette__foot"><span><kbd>↑</kbd><kbd>↓</kbd> выбрать</span><span><kbd>↵</kbd> открыть</span><span><kbd>?</kbd> все клавиши</span></p></div>';
    document.body.append(dlg);
    input = dlg.querySelector('input'); list = dlg.querySelector('ul');
    dlg.addEventListener('click', (e) => { if (e.target === dlg) close(); });
    input.addEventListener('input', () => { clearTimeout(timer); render(local()); timer = setTimeout(remote, 120); });
    input.addEventListener('keydown', (e) => {
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); sel = (sel + (e.key === 'ArrowDown' ? 1 : -1) + items.length) % Math.max(1, items.length); mark(); }
      if (e.key === 'Enter') { e.preventDefault(); go(items[sel]); }
    });
    list.addEventListener('click', (e) => { const li = e.target.closest('li[data-i]'); li && go(items[+li.dataset.i]); });
    list.addEventListener('pointermove', (e) => { const li = e.target.closest('li[data-i]'); if (li && +li.dataset.i !== sel) { sel = +li.dataset.i; mark(); } });
  };
  const local = () => {
    const q = input.value.trim().toLowerCase();
    return [...pages, ...actions].filter((x) => !q || x.title.toLowerCase().includes(q)).map((x) => ({ ...x, group: 'Разделы' }));
  };
  const remote = async () => {
    const q = input.value.trim();
    if (!q) return;
    ctrl?.abort(); ctrl = new AbortController();
    try {
      const r = await fetch(`${base}/search?q=${encodeURIComponent(q)}`, { headers: { Accept: 'application/json' }, signal: ctrl.signal });
      const d = await r.json();
      const ch = { telegram: 'TG', vk: 'VK', web: 'Сайт' };
      render([
        ...local(),
        ...d.tickets.map((t) => ({ group: 'Тикеты', icon: '#', title: `#${t.public_id} · ${t.ai_summary || t.subject || ''}`, sub: `${t.contact} · ${ch[t.channel] || ''}`, href: `${base}/tickets/${t.id}` })),
        ...d.contacts.map((c) => ({ group: 'Клиенты', icon: '◎', title: c.name, sub: (c.username ? '@' + c.username + ' · ' : '') + (ch[c.channel] || ''), href: c.last_ticket ? `${base}/tickets/${c.last_ticket}` : `${base}/tickets?q=${encodeURIComponent(c.name)}` })),
        ...d.macros.map((m) => ({ group: 'Шаблоны', icon: '▤', title: m.title, sub: m.body, copy: m.body })),
      ]);
    } catch { /* aborted */ }
  };
  const render = (arr) => {
    items = arr; sel = 0;
    let g = '';
    list.innerHTML = arr.length ? arr.map((x, i) => (x.group !== g ? `<li class="palette__g">${esc(g = x.group)}</li>` : '') + `<li data-i="${i}" role="option" style="--i:${i}"><span class="palette__ic">${esc(x.icon)}</span><span><b>${esc(x.title)}</b>${x.sub ? `<small>${esc(x.sub)}</small>` : ''}</span></li>`).join('') : '<li class="palette__none">Ничего не нашлось</li>';
    mark();
  };
  const mark = () => list.querySelectorAll('li[data-i]').forEach((li) => { const on = +li.dataset.i === sel; li.classList.toggle('is-sel', on); on && li.scrollIntoView({ block: 'nearest' }); });
  const go = (x) => {
    if (!x) return;
    if (x.copy) { navigator.clipboard?.writeText(x.copy); close(); return; }
    if (x.run) { close(); x.run(); return; }
    location.href = x.href;
  };
  const open = () => { dlg || build(); input.value = ''; render(local()); dlg.showModal(); input.focus(); };
  const close = () => dlg?.open && dlg.close();
  document.addEventListener('click', (e) => { if (e.target.closest('[data-palette-open]')) open(); });

  const help = () => {
    let h = document.querySelector('.keys');
    if (!h) {
      h = document.createElement('dialog'); h.className = 'keys';
      h.innerHTML = '<h2>Горячие клавиши</h2><dl><dt><kbd>⌘</kbd><kbd>K</kbd> / <kbd>/</kbd></dt><dd>Поиск и команды</dd><dt><kbd>g</kbd> <kbd>o</kbd></dt><dd>Обзор</dd><dt><kbd>g</kbd> <kbd>t</kbd></dt><dd>Тикеты</dd><dt><kbd>g</kbd> <kbd>m</kbd></dt><dd>Шаблоны</dd><dt><kbd>j</kbd> <kbd>k</kbd></dt><dd>Вниз / вверх по списку</dd><dt><kbd>↵</kbd></dt><dd>Открыть выбранное</dd><dt><kbd>r</kbd></dt><dd>Ответить в тикете</dd><dt><kbd>esc</kbd></dt><dd>Закрыть / назад</dd></dl><button class="btn btn--ghost btn--sm" type="button">Понятно</button>';
      document.body.append(h);
      h.addEventListener('click', (e) => { if (e.target === h || e.target.closest('button')) h.close(); });
    }
    h.showModal();
  };

  /* shortcuts */
  let g = 0, cursor = -1;
  const rows = () => [...document.querySelectorAll('.main .q-item, .main .rows .row, .main .table tbody tr')];
  document.addEventListener('keydown', (e) => {
    if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); dlg?.open ? close() : open(); return; }
    if (typing(e.target) || e.metaKey || e.ctrlKey || e.altKey || document.querySelector('dialog[open]')) return;
    const k = e.key;
    if (g && Date.now() - g < 900) {
      const to = { o: '', t: '/tickets', m: '/macros', s: '/settings', f: '/flow' }[k];
      g = 0;
      if (to !== undefined) { location.href = base + to; return; }
    }
    if (k === 'g') { g = Date.now(); return; }
    if (k === '/') { e.preventDefault(); const qs = document.querySelector('[data-q-search]'); qs ? (qs.focus(), qs.select()) : open(); return; }
    if (k === 'i' && document.querySelector('[data-info-toggle]')) { document.querySelector('[data-info-toggle]').click(); return; }
    if (k === '?') { help(); return; }
    if (k === 'j' || k === 'k') {
      const r = rows(); if (!r.length) return;
      cursor = Math.max(0, Math.min(r.length - 1, cursor + (k === 'j' ? 1 : -1)));
      r.forEach((x, i) => x.classList.toggle('is-cursor', i === cursor));
      r[cursor].scrollIntoView({ block: 'nearest', behavior: reduce ? 'auto' : 'smooth' });
      return;
    }
    if (k === 'Enter' && cursor >= 0) { const r = rows()[cursor]; const a = r?.matches('a') ? r : r?.querySelector('a'); a && (location.href = a.href); return; }
    if (k === 'r') { const t = document.querySelector('.composer textarea, textarea[name="text"]'); if (t) { e.preventDefault(); t.focus(); } return; }
    if (k === 'Escape') { const b = document.querySelector('.head .back'); b && (location.href = b.href); }
  });
  /* inbox: live queue, active item in view, info pane toggle, top bar counters */
  const ql = document.querySelector('[data-queue]');
  if (ql) {
    const act = ql.querySelector('.q-item.is-active');
    act && act.scrollIntoView({ block: 'center' });
    const all = [...ql.querySelectorAll('.q-item')]; cursor = act ? all.indexOf(act) : -1;
    let html = ql.innerHTML, qbusy = false;
    const refresh = async () => {
      if (qbusy || document.hidden) return; qbusy = true;
      try {
        const r = await fetch(`${ql.dataset.queue}?active=${ql.dataset.active}`, { cache: 'no-store', headers: { 'X-Requested-With': 'fetch' } });
        if (!r.ok) return;
        const next = await r.text();
        if (next !== html) {
          const known = new Set([...ql.querySelectorAll('.q-item')].map((x) => x.dataset.id));
          ql.innerHTML = html = next;
          ql.querySelectorAll('.q-item').forEach((x) => { x.style.animation = 'none'; if (!known.has(x.dataset.id)) x.classList.add('is-new'); });
          const n = document.querySelector('[data-q-count]'); if (n) n.textContent = ql.querySelectorAll('.q-item').length;
        }
      } catch { /* retry next tick */ } finally { qbusy = false; }
    };
    setInterval(refresh, 8000);
    document.addEventListener('visibilitychange', refresh);
  }
  const it = document.querySelector('[data-info-toggle]');
  if (it) {
    const key = 'relay-info';
    const set = (on) => { document.body.classList.toggle('info-off', !on); localStorage.setItem(key, on ? '1' : '0'); };
    if (localStorage.getItem(key) === '0') document.body.classList.add('info-off');
    const narrow = matchMedia('(max-width: 1280px)');
    it.addEventListener('click', () => narrow.matches ? document.body.classList.toggle('info-open') : set(document.body.classList.contains('info-off')));
    document.addEventListener('click', (e) => { if (document.body.classList.contains('info-open') && !e.target.closest('.info, [data-info-toggle]')) document.body.classList.remove('info-open'); });
  }
  if (!pulseUrl && document.querySelector('[data-pulse-top]')) {
    const top = async () => {
      if (document.hidden) return;
      try {
        const r = await fetch(base + '/pulse', { headers: { Accept: 'application/json' }, cache: 'no-store' });
        if (!r.ok) return;
        const p = await r.json();
        for (const k of ['open', 'unassigned']) document.querySelectorAll(`[data-pulse-top="${k}"]`).forEach((el) => { if (el.textContent !== String(p[k])) { el.textContent = p[k]; el.parentElement.classList.remove('is-bump'); void el.offsetWidth; el.parentElement.classList.add('is-bump'); } });
        const badge = document.querySelector('[data-open-count]'); if (badge) badge.textContent = p.open || '';
      } catch { /* offline */ }
    };
    setInterval(top, 15000);
  } else if (pulseUrl) {
    // the dashboard pulse already runs: mirror its numbers into the top bar
    new MutationObserver(() => {
      for (const k of ['open', 'unassigned']) { const src = document.querySelector(`[data-pulse="${k}"]`), dst = document.querySelector(`[data-pulse-top="${k}"]`); if (src && dst) dst.textContent = src.dataset.to || src.textContent; }
    }).observe(document.querySelector('.main'), { subtree: true, childList: true, characterData: true });
  }
})();
