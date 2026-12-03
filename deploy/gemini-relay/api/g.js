// Relay — ретранслятор Gemini API (Vercel Edge, Франкфурт). Google не принимает запросы с российских IP,
// поэтому бот ходит в Gemini через этот адрес. Ключ Gemini передаёт бот в заголовке, здесь он не хранится.
export const config = { runtime: 'edge', regions: ['fra1'] };

export default async function handler(req) {
  const secret = process.env.RELAY_SECRET || '';
  if (secret && req.headers.get('x-relay-secret') !== secret) return new Response('forbidden', { status: 403 });
  const url = new URL(req.url);
  const path = url.searchParams.get('p') || '';
  if (!/^v1beta\/[\w.\-\/:]+$/.test(path)) return new Response('bad path', { status: 400 });
  url.searchParams.delete('p');
  const qs = url.searchParams.toString();
  const headers = { 'content-type': 'application/json' };
  const key = req.headers.get('x-goog-api-key');
  if (key) headers['x-goog-api-key'] = key;
  const r = await fetch('https://generativelanguage.googleapis.com/' + path + (qs ? '?' + qs : ''), {
    method: req.method,
    headers,
    body: req.method === 'GET' ? undefined : await req.text(),
  });
  return new Response(r.body, { status: r.status, headers: { 'content-type': r.headers.get('content-type') || 'application/json' } });
}
