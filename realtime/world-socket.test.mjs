import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once, on } from 'node:events';
import net from 'node:net';
import dgram from 'node:dgram';
import { createInterface } from 'node:readline';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { WebSocket } from 'ws';

if (process.argv[2] === 'realtime/serve') {
  // Isolated replacement for the gateway's private PHP pipe.
  let high = 5;
  for await (const line of createInterface({ input: process.stdin })) {
    const request = JSON.parse(line);
    let data = {};
    if (request.action === 'auth') data = { user: Number(request.token) };
    if (request.action === 'chronicle') {
      const items = [];
      if (request.after < 5) items.push({ id: 'public:object' });
      if (high === 6 && request.after < 6) items.push({ id: 'new:object' });
      data = { items, cursor: high, reset: false };
    }
    if (request.action === 'changes') {
      high = 6;
      data = { high, occupancy: [], changed: [{ scope: 'object', user_id: null }] };
    }
    process.stdout.write(JSON.stringify({ id: request.id, data }) + '\n');
  }
} else test('counts distinct connected accounts, including idle tabs, and lets guests observe', { timeout: 10000 }, async t => {
  const probe = net.createServer().listen(0, '127.0.0.1');
  await once(probe, 'listening');
  const port = probe.address().port;
  await new Promise(resolve => probe.close(resolve));
  const gateway = spawn(process.execPath, [fileURLToPath(new URL('world-socket.mjs', import.meta.url))], {
    env: { ...process.env, WORLD_SOCKET_PORT: String(port), WORLD_SOCKET_PHP: process.execPath,
      WORLD_SOCKET_PHP_INI: '', WORLD_SOCKET_YII: fileURLToPath(import.meta.url), WORLD_SOCKET_ORIGINS: 'http://localhost:5273' },
    stdio: ['ignore', 'pipe', 'inherit', 'ipc'], windowsHide: true
  });
  const sockets = [];
  t.after(() => {
    for (const ws of sockets) ws.terminate();
    if (gateway.connected) gateway.disconnect();
  });
  await once(gateway.stdout, 'data');
  async function connect(token) {
    const ws = new WebSocket('ws://127.0.0.1:' + port + '/world-socket', { origin: 'http://localhost:5273' });
    sockets.push(ws);
    const messages = on(ws, 'message');
    const read = async () => JSON.parse((await messages.next()).value[0]);
    await once(ws, 'open');
    ws.send(JSON.stringify(token ? { op: 'auth', token } : { op: 'guest' }));
    assert.equal((await read()).ready, true);
    return { ws, read };
  }
  const observer = await connect();
  observer.ws.send(JSON.stringify({ op: 'sub', key: 1, channel: 'online' }));
  const count = async () => (await observer.read()).data.count;
  assert.equal(await count(), 0);
  const first = await connect('1');
  assert.equal(await count(), 1);
  const secondTab = await connect('1');
  const secondUser = await connect('2');
  assert.equal(await count(), 2);
  first.ws.close();
  await once(first.ws, 'close');
  secondUser.ws.close();
  assert.equal(await count(), 1);
  secondTab.ws.close();
  assert.equal(await count(), 0);
  observer.ws.send(JSON.stringify({ op: 'sub', key: 2, channel: 'chronicle', after: 3 }));
  const story = await observer.read();
  assert.equal(story.key, 2);
  assert.deepEqual(story.data.items, [{ id: 'public:object' }]);
  observer.ws.send(JSON.stringify({ op: 'unsub', key: 2 }));
  observer.ws.send(JSON.stringify({ op: 'sub', key: 3, channel: 'chronicle', after: 5 }));
  assert.deepEqual((await observer.read()).data.items, []);
  const hint = dgram.createSocket('udp4');
  try {
    hint.send('changed', port, '127.0.0.1');
    assert.deepEqual((await observer.read()).data.items, [{ id: 'new:object' }]);
  } finally { hint.close(); }
  observer.ws.send(JSON.stringify({ op: 'sub', key: 4, channel: 'inbox' }));
  assert.equal((await once(observer.ws, 'close'))[0], 1008);
});
