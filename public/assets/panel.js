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
    if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) { event.preventDefault(); form.requestSubmit(); }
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
      await poll();
      scrollDown(true);
    } catch { toast('Не удалось отправить. Обновите страницу.'); } finally { button && (button.disabled = false); textarea.focus(); }
  });

  $('[data-macro]')?.addEventListener('change', (event) => {
    const value = event.target.value;
    if (!value) return;
    textarea.value = textarea.value ? `${textarea.value.trimEnd()}\n${value}` : value;
    event.target.value = '';
    textarea.focus();
  });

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
