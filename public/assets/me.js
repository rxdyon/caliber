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

  const thread = document.querySelector('[data-thread]');
  if (thread) {
    thread.scrollTop = thread.scrollHeight;
    const url = thread.dataset.updates;
    const esc = (s) => s.replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
    if (url) setInterval(async () => {
      if (document.hidden) return;
      const last = [...thread.querySelectorAll('[data-id]')].pop();
      const j = await fetch(url + '&after=' + (last ? last.dataset.id : 0)).then((r) => r.json()).catch(() => null);
      if (!j || !j.messages || !j.messages.length) return;
      const end = thread.querySelector('#end');
      for (const m of j.messages) {
        const d = document.createElement('div');
        d.className = 'msg' + (m.me ? ' msg--me' : ''); d.dataset.id = m.id;
        d.innerHTML = (!m.me && m.avatar ? `<img class="msg__ava" src="${esc(m.avatar)}" alt="" width="30" height="30">` : '') +
          `<div class="msg__b">${m.name ? `<small>${esc(m.name)}</small>` : ''}${esc(m.text).replace(/\n/g, '<br>')}<time>${esc(m.time)}</time></div>`;
        thread.insertBefore(d, end);
      }
      thread.scrollTop = thread.scrollHeight;
    }, 4000);
  }
  document.querySelectorAll('[data-grow]').forEach((t) => {
    const fit = () => { t.style.height = 'auto'; t.style.height = Math.min(t.scrollHeight, 180) + 'px'; };
    t.addEventListener('input', fit);
    t.addEventListener('keydown', (e) => { if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) t.form.requestSubmit(); });
  });
})();
