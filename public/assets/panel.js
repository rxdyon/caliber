// Relay panel: toasts, live ticket thread, AJAX replies, macros and AI drafts. No dependencies.
(() => {
  'use strict';
  const csrf = document.querySelector('meta[name="csrf"]')?.content || '';
  const $ = (s, root = document) => root.querySelector(s);

  const toast = (text) => {
    let el = $('[data-toast]');
    if (!el) { el = document.createElement('div'); el.className = 'toast'; el.setAttribute('role', 'status'); el.dataset.toast = ''; document.body.append(el); }
    el.textContent = text; el.classList.remove('is-out');
    clearTimeout(el._timer);
    el._timer = setTimeout(() => el.classList.add('is-out'), 4200);
  };
  const existing = $('[data-toast]');
  if (existing) existing._timer = setTimeout(() => existing.classList.add('is-out'), 4200);

  document.addEventListener('click', (event) => {
    const confirmBtn = event.target.closest('[data-confirm]');
    if (confirmBtn && !confirm(confirmBtn.dataset.confirm)) { event.preventDefault(); return; }
    const copyBtn = event.target.closest('[data-copy]');
    if (copyBtn) {
      const input = copyBtn.previousElementSibling;
      navigator.clipboard?.writeText(input.value).then(() => toast('Скопировано'), () => { input.select(); document.execCommand('copy'); });
    }
  });
  document.querySelectorAll('[data-autosubmit]').forEach((form) => form.addEventListener('change', () => form.submit()));

  document.querySelectorAll('[data-filter]').forEach((input) => input.addEventListener('input', () => {
    const q = input.value.trim().toLowerCase().replace(/^!/, '');
    document.querySelectorAll(input.dataset.filter).forEach((el) => { el.hidden = q && !el.dataset.q.includes(q); });
    document.querySelectorAll('.mgroup').forEach((g) => { g.hidden = !g.querySelector('.mcard:not([hidden])'); });
  }));

  document.querySelectorAll('[data-ai-test]').forEach((aiBtn) => aiBtn.addEventListener('click', async () => {
    let out = aiBtn.parentElement.querySelector('output');
    if (!out) { out = document.createElement('output'); aiBtn.after(out); }
    aiBtn.disabled = true; out.textContent = 'Проверяю…'; out.className = 'small muted';
    try {
      const res = await fetch(aiBtn.dataset.aiTest, { method: 'POST', headers: { Accept: 'application/json', 'X-CSRF-Token': csrf } });
      const data = await res.json();
      out.textContent = data.text; out.className = `small ${data.ok ? 'ok' : 'warn'}`;
    } catch { out.textContent = 'Нет ответа от сервера'; } finally { aiBtn.disabled = false; }
  }));
  const voiceBtn = $('[data-voice-test]');
  voiceBtn?.addEventListener('click', async () => {
    const player = $('[data-voice-out]'); const msg = $('[data-voice-msg]');
    voiceBtn.disabled = true; msg.textContent = 'Синтезирую голос…';
    try {
      const t = performance.now();
      const res = await fetch(voiceBtn.dataset.voiceTest, { method: 'POST', headers: { 'X-CSRF-Token': csrf } });
      if (!res.ok) { const data = await res.json().catch(() => ({})); throw new Error(data.error || String(res.status)); }
      player.src = URL.createObjectURL(await res.blob()); player.hidden = false; player.play().catch(() => {});
      msg.textContent = `готово за ${Math.round(performance.now() - t)} мс · ${res.headers.get("X-Voice-Engine") || ""}`;
    } catch (e) { msg.textContent = e.message; } finally { voiceBtn.disabled = false; }
  });

  const thread = $('[data-thread]');
  if (!thread) return;

  const scrollDown = (smooth) => thread.scrollTo({ top: thread.scrollHeight, behavior: smooth ? 'smooth' : 'auto' });
  scrollDown(false);

  let last = Number(thread.dataset.last) || 0;
  let polling = false;
  const poll = async () => {
    if (polling || document.hidden) return;
    polling = true;
    try {
      const res = await fetch(`${thread.dataset.poll}?after=${last}`, { headers: { Accept: 'application/json' } });
      if (!res.ok) return;
      const data = await res.json();
      const nearBottom = thread.scrollHeight - thread.scrollTop - thread.clientHeight < 120;
      for (const m of data.messages) {
        if (m.id <= last) continue;
        thread.insertAdjacentHTML('beforeend', m.html);
        last = m.id;
      }
      if (data.messages.length && nearBottom) scrollDown(true);
      const badge = $('[data-open-count]');
      if (badge && data.counts) badge.textContent = data.counts.open || '';
      const status = $('[data-status]');
      const labels = { open: 'Открыт', pending: 'Ждёт клиента', closed: 'Закрыт' };
      if (status && labels[data.status]) { status.textContent = labels[data.status]; status.className = `status status--${data.status}`; }
    } catch { /* network hiccup: next tick retries */ } finally { polling = false; }
  };
  setInterval(poll, 4000);
  document.addEventListener('visibilitychange', poll);

  const form = $('[data-composer]');
  const textarea = $('[data-reply]', form);
  const internal = $('[data-internal]', form);
  internal?.addEventListener('change', () => form.classList.toggle('is-note', internal.checked));
  textarea.addEventListener('keydown', (event) => {
    // Enter sends, Shift+Enter is a new line (as in messengers); IME composition is left alone
    if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) { event.preventDefault(); form.requestSubmit(); }
  });

  form.addEventListener('submit', async (event) => {
    if (event.submitter?.name === 'close') return; // full reload so the status and buttons update
    event.preventDefault();
    if (!textarea.value.trim()) return;
    const body = new FormData(form);
    const button = event.submitter;
    button && (button.disabled = true);
    try {
      const res = await fetch(form.action, { method: 'POST', body, headers: { Accept: 'application/json', 'X-CSRF-Token': csrf } });
      if (!res.ok) throw new Error(String(res.status));
      textarea.value = '';
      if (macroId) macroId.value = '';
      await poll();
      scrollDown(true);
    } catch { toast('Не удалось отправить. Обновите страницу.'); } finally { button && (button.disabled = false); textarea.focus(); }
  });

  const macroId = $('[data-macro-id]', form);
  const drawer = $('[data-macros]');
  if (drawer) {
    const preview = $('[data-macro-preview]', drawer);
    const search = $('[data-macro-search]', drawer);
    const items = [...drawer.querySelectorAll('[data-macro-pick]')];
    const open = () => { drawer.hidden = false; requestAnimationFrame(() => drawer.classList.add('is-open')); search?.focus(); };
    const close = () => { drawer.classList.remove('is-open'); setTimeout(() => { drawer.hidden = true; }, 220); };
    const pick = (id) => {
      const tpl = document.querySelector(`template[data-macro-tpl="${id}"]`);
      if (!tpl) return;
      items.forEach((b) => b.classList.toggle('is-active', b.dataset.macroPick === id));
      preview.replaceChildren(tpl.content.cloneNode(true));
    };
    $('[data-macros-open]')?.addEventListener('click', open);
    drawer.addEventListener('click', (event) => {
      if (event.target === drawer || event.target.closest('[data-macros-close]')) return close();
      const item = event.target.closest('[data-macro-pick]');
      if (item) return pick(item.dataset.macroPick);
      const insert = event.target.closest('[data-macro-insert]');
      if (insert) {
        const raw = $('[data-raw]', preview)?.value || '';
        textarea.value = textarea.value.trim() ? `${textarea.value.trimEnd()}\n\n${raw}` : raw;
        macroId.value = insert.dataset.macroInsert;
        close(); textarea.focus();
      }
    });
    search?.addEventListener('input', () => {
      const q = search.value.trim().toLowerCase().replace(/^!/, '');
      let first = null;
      items.forEach((b) => { const hit = !q || b.dataset.q.includes(q); b.hidden = !hit; if (hit && !first) first = b; });
      drawer.querySelectorAll('.mlist__group').forEach((g) => { g.hidden = !g.querySelector('[data-macro-pick]:not([hidden])'); });
      if (first && q) pick(first.dataset.macroPick);
    });
    search?.addEventListener('keydown', (event) => { if (event.key === 'Enter') { event.preventDefault(); const f = items.find((b) => !b.hidden); f && pick(f.dataset.macroPick); } });
    document.addEventListener('keydown', (event) => {
      if (event.key === 'Escape' && !drawer.hidden) close();
      if (event.key === '/' && event.altKey) { event.preventDefault(); open(); }
    });
  }

  const draftBtn = $('[data-draft]');
  draftBtn?.addEventListener('click', async () => {
    draftBtn.disabled = true;
    const label = draftBtn.textContent;
    draftBtn.textContent = 'Думаю…';
    try {
      const res = await fetch(draftBtn.dataset.draft, { method: 'POST', headers: { Accept: 'application/json', 'X-CSRF-Token': csrf } });
      const data = await res.json();
      if (data.draft) { textarea.value = data.draft; textarea.focus(); } else toast(data.error || 'ИИ недоступен');
    } catch { toast('ИИ недоступен'); } finally { draftBtn.disabled = false; draftBtn.textContent = label; }
  });
})();

