// Relay landing: scroll reveals, counters, the live inbox demo and the web chat widget.
(() => {
  'use strict';
  const reduceMotion = matchMedia('(prefers-reduced-motion: reduce)').matches;
  const $ = (s, root = document) => root.querySelector(s);
  const $$ = (s, root = document) => [...root.querySelectorAll(s)];

  // Sticky nav background
  const nav = $('[data-nav]');
  const onScroll = () => nav.classList.toggle('is-stuck', scrollY > 12);
  addEventListener('scroll', onScroll, { passive: true });
  onScroll();

  // Reveal on scroll, with a small stagger inside each section
  const io = new IntersectionObserver((entries) => {
    for (const entry of entries) {
      if (!entry.isIntersecting) continue;
      entry.target.classList.add('is-in');
      io.unobserve(entry.target);
      const counter = $('[data-count]', entry.target);
      if (counter) countUp(counter);
    }
  }, { rootMargin: '0px 0px -8% 0px', threshold: 0.12 });
  for (const section of $$('section, .hero__copy')) {
    $$(':scope > .reveal, :scope .reveal', section).forEach((el, i) => {
      if (!el.style.getPropertyValue('--d')) el.style.setProperty('--d', `${Math.min(i, 6) * 0.07}s`);
    });
  }
  $$('.reveal').forEach((el) => io.observe(el));

  function countUp(el) {
    const target = Number(el.dataset.count) || 0;
    if (reduceMotion || target < 10) { el.textContent = target.toLocaleString('ru-RU'); return; }
    const start = performance.now();
    const step = (now) => {
      const p = Math.min(1, (now - start) / 1400);
      el.textContent = Math.round(target * (1 - Math.pow(1 - p, 3))).toLocaleString('ru-RU');
      if (p < 1) requestAnimationFrame(step);
    };
    requestAnimationFrame(step);
  }

  // Cursor-following highlight on feature cards (one rAF per frame at most)
  let raf = 0;
  document.addEventListener('pointermove', (e) => {
    const card = e.target.closest?.('.card');
    if (!card || raf) return;
    raf = requestAnimationFrame(() => {
      const r = card.getBoundingClientRect();
      card.style.setProperty('--mx', `${e.clientX - r.left}px`);
      card.style.setProperty('--my', `${e.clientY - r.top}px`);
      raf = 0;
    });
  }, { passive: true });

  // Live inbox demo: tickets arrive from three channels, get picked up and solved
  const list = $('[data-demo]');
  if (list) {
    const feed = [
      ['tg', 'Анна', 'Не приходит код подтверждения'],
      ['vk', 'Игорь', 'Как поменять тариф?'],
      ['web', 'Гость сайта', 'Оплатил, но заказ не вижу'],
      ['tg', 'Максим', 'Бот не отвечает в группе'],
      ['vk', 'Ольга', 'Хочу вернуть деньги'],
      ['web', 'Дмитрий', 'Есть ли API для интеграции?'],
      ['tg', 'Катя', 'Спасибо, всё заработало!'],
    ];
    const tags = ['новый', 'в работе', 'решён'];
    let n = 0;
    const visible = () => list.getBoundingClientRect().bottom > 0 && list.getBoundingClientRect().top < innerHeight;
    const tick = () => {
      if (document.hidden || !visible()) return;
      const [ch, name, text] = feed[n % feed.length];
      const li = document.createElement('li');
      li.className = 'item is-new';
      li.innerHTML = `<span class="item__ava" data-ch="${ch}">${name[0]}</span>
        <span class="item__text"><b>${name}</b><span>${text}</span></span>
        <span class="item__tag">${tags[0]}</span>`;
      list.prepend(li);
      const tag = $('.item__tag', li);
      setTimeout(() => { li.classList.remove('is-new'); tag.innerHTML = `<span class="typing"><i></i><i></i><i></i></span> ${tags[1]}`; }, 1200);
      setTimeout(() => { tag.textContent = tags[2]; tag.classList.add('is-done'); }, 3000);
      const items = $$('.item', list);
      if (items.length > 5) {
        const last = items[items.length - 1];
        last.classList.add('is-out');
        setTimeout(() => last.remove(), 500);
      }
      n++;
    };
    for (let i = 0; i < 3; i++) tick();
    if (!reduceMotion) setInterval(tick, 2200);
  }

  // Web chat widget
  const chat = $('[data-chat]');
  const body = $('[data-chat-body]');
  const form = $('[data-chat-form]');
  const nameInput = $('[data-chat-name]');
  let lastId = 0;
  let pollTimer = 0;
  const seen = new Set();

  const bubble = (cls, text, meta) => {
    const div = document.createElement('div');
    div.className = `msg msg--${cls}`;
    div.textContent = text;
    if (meta) {
      const small = document.createElement('small');
      small.textContent = meta;
      div.append(small);
    }
    body.append(div);
    body.scrollTop = body.scrollHeight;
  };
  const render = (messages) => {
    for (const m of messages) {
      if (seen.has(m.id)) continue;
      seen.add(m.id);
      lastId = Math.max(lastId, m.id);
      bubble(m.from === 'me' ? 'me' : 'support', m.text, [m.name, m.time].filter(Boolean).join(' · '));
    }
  };
  const poll = async () => {
    try {
      const res = await fetch(`${window.RELAY.api}?after=${lastId}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
      if (res.ok) render((await res.json()).messages || []);
    } catch { /* offline: try again later */ }
    pollTimer = setTimeout(poll, document.hidden ? 15000 : 4000);
  };
  const open = () => {
    chat.hidden = false;
    $('textarea', form).focus();
    if (!pollTimer) poll();
  };
  $$('[data-chat-open]').forEach((b) => b.addEventListener('click', open));
  $('[data-chat-close]').addEventListener('click', () => { chat.hidden = true; });
  addEventListener('keydown', (e) => { if (e.key === 'Escape') chat.hidden = true; });

  nameInput.value = localStorage.getItem('relay:name') || '';
  if (nameInput.value) nameInput.hidden = true;

  const textarea = $('textarea', form);
  textarea.addEventListener('input', () => { textarea.style.height = 'auto'; textarea.style.height = `${Math.min(textarea.scrollHeight, 120)}px`; });
  textarea.addEventListener('keydown', (e) => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); form.requestSubmit(); } });

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const text = textarea.value.trim();
    if (!text) return;
    const name = nameInput.value.trim();
    if (name) { localStorage.setItem('relay:name', name); nameInput.hidden = true; }
    textarea.value = '';
    textarea.style.height = 'auto';
    const button = $('button', form);
    button.disabled = true;
    try {
      const res = await fetch(window.RELAY.api, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({ text, name, lang: document.documentElement.lang }),
      });
      const data = await res.json();
      if (!res.ok) { bubble('note', data.error || 'Не удалось отправить'); textarea.value = text; return; }
      render(data.messages || []);
      (data.notes || []).forEach((note) => bubble('note', note.replace(/<[^>]+>/g, '')));
    } catch {
      bubble('note', 'Нет соединения. Попробуйте ещё раз.');
      textarea.value = text;
    } finally {
      button.disabled = false;
    }
  });
})();
