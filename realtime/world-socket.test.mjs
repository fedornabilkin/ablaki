import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once, on } from 'node:events';
import net from 'node:net';
import dgram from 'node:dgram';
import { createInterface } from 'node:readline';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { WebSocket } from 'ws';
import { createGateway } from './world-events.mjs';

if (process.argv[2] === 'realtime/serve') {
  // Isolated replacement for the gateway's private PHP pipe.
  let high = 5, watching = false, revision = 1;
  for await (const line of createInterface({ input: process.stdin })) {
    const request = JSON.parse(line);
    let data = {};
    if (request.action === 'auth') data = { ground: request.token === '8' ? undefined : 1, user: Number(request.token), balances: request.balances ? ["a", "b"] : null };
    if (request.action === 'chronicle') {
      const items = [];
      if (request.after === 2) items.push({ id: 'legacy:object', node_id: 52, world_id: 1 });
      if (request.after < 5) items.push({ id: 'public:object', node_id: 1, world_id: 1, map_node_id: null });
      if (high === 6 && request.after < 6) items.push({ id: 'new:object', node_id: 4, world_id: 1, map_node_id: 4 });
      data = { items, cursor: high, reset: false };
    }
    if (request.action === 'object') {
      watching = true;
      data = { items: [], cursor: high, reset: false };
      if (high === 7 && request.after < 7) data.map_change = { version: 1, map_id: 3, revision: 7 };
    }
    if (request.action === 'changes' && watching) {
      high = 7;
      data = { high, occupancy: [], changed: [{ scope: 'map', map_id: 3, user_id: null }] };
    } else if (request.action === 'changes') {
      if (!request.walk?.length) high = 6;
      data = { high, occupancy: [], changed: [{ scope: 'object', user_id: null }] };
    }
    if (request.action === 'changes' && request.walk?.includes(412)) data.figures = [35];
    if (request.action === 'changes' && request.users?.includes(3)) {
      assert.deepEqual(request.users, [3]);
      data.balances = {3: ['new private fingerprint', 'b']};
    }
    if (request.action === 'changes' && request.ground?.length) {
      // Only this synthetic node changes. The second page has another fingerprint.
      data.ground = { 12: ++revision, 15: 1 };
    }
    if (request.action === 'ground') {
      if (request.node === 99 || (request.node === 12 && revision > 2)) {
        process.stdout.write(JSON.stringify({ id: request.id, status: 409 }) + '\n');
        continue;
      }
      data = { version: request.node === 12 ? revision : 1,
        marker: 'private:' + (request.node === 12 && !request.after ? revision : 1) };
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
  async function connect(token, balances = false) {
    const ws = new WebSocket('ws://127.0.0.1:' + port + '/world-socket', { origin: 'http://localhost:5273' });
    sockets.push(ws);
    const messages = on(ws, 'message');
    const read = async () => JSON.parse((await messages.next()).value[0]);
    await once(ws, 'open');
    ws.send(JSON.stringify(token ? { op: 'auth', token, balances } : { op: 'guest' }));
    const greeting = await read();
    assert.equal(greeting.ready, true);
    assert.equal(greeting.public_chronicle, 2);
    return { ws, read, greeting };
  }
  // Neither a guest nor another player may submit a movement over the read channel.
  for (const token of [undefined, '2']) {
    const attempt = await connect(token);
    const closed = once(attempt.ws, 'close');
    attempt.ws.send(JSON.stringify({ op: 'visit', channel: 'figures', node: 35, user_id: 1 }));
    assert.equal((await closed)[0], 1008);
  }
  const viewer = await connect();
  assert.equal(viewer.greeting.figures, 1);
  for (const node of [36,35]) {
    viewer.ws.send(JSON.stringify({ op: 'sub', channel: 'figures', key: node, node }));
    assert.deepEqual(await viewer.read(), { key: node, data: { ready: true } });
  }
  const motion = dgram.createSocket('udp4');
  try {
    motion.send('walk:412', port, '127.0.0.1');
    assert.deepEqual(await viewer.read(), { key: 35, data: { changed: true } });
  } finally { motion.close(); viewer.ws.close(); }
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
  observer.ws.send(JSON.stringify({ op: 'sub', key: 12, channel: 'chronicle', after: 2 }));
  assert.deepEqual(await observer.read(), { key: 12, revoked: true });
  observer.ws.send(JSON.stringify({ op: 'sub', key: 2, channel: 'chronicle', after: 3 }));
  const story = await observer.read();
  assert.equal(story.key, 2);
  assert.deepEqual(story.data.items, [{ id: 'public:object', node_id: 1, world_id: 1, map_node_id: null }]);
  observer.ws.send(JSON.stringify({ op: 'unsub', key: 2 }));
  observer.ws.send(JSON.stringify({ op: 'sub', key: 3, channel: 'chronicle', after: 5 }));
  assert.deepEqual((await observer.read()).data.items, []);
  const hint = dgram.createSocket('udp4');
  try {
    hint.send('changed', port, '127.0.0.1');
    assert.deepEqual((await observer.read()).data.items, [{ id: 'new:object', node_id: 4, world_id: 1, map_node_id: 4 }]);
  } finally { hint.close(); }
  const resumed = await connect();
  resumed.ws.send(JSON.stringify({ op: 'sub', key: 1, channel: 'chronicle', after: 6 }));
  assert.deepEqual((await resumed.read()).data.items, []);
  const missed = await connect();
  missed.ws.send(JSON.stringify({ op: 'sub', key: 1, channel: 'chronicle', after: story.data.cursor }));
  assert.deepEqual((await missed.read()).data.items, [{ id: 'new:object', node_id: 4, world_id: 1, map_node_id: 4 }]);
  const player = await connect('3', true);
  const legacy = await connect('3');
  const unexpected = [];
  for (const socket of [legacy, resumed]) socket.ws.on('message', raw => unexpected.push(JSON.parse(raw)));
  player.ws.send(JSON.stringify({ op: 'sub', key: 1, channel: 'object', node: 3, after: 6 }));
  assert.deepEqual((await player.read()).data.items, []);
  const purchase = dgram.createSocket('udp4');
  try {
    purchase.send('changed', port, '127.0.0.1');
    assert.deepEqual(await player.read(), { balances_changed: { personal: true, objects: false } });
    assert.deepEqual(unexpected, []);
    assert.deepEqual((await player.read()).data.map_change, { version: 1, map_id: 3, revision: 7 });
  } finally { purchase.close(); }
  const firstView = await connect('7'), tab = await connect('7'), another = await connect('8');
  assert.equal(firstView.greeting.ground, 1);
  assert.equal(observer.greeting.ground, undefined);
  assert.equal(another.greeting.ground, undefined);
  const subscribe = (socket, node, key = 1, after = 0) =>
    socket.ws.send(JSON.stringify({ op: 'sub', channel: 'ground', key, node, after }));
  for (const socket of [firstView, tab]) {
    subscribe(socket, 12);
    assert.deepEqual(await socket.read(), { key: 1, data: { revision: 1 } });
  }
  subscribe(tab, 15, 2);
  assert.deepEqual(await tab.read(), { key: 2, data: { revision: 1 } });
  subscribe(tab, 12, 3, 42);
  assert.deepEqual(await tab.read(), { key: 3, data: { revision: 1 } });
  subscribe(firstView, 99, 2);
  assert.deepEqual(await firstView.read(), { key: 2, revoked: true });
  const updates = dgram.createSocket('udp4');
  try {
    for (let n = 0; n < 5; n++) updates.send('ground', port, '127.0.0.1');
    for (const socket of [firstView, tab]) assert.deepEqual(await socket.read(), { key: 1, data: { revision: 2 } });
    updates.send('ground', port, '127.0.0.1');
    for (const socket of [firstView, tab]) assert.deepEqual(await socket.read(), { key: 1, revoked: true });
    assert.deepEqual(await tab.read(), { key: 3, revoked: true });
  } finally { updates.close(); }
  subscribe(observer, 12);
  assert.equal((await once(observer.ws, 'close'))[0], 1008);
});

if (process.argv[2] !== 'realtime/serve') test('SSE resumes the confirmed batch, then rechecks access', { timeout: 5000 }, async t => {
  const calls = [];
  const server = createGateway({
    upstream: 'http://fixture.invalid/activity', origins: [], pollMs: 20,
    fetcher: async (target, options) => {
      calls.push([target.searchParams.get('after'), options.headers.Authorization]);
      if (calls.length > 1) return new Response(null, { status: 403 });
      return Response.json({ stream_enabled: true, items: [{ id: 'one' }], cursor: 9, reset: false });
    }
  }).listen(0, '127.0.0.1');
  t.after(() => { server.closeAllConnections(); server.close(); });
  await once(server, 'listening');
  const url = 'http://127.0.0.1:' + server.address().port + '/world-events?scope=personal&after=3';
  const headers = { Authorization: 'Bearer fixture', 'Last-Event-ID': '8' };
  const response = await fetch(url, { headers });
  const messages = (await response.text()).trim().split('\n\n');
  assert.deepEqual(calls, [['8', headers.Authorization], ['9', headers.Authorization]]);
  assert.equal(messages.length, 2);
  assert.match(messages[0], /^id: 9\nevent: batch\n/);
  assert.equal(messages[1], 'event: revoked\ndata: {}');
  headers['Last-Event-ID'] = '-1';
  assert.equal((await fetch(url, { headers })).status, 400);
  assert.equal(calls.length, 2);
});
