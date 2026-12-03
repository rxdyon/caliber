// Customer cabinet: messenger sign-in with polling, live thread updates, auto-growing composer.
(() => {
  const auth = document.querySelector('[data-auth]');
  if (auth) {
    const wait = auth.querySelector('[data-wait]'), open = auth.querySelector('[data-open]'), note = auth.querySelector('[data-wait-text]');
    let timer = null;
    auth.querySelectorAll('[data-via]').forEach((b) => b.addEventListener('click', async () => {
      const via = b.dataset.via;
      const tab = window.open('about:blank', '_blank'); // open synchronously so popup blockers allow it
      auth.querySelectorAll('[data-via]').forEach((x) => (x.disabled = true));
      try {
        const r = await fetch(auth.dataset.start, { method: 'POST', headers: { 'X-Requested-With': 'fetch' } });
        const j = await r.json();
        const link = j.links && (j.links[via] || Object.values(j.links)[0]);
        if (!r.ok || !link) throw new Error(j.error || 'Вход недоступен');
        if (tab) tab.location = link; else location.href = link;
        open.href = link; wait.hidden = false;
        const until = Date.now() + j.ttl * 1000;
        clearInterval(timer);
        timer = setInterval(async () => {
          if (Date.now() > until) { clearInterval(timer); note.textContent = 'Ссылка устарела — нажмите кнопку входа ещё раз.'; reset(); return; }
          const p = await fetch(auth.dataset.poll + '?k=' + j.poll).then((x) => x.json()).catch(() => ({}));
          if (p.state === 'ok') {
            clearInterval(timer); wait.querySelector('.ring').classList.add('is-ok'); note.textContent = 'Готово, открываем кабинет…';
            (document.startViewTransition ? document.startViewTransition(() => location.reload()) : location.reload());
          } else if (p.state === 'denied' || p.state === 'expired') {
            clearInterval(timer); note.textContent = p.state === 'denied' ? 'Вход отклонён в боте.' : 'Ссылка устарела.'; reset();
          }
        }, 1500);
      } catch (e) { if (tab) tab.close(); note.textContent = e.message; wait.hidden = false; reset(); }
    }));
    const reset = () => auth.querySelectorAll('[data-via]').forEach((x) => (x.disabled = false));
    // subtle 3D tilt
    auth.addEventListener('pointermove', (e) => {
      const r = auth.getBoundingClientRect(), x = (e.clientX - r.left) / r.width - .5, y = (e.clientY - r.top) / r.height - .5;
      auth.style.transform = `rotateY(${x * 4}deg) rotateX(${-y * 4}deg)`;
    });
    auth.addEventListener('pointerleave', () => (auth.style.transform = ''));
  }

  const $ = (q, r = document) => r.querySelector(q), $$ = (q, r = document) => [...r.querySelectorAll(q)];
  const esc = (s) => String(s).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
  const months = ['января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];
  const dayKey = (ts) => { const d = new Date(ts * 1000); return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); };
  const dayLabel = (ts) => { const k = dayKey(ts), now = Date.now() / 1000; return k === dayKey(now) ? 'Сегодня' : k === dayKey(now - 86400) ? 'Вчера' : new Date(ts * 1000).getDate() + ' ' + months[new Date(ts * 1000).getMonth()]; };

  // list: search + filter chips
  const search = $('[data-search]'), none = $('[data-none]');
  let filter = 'all';
  const applyList = () => {
    const q = (search ? search.value : '').trim().toLowerCase();
    let shown = 0;
    $$('.cx-tk').forEach((a) => { const ok = (filter === 'all' || a.dataset.st === filter) && (!q || a.dataset.q.includes(q)); a.hidden = !ok; shown += ok; });
    if (none) none.hidden = shown > 0;
  };
  search && search.addEventListener('input', applyList);
  $$('[data-filter]').forEach((b) => b.addEventListener('click', () => { $$('[data-filter]').forEach((x) => x.classList.toggle('is-on', x === b)); filter = b.dataset.filter; applyList(); }));

  // mobile master–detail: back goes to the list without a reload
  const back = $('[data-back]');
  back && back.addEventListener('click', (e) => {
    if (matchMedia('(max-width: 860px)').matches) { e.preventDefault(); const go = () => (document.body.dataset.view = 'list'); document.startViewTransition ? document.startViewTransition(go) : go(); }
  });

  const flash = $('[data-flash]');
  flash && setTimeout(() => flash.remove(), 5200);
  const toast = (t) => { const d = document.createElement('div'); d.className = 'cx-flash'; d.setAttribute('role', 'status'); d.textContent = t; document.body.append(d); setTimeout(() => d.remove(), 5200); };

  const thread = $('[data-thread]');
  const end = thread && $('#end', thread);
  const lastId = () => { const l = thread ? $$('[data-id]', thread).filter((x) => +x.dataset.id > 0).pop() : null; return l ? +l.dataset.id : 0; };
  const nearBottom = () => thread.scrollHeight - thread.scrollTop - thread.clientHeight < 140;
  const toBottom = (smooth) => thread && thread.scrollTo({ top: thread.scrollHeight, behavior: smooth && !matchMedia('(prefers-reduced-motion: reduce)').matches ? 'smooth' : 'auto' });
  const bubble = (m) => {
    const d = document.createElement('div');
    d.className = 'cx-msg' + (m.me ? ' cx-msg--me' : ''); d.dataset.id = m.id;
    const ava = m.me ? '' : m.avatar ? `<img class="cx-msg__ava" src="${esc(m.avatar)}" alt="" width="32" height="32">` : '<span class="cx-msg__ava cx-msg__ava--ai" aria-hidden="true">✦</span>';
    d.innerHTML = ava + `<div class="cx-msg__b">${m.name ? `<small>${esc(m.name)}</small>` : ''}<p>${esc(m.text).replace(/\n/g, '<br>')}</p><time>${esc(m.time)}${m.me ? ' <i class="cx-tick">✓✓</i>' : ''}</time></div>`;
    return d;
  };
  const insert = (m) => {
    if (m.id > 0 && $(`[data-id="${m.id}"]`, thread)) return;
    const days = $$('[data-day]', thread), k = dayKey(m.ts || Date.now() / 1000);
    if (!days.length || days[days.length - 1].dataset.day !== k) {
      const s = document.createElement('div'); s.className = 'cx-day'; s.dataset.day = k; s.innerHTML = `<span>${dayLabel(m.ts || Date.now() / 1000)}</span>`;
      thread.insertBefore(s, $('[data-done]', thread) || end);
    }
    const b = bubble(m);
    thread.insertBefore(b, $('[data-done]', thread) || end);
    return b;
  };
  if (thread) {
    toBottom(false);
    const url = thread.dataset.updates;
    let delay = 3000, timer;
    const poll = async () => {
      clearTimeout(timer);
      if (!document.hidden && url) {
        const j = await fetch(url + '&after=' + lastId(), { cache: 'no-store' }).then((r) => r.json()).catch(() => null);
        if (j && j.messages && j.messages.length) {
          const stick = nearBottom();
          j.messages.forEach(insert); delay = 3000;
          stick && toBottom(true);
        } else delay = Math.min(delay * 1.4, 15000);
        const pill = $('[data-status]');
        if (j && pill && j.status) { const map = { open: ['Открыт', 'open'], pending: ['Ждём вас', 'pending'], closed: ['Решён', 'closed'] }[j.status]; if (map && pill.textContent !== map[0]) { pill.textContent = map[0]; pill.className = 'cx-pill cx-pill--' + map[1]; if (j.status === 'closed' && !$('[data-done]')) location.reload(); } }
      }
      timer = setTimeout(poll, delay);
    };
    timer = setTimeout(poll, delay);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) { delay = 3000; poll(); } });
  }

  // composer: Enter sends (Shift+Enter — new line), AJAX with optimistic bubble
  const form = $('[data-composer]');
  if (form) {
    const ta = $('textarea', form), send = $('[data-send]', form), count = $('[data-count]', form);
    const touch = matchMedia('(hover: none)').matches;
    const fit = () => { ta.style.height = 'auto'; ta.style.height = Math.min(ta.scrollHeight, 180) + 'px'; };
    const sync = () => { const n = ta.value.length; send.disabled = !ta.value.trim(); count.hidden = n < 3500; count.textContent = n + ' / 4000'; };
    ta.addEventListener('input', () => { fit(); sync(); });
    ta.addEventListener('keydown', (e) => { if (e.key === 'Enter' && !e.shiftKey && !e.isComposing && (!touch || e.ctrlKey || e.metaKey)) { e.preventDefault(); form.requestSubmit(); } });
    sync();
    const draftKey = 'relay.draft.' + (($('[name=ticket]', form) || {}).value || 'new');
    try { const d = localStorage.getItem(draftKey); if (d && !ta.value) { ta.value = d; fit(); sync(); } } catch (_) {}
    ta.addEventListener('input', () => { try { ta.value ? localStorage.setItem(draftKey, ta.value) : localStorage.removeItem(draftKey); } catch (_) {} });
    if (!touch && !$('.cx-cats', form)) ta.focus({ preventScroll: true });
    let busy = false;
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      const text = ta.value.trim();
      if (!text || busy) return;
      const consent = $('[name=consent]', form);
      if (consent && !consent.checked) { consent.focus(); toast('Отметьте согласие на обработку данных'); return; }
      busy = true; send.disabled = true; send.classList.remove('is-fly'); void send.offsetWidth; send.classList.add('is-fly');
      const fd = new FormData(form); fd.set('text', text); fd.set('after', lastId());
      const now = new Date();
      let ghost = null;
      if (thread && !$('.cx-hello', thread)) {
        ghost = insert({ id: 0, me: true, text, time: String(now.getHours()).padStart(2, '0') + ':' + String(now.getMinutes()).padStart(2, '0'), ts: now / 1000 });
        ghost.classList.add('is-sending'); toBottom(true);
      }
      ta.value = ''; fit();
      try {
        const r = await fetch(form.action, { method: 'POST', body: fd, headers: { 'X-Requested-With': 'fetch', Accept: 'application/json' } });
        const j = await r.json().catch(() => ({}));
        if (!r.ok || !j.ok) throw new Error(j.error || 'Не удалось отправить');
        try { localStorage.removeItem(draftKey); } catch (_) {}
        if (j.created || $('[data-done]') || !ghost) { location.href = j.url + '#end'; return; }
        ghost.remove();
        (j.messages || []).forEach(insert); toBottom(true);
        const pill = $('[data-status]'); if (pill) { pill.textContent = 'Открыт'; pill.className = 'cx-pill cx-pill--open'; }
      } catch (err) {
        ghost ? (ghost.classList.replace('is-sending', 'is-failed'), $('.cx-tick', ghost).textContent = '!') : null;
        ta.value = text; fit(); toast(err.message);
      } finally { busy = false; sync(); }
    });
  }

  // rating stars on a solved request
  const stars = $('[data-rate]');
  stars && $$('button', stars).forEach((b) => b.addEventListener('click', async () => {
    const score = +b.dataset.score, fd = new FormData();
    fd.set('_csrf', ($('[name=_csrf]') || {}).value || ''); fd.set('ticket', stars.dataset.ticket); fd.set('score', score);
    stars.classList.add('is-done');
    $$('button', stars).forEach((x) => x.classList.toggle('is-on', +x.dataset.score <= score));
    const r = await fetch(stars.dataset.rate, { method: 'POST', body: fd, headers: { 'X-Requested-With': 'fetch' } }).then((x) => x.json()).catch(() => ({}));
    const p = stars.previousElementSibling;
    if (p) p.textContent = r.ok ? (score >= 4 ? 'Спасибо! Рады, что помогли.' : 'Спасибо, учтём и станем лучше.') : 'Оценка уже сохранена.';
  }));
})();
document.addEventListener('submit', (e) => { const b = e.submitter; if (b?.dataset.confirm && !confirm(b.dataset.confirm)) e.preventDefault(); });
