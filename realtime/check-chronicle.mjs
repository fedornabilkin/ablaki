import assert from 'node:assert/strict';
import { once } from 'node:events';
import { WebSocket } from 'ws';

// The production SPA receives REST and WebSocket traffic on different hosts.
const [api, origin, socketOrigin = api] = process.argv.slice(2);
const response = await fetch(new URL('/v1/world/chronicle', api), { signal: AbortSignal.timeout(10000) });
assert.equal(response.status, 200);
const { cursor } = await response.json();
assert.ok(Number.isSafeInteger(cursor) && cursor >= 0);
const url = new URL('/world-socket', socketOrigin);
url.protocol = url.protocol === 'https:' ? 'wss:' : 'ws:';
const ws = new WebSocket(url, { origin, handshakeTimeout: 10000 });
const deadline = AbortSignal.timeout(15000);
try {
  await once(ws, 'open', { signal: deadline });
  ws.send(JSON.stringify({ op: 'guest' }));
  const [handshake] = await once(ws, 'message', { signal: deadline });
  assert.equal(JSON.parse(handshake).ready, true);
  ws.send(JSON.stringify({ op: 'sub', key: 1, channel: 'chronicle', after: cursor }));
  const [frame] = await once(ws, 'message', { signal: deadline });
  const result = JSON.parse(frame);
  assert.equal(result.key, 1);
  assert.ok(Array.isArray(result.data?.items) && result.data.cursor >= cursor);
  console.log('Guest WebSocket chronicle ready at cursor', result.data.cursor);
} finally { ws.terminate(); }