// 2.1: theme toggle with a view transition, scenario editor live preview.
(() => {
  const btn = document.querySelector('[data-theme-toggle]');
  btn && btn.addEventListener('click', () => {
    const next = document.documentElement.dataset.theme === 'light' ? 'dark' : 'light';
    const apply = () => { document.documentElement.dataset.theme = next; localStorage.setItem('relay-theme', next); };
    document.startViewTransition ? document.startViewTransition(apply) : apply();
  });

  const form = document.querySelector('[data-flow-form]');
  if (!form) return;
  const show = () => {
    const kind = (form.querySelector('[data-kind]:checked') || { value: 'menu' }).value;
    form.querySelectorAll('[data-show]').forEach((el) => {
      const on = el.dataset.show === kind;
      el.hidden = !on;
      el.querySelectorAll('input, select').forEach((i) => (i.disabled = !on));
    });
    const label = form.querySelector('[data-body-label]');
    if (label) label.textContent = { ticket: 'Подсказка перед вопросом', answer: 'Готовый ответ', menu: 'Текст экрана', ai: 'Подпись', link: 'Подпись', action: 'Подпись' }[kind] || 'Текст';
  };
  form.addEventListener('change', show);
  show();
  const t = form.querySelector('[data-preview-title]'), b = form.querySelector('[data-preview-body]');
  const pt = document.querySelector('[data-pv-title]'), pb = document.querySelector('[data-pv-body]');
  const emoji = form.querySelector('[name="emoji"]');
  const esc = (s) => s.replace(/[&<>]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;' }[c]));
  const safe = (s) => esc(s).replace(/&lt;(\/?)(b|i|u|s|code)&gt;/g, '<$1$2>');
  const sync = () => { if (pt) pt.textContent = ((emoji && emoji.value) ? emoji.value + ' ' : '') + t.value; if (pb) pb.innerHTML = safe(b.value); };
  [t, b, emoji].forEach((el) => el && el.addEventListener('input', sync));
})();
