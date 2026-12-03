// Relay landing: WebGL liquid-glass hero, kinetic type, magnetic buttons, 3D tilt, sticky story and the web chat.
(() => {
  'use strict';
  const reduce = matchMedia('(prefers-reduced-motion: reduce)').matches;
  const fine = matchMedia('(pointer: fine)').matches;
  const $ = (s, r = document) => r.querySelector(s);
  const $$ = (s, r = document) => [...r.querySelectorAll(s)];

  // ── nav ──
  const nav = $('[data-nav]');
  const onScroll = () => nav && nav.classList.toggle('is-stuck', scrollY > 12);
  addEventListener('scroll', onScroll, { passive: true });
  onScroll();

  // ── kinetic headline: split into letters, each rises with a 3D flip ──
  const kinetic = $('[data-kinetic]');
  if (kinetic) {
    let i = 0;
    const split = (node) => {
      for (const child of [...node.childNodes]) {
        if (child.nodeType === 3) {
          const frag = document.createDocumentFragment();
          for (const word of child.textContent.split(/(\s+)/)) {
            if (!word) continue;
            if (/^\s+$/.test(word)) { frag.append(' '); continue; }
            const w = document.createElement('span');
            w.style.whiteSpace = 'nowrap';
            w.style.display = 'inline-block';
            for (const ch of word) {
              const s = document.createElement('span');
              s.className = 'ch';
              s.style.setProperty('--i', i++);
              s.textContent = ch;
              s.setAttribute('aria-hidden', 'true');
              w.append(s);
            }
            frag.append(w);
          }
          child.replaceWith(frag);
        } else if (child.nodeType === 1) split(child);
      }
    };
    split(kinetic);
    $$('[data-rise]').forEach((el, k) => el.style.setProperty('--d', `${0.55 + k * 0.1}s`));
  }

  // ── reveal + counters ──
  const io = new IntersectionObserver((entries) => {
    for (const en of entries) {
      if (!en.isIntersecting) continue;
      en.target.classList.add('is-in');
      io.unobserve(en.target);
      const c = $('[data-count]', en.target) || (en.target.matches('[data-count]') ? en.target : null);
      if (c) countUp(c);
    }
  }, { rootMargin: '0px 0px -8% 0px', threshold: 0.12 });
  for (const sec of $$('section')) {
    $$('.reveal', sec).forEach((el, k) => { if (!el.style.getPropertyValue('--d')) el.style.setProperty('--d', `${Math.min(k, 6) * 0.07}s`); });
  }
  $$('.reveal').forEach((el) => io.observe(el));
  function countUp(el) {
    const target = Number(el.dataset.count) || 0;
    if (reduce || target < 10) { el.textContent = target.toLocaleString('ru-RU'); return; }
    const t0 = performance.now();
    const step = (now) => {
      const p = Math.min(1, (now - t0) / 1600);
      el.textContent = Math.round(target * (1 - Math.pow(1 - p, 4))).toLocaleString('ru-RU');
      if (p < 1) requestAnimationFrame(step);
    };
    requestAnimationFrame(step);
  }

  // ── magnetic buttons & 3D tilt with glare (pointer devices only) ──
  if (fine && !reduce) {
    for (const b of $$('[data-magnetic]')) {
      b.addEventListener('pointermove', (e) => {
        const r = b.getBoundingClientRect();
        b.style.transform = `translate(${(e.clientX - r.left - r.width / 2) * 0.22}px, ${(e.clientY - r.top - r.height / 2) * 0.3}px)`;
      });
      b.addEventListener('pointerleave', () => { b.style.transform = ''; });
    }
    for (const c of $$('[data-tilt]')) {
      let raf = 0;
      c.addEventListener('pointermove', (e) => {
        if (raf) return;
        raf = requestAnimationFrame(() => {
          raf = 0;
          const r = c.getBoundingClientRect();
          const x = (e.clientX - r.left) / r.width, y = (e.clientY - r.top) / r.height;
          c.style.setProperty('--mx', `${x * 100}%`);
          c.style.setProperty('--my', `${y * 100}%`);
          c.style.setProperty('--ty', `${(x - 0.5) * 8}deg`);
          c.style.setProperty('--tx', `${(0.5 - y) * 8}deg`);
        });
      });
      c.addEventListener('pointerleave', () => { c.style.setProperty('--tx', '0deg'); c.style.setProperty('--ty', '0deg'); });
    }
  }

  // ── sticky story: the stack shows the card for the step in view ──
  const stack = $('[data-stack]');
  if (stack) {
    const cards = $$('.sc', stack);
    const steps = $$('[data-step]');
    const show = (n) => {
      steps.forEach((s, k) => s.classList.toggle('is-active', k === n));
      cards.forEach((c, k) => {
        const d = k - n; // <0 already passed, 0 active, >0 upcoming
        const set = (p, v) => c.style.setProperty(p, v);
        if (d === 0) { set('--z', 60); set('--y', 0); set('--r', 0); set('--o', 1); set('--b', 0); set('--edge', 1); c.style.zIndex = 3; }
        else if (d > 0) { set('--z', -80 * d); set('--y', -34 * d); set('--r', 0); set('--o', d > 1 ? 0.35 : 0.7); set('--b', d * 1.5); set('--edge', 0); c.style.zIndex = 3 - d; }
        else { set('--z', 120); set('--y', 260); set('--r', -24); set('--o', 0); set('--b', 4); set('--edge', 0); c.style.zIndex = 4; }
      });
      stack.style.setProperty('--ry', `${-14 + n * 10}deg`);
      stack.style.setProperty('--rx', `${8 - n * 3}deg`);
    };
    show(0);
    const sio = new IntersectionObserver((entries) => {
      for (const en of entries) if (en.isIntersecting) show(Number(en.target.dataset.step));
    }, { rootMargin: '-45% 0px -45% 0px' });
    steps.forEach((s) => sio.observe(s));
  }

  // ── WebGL hero: raymarched iridescent liquid orb (falls back to CSS blobs) ──
  const canvas = $('[data-gl]');
  if (canvas && !reduce) startGL(canvas);

  function startGL(cv) {
    const gl = cv.getContext('webgl', { antialias: false, alpha: true, powerPreference: 'high-performance', premultipliedAlpha: false });
    if (!gl) return;
    const vs = 'attribute vec2 p;void main(){gl_Position=vec4(p,0.,1.);}';
    const fs = `precision highp float;
uniform vec2 R;uniform float T;uniform vec2 M;
mat2 rot(float a){float c=cos(a),s=sin(a);return mat2(c,-s,s,c);}
float smin(float a,float b,float k){float h=clamp(.5+.5*(b-a)/k,0.,1.);return mix(b,a,h)-k*h*(1.-h);}
float map(vec3 p){
  p.xz*=rot(T*.18+M.x*.8);p.xy*=rot(.35+M.y*.5);
  vec3 q=p;q.xz*=rot(q.y*.9+T*.4);
  float tor=length(vec2(length(q.xz)-1.05,q.y))-.36;
  float s1=length(p-vec3(sin(T*.7)*1.1,cos(T*.5)*.5,cos(T*.6)*.6))-.48;
  float s2=length(p+vec3(cos(T*.45)*.9,sin(T*.8)*.55,sin(T*.35)*.7))-.38;
  float d=smin(tor,smin(s1,s2,.5),.55);
  d+=.035*sin(5.*p.x+T)*sin(5.*p.y+T*1.3)*sin(5.*p.z+T*.7);
  return d;}
vec3 nrm(vec3 p){vec2 e=vec2(.0015,0.);return normalize(vec3(map(p+e.xyy)-map(p-e.xyy),map(p+e.yxy)-map(p-e.yxy),map(p+e.yyx)-map(p-e.yyx)));}
vec3 pal(float t){vec3 a=vec3(.13,.63,.22),b=vec3(.26,.89,.71),c=vec3(.18,.78,.91),d=vec3(.48,.38,1.);t=fract(t);
  return t<.33?mix(a,b,t*3.):t<.66?mix(b,c,(t-.33)*3.):mix(c,d,(t-.66)*3.);}
void main(){
  vec2 uv=(gl_FragCoord.xy-.5*R)/min(R.x,R.y);
  vec3 ro=vec3(0.,0.,4.2),rd=normalize(vec3(uv,-1.55));
  float t=0.,d;bool hit=false;
  for(int i=0;i<72;i++){d=map(ro+rd*t);if(d<.0015){hit=true;break;}t+=d*.9;if(t>9.)break;}
  vec3 col=vec3(0.);float a=0.;
  if(hit){
    vec3 p=ro+rd*t,n=nrm(p),v=-rd;
    float fr=pow(1.-max(dot(n,v),0.),2.2);
    vec3 r=reflect(rd,n);
    vec3 irid=pal(dot(n,v)*.9+r.y*.35+T*.05);
    vec3 env=mix(vec3(.02,.03,.05),irid,smoothstep(-.4,.9,r.y));
    float spec=pow(max(dot(r,normalize(vec3(.6,.8,.5))),0.),48.);
    float rim=pow(fr,1.3);
    col=env*.55+irid*rim*1.1+spec*vec3(1.)+pal(p.y*.3+T*.03)*.12;
    a=1.;
  }
  float glow=exp(-3.2*length(uv-vec2(0.,.02)));
  col+=pal(T*.02+uv.x*.3)*glow*.16;
  a=max(a,glow*.6);
  gl_FragColor=vec4(col,a);
}`;
    const sh = (type, src) => { const s = gl.createShader(type); gl.shaderSource(s, src); gl.compileShader(s); return gl.getShaderParameter(s, gl.COMPILE_STATUS) ? s : null; };
    const v = sh(gl.VERTEX_SHADER, vs), f = sh(gl.FRAGMENT_SHADER, fs);
    if (!v || !f) return;
    const pr = gl.createProgram();
    gl.attachShader(pr, v); gl.attachShader(pr, f); gl.linkProgram(pr);
    if (!gl.getProgramParameter(pr, gl.LINK_STATUS)) return;
    gl.useProgram(pr);
    const buf = gl.createBuffer();
    gl.bindBuffer(gl.ARRAY_BUFFER, buf);
    gl.bufferData(gl.ARRAY_BUFFER, new Float32Array([-1, -1, 3, -1, -1, 3]), gl.STATIC_DRAW);
    const loc = gl.getAttribLocation(pr, 'p');
    gl.enableVertexAttribArray(loc);
    gl.vertexAttribPointer(loc, 2, gl.FLOAT, false, 0, 0);
    const uR = gl.getUniformLocation(pr, 'R'), uT = gl.getUniformLocation(pr, 'T'), uM = gl.getUniformLocation(pr, 'M');
    // Render at reduced resolution: the orb is soft, so 0.55–0.75 scale looks identical and keeps 60 fps on laptops.
    let scale = Math.min(devicePixelRatio || 1, 1.5) * (innerWidth < 700 ? 0.5 : 0.65);
    const resize = () => {
      cv.width = Math.max(2, Math.round(cv.clientWidth * scale));
      cv.height = Math.max(2, Math.round(cv.clientHeight * scale));
      gl.viewport(0, 0, cv.width, cv.height);
    };
    resize();
    addEventListener('resize', resize, { passive: true });
    const mouse = { x: 0, y: 0, tx: 0, ty: 0 };
    addEventListener('pointermove', (e) => { mouse.tx = e.clientX / innerWidth - 0.5; mouse.ty = e.clientY / innerHeight - 0.5; }, { passive: true });
    let visible = true, last = 0, slow = 0;
    new IntersectionObserver(([en]) => { visible = en.isIntersecting; if (visible) requestAnimationFrame(frame); }).observe(cv);
    const t0 = performance.now();
    function frame(now) {
      if (!visible || document.hidden) return;
      const dt = now - last; last = now;
      // adaptive quality: if frames take too long, drop resolution once
      if (dt > 40 && ++slow > 20 && scale > 0.35) { scale *= 0.7; resize(); slow = 0; }
      mouse.x += (mouse.tx - mouse.x) * 0.05; mouse.y += (mouse.ty - mouse.y) * 0.05;
      gl.uniform2f(uR, cv.width, cv.height);
      gl.uniform1f(uT, (now - t0) / 1000);
      gl.uniform2f(uM, mouse.x, mouse.y);
      gl.drawArrays(gl.TRIANGLES, 0, 3);
      requestAnimationFrame(frame);
    }
    document.addEventListener('visibilitychange', () => { if (!document.hidden && visible) requestAnimationFrame(frame); });
    requestAnimationFrame((n) => { last = n; frame(n); cv.classList.add('is-on'); cv.closest('.hero')?.classList.add('has-gl'); });
  }

  // ── web chat widget ──
  const chat = $('[data-chat]');
  if (!chat) return;
  const body = $('[data-chat-body]');
  const form = $('[data-chat-form]');
  const nameInput = $('[data-chat-name]');
  const consentBox = $('[data-chat-consent]');
  const consentInput = $('input', consentBox);
  let lastId = 0, pollTimer = 0;
  const seen = new Set();
  const bubble = (cls, text, meta, avatar) => {
    const div = document.createElement('div');
    div.className = `msg msg--${cls}`;
    div.textContent = text;
    if (meta) {
      const small = document.createElement('small');
      if (avatar) { const img = new Image(16, 16); img.src = avatar; img.alt = ''; small.append(img); }
      small.append(meta);
      div.append(small);
    }
    body.append(div);
    body.scrollTop = body.scrollHeight;
  };
  const render = (list) => {
    for (const m of list) {
      if (seen.has(m.id)) continue;
      seen.add(m.id);
      lastId = Math.max(lastId, m.id);
      bubble(m.from === 'me' ? 'me' : 'support', m.text, [m.name, m.time].filter(Boolean).join(' · '), m.avatar);
    }
  };
  const setConsent = (ok) => { consentBox.hidden = !!ok; if (ok) localStorage.setItem('relay:consent', '1'); };
  if (localStorage.getItem('relay:consent')) consentBox.hidden = true;
  const poll = async () => {
    try {
      const res = await fetch(`${window.RELAY.api}?after=${lastId}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
      if (res.ok) { const d = await res.json(); render(d.messages || []); if (d.consent) setConsent(true); else if (lastId === 0 && !d.consent) { consentBox.hidden = false; } }
    } catch { /* offline */ }
    pollTimer = setTimeout(poll, document.hidden ? 15000 : 3000);
  };
  const open = () => { chat.hidden = false; $('textarea', form).focus(); if (!pollTimer) poll(); };
  $$('[data-chat-open]').forEach((b) => b.addEventListener('click', open));
  $('[data-chat-close]').addEventListener('click', () => { chat.hidden = true; });
  addEventListener('keydown', (e) => { if (e.key === 'Escape') chat.hidden = true; });
  nameInput.value = localStorage.getItem('relay:name') || '';
  if (nameInput.value) nameInput.hidden = true;
  const ta = $('textarea', form);
  ta.addEventListener('input', () => { ta.style.height = 'auto'; ta.style.height = `${Math.min(ta.scrollHeight, 120)}px`; });
  ta.addEventListener('keydown', (e) => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); form.requestSubmit(); } });
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const text = ta.value.trim();
    if (!text) return;
    if (!consentBox.hidden && !consentInput.checked) {
      consentBox.classList.remove('is-need'); void consentBox.offsetWidth; consentBox.classList.add('is-need');
      return;
    }
    const name = nameInput.value.trim();
    if (name) { localStorage.setItem('relay:name', name); nameInput.hidden = true; }
    ta.value = ''; ta.style.height = 'auto';
    const btn = $('button', form);
    btn.disabled = true;
    try {
      const res = await fetch(window.RELAY.api, {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({ text, name, lang: document.documentElement.lang, consent: consentInput.checked }),
      });
      const data = await res.json();
      if (res.status === 428) { localStorage.removeItem('relay:consent'); consentBox.hidden = false; consentBox.classList.add('is-need'); ta.value = text; return; }
      if (!res.ok) { bubble('note', data.error || 'Не удалось отправить'); ta.value = text; return; }
      setConsent(true);
      render(data.messages || []);
      (data.notes || []).forEach((n) => bubble('note', n.replace(/<[^>]+>/g, '')));
    } catch {
      bubble('note', 'Нет соединения. Попробуйте ещё раз.');
      ta.value = text;
    } finally { btn.disabled = false; }
  });
})();
