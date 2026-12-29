import http from 'node:http';
import { createHash } from 'node:crypto';
import { pathToFileURL } from 'node:url';

/** Stateless SSE gateway. Every delivery reauthenticates against the short Yii REST endpoint. */
export function createGateway({ upstream, origins, pollMs = 2000, fetcher = fetch }) {
  const clients = new Map();
  return http.createServer(async (req, res) => {
    const url = new URL(req.url, 'http://localhost');
    const authorization = req.headers.authorization;
    if (req.method !== 'GET' || url.pathname !== '/world-events') { res.writeHead(404).end(); return; }
    if (req.headers.origin && !origins.includes(req.headers.origin)) { res.writeHead(403).end(); return; }
    if (!authorization?.startsWith('Bearer ') || authorization.length > 8192) { res.writeHead(401).end(); return; }
    if ([...url.searchParams.keys()].some(k => !['scope', 'node_id', 'after'].includes(k))) { res.writeHead(400).end(); return; }
    // A reconnect repeats the original URL but acknowledges a newer batch in the header.
    let after = req.headers['last-event-id'] || url.searchParams.get('after');
    if (after !== null && (!/^[0-9]{1,16}$/.test(after) || !Number.isSafeInteger(Number(after)))) {
      res.writeHead(400).end(); return;
    }
    const key = createHash('sha256').update(authorization).digest('hex');
    if ((clients.get(key) || 0) >= 6 || [...clients.values()].reduce((a, b) => a + b, 0) >= 500) { res.writeHead(429).end(); return; }
    clients.set(key, (clients.get(key) || 0) + 1);
    const controller = new AbortController();
    let timer, closed = false;
    const close = () => {
      if (closed) return;
      closed = true; clearTimeout(timer); controller.abort();
      const count = clients.get(key) - 1;
      if (count) clients.set(key, count); else clients.delete(key);
      res.end();
    };
    res.on('close', close);
    const send = (event, data) => {
      if (res.writableLength > 65536) { close(); return false; }
      // Never buffer an unbounded queue for a slow reader.
      const id = Number.isSafeInteger(data.cursor) ? 'id: ' + data.cursor + '\n' : '';
      if (!res.write(id + 'event: ' + event + '\ndata: ' + JSON.stringify(data) + '\n\n')) { close(); return false; }
      return true;
    };
    const step = async () => {
      try {
        const target = new URL(upstream);
        for (const key of ['scope', 'node_id']) if (url.searchParams.has(key)) target.searchParams.set(key, url.searchParams.get(key));
        if (after !== null) target.searchParams.set('after', after);
        const response = await fetcher(target, { headers: { Authorization: authorization, Accept: 'application/json' },
          signal: AbortSignal.any([controller.signal, AbortSignal.timeout(10000)]), redirect: 'error' });
        if (closed) return;
        if (!response.ok) {
          if (!res.headersSent) res.writeHead(response.status >= 500 ? 503 : response.status);
          else send('revoked', {});
          close(); return;
        }
        const data = await response.json();
        if (closed) return;
        if (!data.stream_enabled) {
          if (!res.headersSent) res.writeHead(503);
          else send('disabled', {});
          close(); return;
        }
        if (!Number.isSafeInteger(data.cursor) || data.cursor < 0) throw new Error('Invalid event cursor');
        if (!res.headersSent) res.writeHead(200, { 'Content-Type': 'text/event-stream; charset=utf-8', 'Cache-Control': 'no-store',
          'X-Accel-Buffering': 'no', ...(req.headers.origin ? { 'Access-Control-Allow-Origin': req.headers.origin, Vary: 'Origin' } : {}) });
        if (!send(data.reset ? 'reset' : 'batch', data)) return;
        after = String(data.cursor);
        timer = setTimeout(step, pollMs);
      } catch {
        if (!res.headersSent) res.writeHead(503);
        close();
      }
    };
    await step();
  });
}
if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  const upstream = process.env.WORLD_ACTIVITY_API;
  if (!upstream) throw new Error('Set WORLD_ACTIVITY_API to the internal v1/world/activity URL.');
  createGateway({ upstream, origins: (process.env.WORLD_EVENT_ORIGINS || 'http://localhost:5273').split(',') })
    .listen(Number(process.env.WORLD_EVENT_PORT || 5274), '127.0.0.1');
}
