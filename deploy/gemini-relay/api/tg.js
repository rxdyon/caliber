// Relay — ретранслятор Telegram Bot API (Vercel Edge, Франкфурт), если api.telegram.org с сервера тормозит.
// Пускаем только своего бота: переменная BOT_ID (цифры токена до двоеточия).
export const config = { runtime: 'edge', regions: ['fra1'] };

export default async function handler(req) {
  const url = new URL(req.url);
  const path = url.searchParams.get('p') || '';
  const m = /^(file\/)?bot(\d+):[\w-]+\/[\w./-]*$/.exec(path);
  if (!m) return new Response('bad path', { status: 400 });
  const only = process.env.BOT_ID || '';
  if (only && m[2] !== only) return new Response('forbidden', { status: 403 });
  url.searchParams.delete('p');
  const qs = url.searchParams.toString();
  const headers = new Headers();
  const ct = req.headers.get('content-type');
  if (ct) headers.set('content-type', ct);
  const r = await fetch('https://api.telegram.org/' + path + (qs ? '?' + qs : ''), {
    method: req.method,
    headers,
    body: req.method === 'GET' || req.method === 'HEAD' ? undefined : req.body,
    duplex: 'half',
  });
  const h = new Headers();
  h.set('content-type', r.headers.get('content-type') || 'application/json');
  return new Response(r.body, { status: r.status, headers: h });
}
