import http from 'node:http';
import dgram from 'node:dgram';
import { spawn } from 'node:child_process';
import { createInterface } from 'node:readline';
import { fileURLToPath } from 'node:url';
import { WebSocket, WebSocketServer } from 'ws';

const port = Number(process.env.WORLD_SOCKET_PORT || 5275);
const listenHost = process.env.WORLD_SOCKET_LISTEN_HOST || '127.0.0.1';
const origins = new Set((process.env.WORLD_SOCKET_ORIGINS || 'http://localhost:5273,http://127.0.0.1:5273').split(',').map(s => s.trim()));
const yii = process.env.WORLD_SOCKET_YII || fileURLToPath(new URL('../yii2/yii', import.meta.url));
const args = process.env.WORLD_SOCKET_PHP_INI ? ['-c', process.env.WORLD_SOCKET_PHP_INI] : [];
const bridge = spawn(process.env.WORLD_SOCKET_PHP || 'php', [...args, yii, 'realtime/serve'], { stdio: ['pipe', 'pipe', 'inherit'], windowsHide: true });
const calls = new Map();
let serial = 0;
function rpc(action, fields = {}) {
  if (calls.size >= 1024 || bridge.stdin.destroyed) return Promise.reject(503);
  return new Promise((resolve, reject) => {
    const id = ++serial;
    const timeout = setTimeout(() => { calls.delete(id); reject(503); }, 15000);
    calls.set(id, message => {
      clearTimeout(timeout);
      if (message.status) reject(message.status); else resolve(message.data);
    });
    bridge.stdin.write(JSON.stringify({ id, action, ...fields }) + '\n');
  });
}
createInterface({ input: bridge.stdout }).on('line', line => {
  let message;
  try { message = JSON.parse(line); } catch { return; }
  calls.get(message.id)?.(message);
  calls.delete(message.id);
});
bridge.stdin.on('error', () => {});
bridge.on('error', error => {
  console.error('Realtime PHP bridge could not start:', error.code);
  process.exit(1);
});
bridge.on('exit', (code, signal) => {
  console.error('Realtime PHP bridge stopped:', signal || code);
  process.exit(1);
});
process.on('exit', () => bridge.kill());
// A local dev server owns this child through IPC. Closing the parent also releases both listener ports.
if (process.connected) process.once('disconnect', () => process.exit(0));

const server = http.createServer((req, res) => res.writeHead(404).end());
const sockets = new WebSocketServer({ noServer: true, maxPayload: 8192, perMessageDeflate: false });
const clients = new Set();
const histories = new Set(['object', 'world', 'personal', 'chronicle']);
const publicChannels = new Set(['online', 'chronicle', 'figures']);
const positive = value => Number.isSafeInteger(value) && value > 0 && value <= 2147483647;
server.on('upgrade', (req, stream, head) => {
  if (req.url !== '/world-socket' || !origins.has(req.headers.origin) || clients.size >= 500) {
    stream.destroy(); return;
  }
  sockets.handleUpgrade(req, stream, head, ws => sockets.emit('connection', ws));
});
function send(client, msg) {
  if (client.ws.readyState !== WebSocket.OPEN) return;
  if (client.ws.bufferedAmount > 262144) { client.ws.terminate(); return; }
  client.ws.send(JSON.stringify(msg));
}
let high = 0, occupancy = '', ticking = false, tickAgain = false, wakeTimer;
let rosterKey, rosterVersion = 0, online;
async function publishOnline(renew = false) {
  const users = [...new Set([...clients].filter(c => c.user && c.ws.readyState === WebSocket.OPEN).map(c => c.user))].sort((a, b) => a - b);
  const key = users.join(',');
  if (!renew && key === rosterKey) return;
  const changed = key !== rosterKey;
  if (changed) { rosterKey = key; rosterVersion++; }
  const revision = rosterVersion;
  try {
    await rpc('socket-users', { users });
    if (revision !== rosterVersion || online?.revision === revision) return;
    online = { count: users.length, revision, windowSeconds: 300 };
    for (const c of clients) for (const s of c.subs.values()) {
      if (s.channel === 'online') send(c, { key: s.key, data: online });
    }
  } catch {
    if (revision === rosterVersion) rosterKey = undefined;
  }
}
// Only compare storage revisions for active ground readers, on a committed hint
// or the existing ten-second recovery tick. No browser supplies the position.
const walk = new Set();
let groundDue = false;
let lastBalanceCheck = 0;
async function tick() {
  const listeners = [...clients].flatMap(c => [...c.subs.values()]);
  if (!listeners.some(s => s.channel !== 'online')) return;
  if (ticking) { tickAgain = true; return; }
  ticking = true;
  try {
    // Reuse the existing tick and avoid scanning accounts for every UDP wakeup.
    // Capture connections before awaiting the pipe: never compare a new login to an older batch.
    const watching = Date.now() - lastBalanceCheck >= 2000 ? [...clients].filter(c => c.balances) : [];
    if (watching.length) lastBalanceCheck = Date.now();
    const users = [...new Set(watching.map(c => c.user))];
    const ground = groundDue ? [...new Set(listeners.filter(s => s.channel === 'ground').map(s => s.node))] : [];
    groundDue = false;
    const movedNodes = listeners.some(s => s.channel === 'figures') ? [...walk] : [];
    walk.clear();
    const state = await rpc('changes', { after: high, walk: movedNodes, users, ground, presence: listeners.some(s => s.channel === 'presence') });
    for (const c of watching) {
      const next = state.balances?.[c.user];
      if (!next || !clients.has(c)) continue;
      const personal = next[0] !== c.balances[0], objects = next[1] !== c.balances[1];
      c.balances = next;
      if (personal || objects) send(c, { balances_changed: { personal, objects } });
    }
    const newOccupancy = JSON.stringify(state.occupancy);
    const moved = newOccupancy !== occupancy;
    const gap = high !== state.high && !state.changed.length;
    occupancy = newOccupancy; high = state.high;
    for (const c of clients) for (const s of c.subs.values()) {
      if (s.channel === 'figures' && state.figures?.includes(s.node)) send(c, { key: s.key, data: { changed: true } });
      if (s.channel === 'ground' && Object.hasOwn(state.ground ?? {}, s.node)
          && state.ground[s.node] !== s.version) refresh(c, s);
      if (s.channel === 'presence' && moved) refresh(c, s);
      if ((histories.has(s.channel) || s.channel === 'inbox') && (gap || state.changed.some(change => {
        if (change.scope === 'map') return (s.channel === 'object' || s.channel === 'world') &&
          Number(change.map_id) === s.node && (change.user_id == null || Number(change.user_id) === c.user);
        if (s.channel === 'chronicle') return change.scope === 'object' && change.user_id == null;
        if (s.channel === 'personal') return Number(change.user_id) === c.user && change.scope !== 'inbox';
        if (s.channel === 'inbox') return Number(change.user_id) === c.user && change.scope !== 'object';
        return change.scope === 'object' && (change.user_id == null || Number(change.user_id) === c.user);
      }))) refresh(c, s);
    }
  } catch { for (const c of clients) c.ws.close(1013, 'unavailable'); }
  finally { ticking = false; if (tickAgain) { tickAgain = false; wake(); } }
}
function wake() {
  if (!wakeTimer) wakeTimer = setTimeout(() => { wakeTimer = undefined; void tick(); }, 100);
}
let pulses = 0, deliveries = 0;
// Readers at the same cursor share the public query while it is in flight.
const publicReads = new Map();
function readChronicle(after) {
  let page = publicReads.get(after);
  if (!page) {
    page = rpc('chronicle', { after }).then(data => {
      // A gateway restarted against an older PHP bridge must not forward
      // unprojected source IDs, even on replay. Other channels stay online.
      if (data.items.some(item => !Number.isSafeInteger(item.node_id) || item.node_id < 1
        || (item.map_node_id === null ? item.node_id !== item.world_id : item.node_id !== item.map_node_id))) throw 403;
      return data;
    }).finally(() => publicReads.delete(after));
    publicReads.set(after, page);
  }
  return page;
}
async function refresh(c, s) {
  if (s.busy) { s.dirty = true; return; }
  s.busy = true;
  try {
    do {
      s.dirty = false;
      const data = s.channel === 'chronicle' ? await readChronicle(s.after)
        : await rpc(s.channel, { token: c.token, node: s.node, after: s.after });
      if (c.subs.get(s.key) !== s) return;
      if (s.channel === 'ground') {
        // Never forward the node-wide counter, the private marker, or the RPC response.
        // Another position under this node can advance the counter without changing this page.
        if (!Number.isSafeInteger(data.version) || typeof data.marker !== 'string') throw 503;
        s.version = data.version;
        const changed = data.marker !== s.last;
        if (changed) {
          s.last = data.marker;
          s.revision = (s.revision ?? 0) + 1;
        }
        if (changed || s.renew) send(c, { key: s.key, data: { revision: s.revision } });
        s.renew = false;
        continue;
      }
      if (s.channel === 'presence') {
        s.revision = data.enabled && (data.current.node_id === s.node || data.current.journey?.target_node_id === s.node) ? data.current.revision : null;
        // Keep server time in the message so a browser can interpolate an accepted route.
      }
      const history = histories.has(s.channel);
      const fingerprint = history ? data.spotlight?.id ?? null : JSON.stringify(s.channel === 'presence' ? { ...data, server_time: undefined } : data);
      if (history ? (!s.sent || data.items.length || data.map_change || data.reset || fingerprint !== s.last) : fingerprint !== s.last) {
        send(c, { key: s.key, data }); deliveries++; s.last = fingerprint;
        s.sent = true;
      }
      if (history) {
        s.after = data.cursor;
        if (!data.reset && data.items.length === 30) s.dirty = true;
      }
    } while (s.dirty && c.subs.get(s.key) === s);
  } catch (status) {
    if (c.subs.get(s.key) !== s) return;
    if (status === 401) c.ws.close(1008, 'session');
    else if (status === 403 || status === 404 || (s.channel === 'ground' && status === 409)) {
      c.subs.delete(s.key); send(c, { key: s.key, revoked: true });
    } else c.ws.close(1013, 'unavailable');
  } finally { s.busy = false; }
}

const channels = new Set([...histories, 'presence', 'inbox', 'online', 'ground', 'figures']);
sockets.on('connection', ws => {
  const c = { ws, subs: new Map(), user: 0, token: null, authenticating: false, lastPulse: 0, touched: 0, alive: true };
  clients.add(c);
  const deadline = setTimeout(() => ws.terminate(), 10000);
  ws.on('pong', () => { c.alive = true; });
  ws.on('close', () => {
    clearTimeout(deadline); clients.delete(c); c.subs.clear(); c.token = null;
    if (c.user) void publishOnline();
  });
  ws.on('error', () => ws.terminate());
  let windowStart = Date.now(), messages = 0;
  ws.on('message', async (raw, binary) => {
    if (Date.now() - windowStart >= 10000) { windowStart = Date.now(); messages = 0; }
    if (binary || ++messages > 45) { ws.close(1008); return; }
    try {
      const m = JSON.parse(raw.toString());
      if (!c.user && !c.guest) {
        if (m.op === 'guest' && !c.authenticating) {
          c.guest = true; clearTimeout(deadline); send(c, { ready: true, public_chronicle: 2, figures: 1 }); return;
        }
        if (m.op !== 'auth' || c.authenticating || typeof m.token !== 'string' || !m.token.length || m.token.length > 4096) { ws.close(1008); return; }
        c.authenticating = true;
        const identity = await rpc('auth', { token: m.token, balances: m.balances === true });
        if (!clients.has(c)) return;
        if ([...clients].filter(other => other.user === identity.user).length >= 12) { ws.close(1013); return; }
        c.balances = m.balances === true ? identity.balances : null;
        c.token = m.token; c.user = identity.user; clearTimeout(deadline);
        c.ground = identity.ground === 1;
        send(c, { ready: true, public_chronicle: 2, figures: 1, ...(c.ground ? { ground: 1 } : {}) });
        void publishOnline(); return;
      }
      if (c.guest && !(m.op === 'unsub' || (m.op === 'sub' && publicChannels.has(m.channel)))) { ws.close(1008); return; }
      if (m.op === 'pulse') {
        const now = Date.now();
        if (now - c.lastPulse < 15000) return;
        c.lastPulse = now; pulses++;
        const visit = m.visit === true && now - (c.visited ?? 0) >= 59000;
        if (m.active === true && (visit || now - c.touched >= 59000)) {
          c.touched = now;
          if (visit) c.visited = now;
          await rpc('touch', { token: c.token, visit });
        }
        for (const s of c.subs.values()) {
          if (s.channel !== 'presence' || s.revision == null) continue;
          try { await rpc('lease', { token: c.token, node: s.node, revision: s.revision }); }
          catch (status) { if (status === 401) throw status; refresh(c, s); }
        }
        // Movement and published activity already wake the gateway after commit.
        // An unchanged heartbeat only renews this connection's lease.
        return;
      }
      if (!positive(m.key)) { ws.close(1008); return; }
      if (m.op === 'unsub') { c.subs.delete(m.key); return; }
      if (m.op !== 'sub' || !channels.has(m.channel) || c.subs.has(m.key) || c.subs.size >= 8 ||
          (m.channel === 'ground' && (!c.ground || !Number.isSafeInteger(m.after) || m.after < 0)) ||
          (['object','world','presence','ground','figures'].includes(m.channel) && !positive(m.node)) ||
          (histories.has(m.channel) && (!Number.isSafeInteger(m.after) || m.after < 0))) { ws.close(1008); return; }
      const s = { key: m.key, channel: m.channel, node: m.node, after: m.after, dirty: false, busy: false };
      c.subs.set(m.key, s);
      if (s.channel === 'online') { if (online?.revision === rosterVersion) send(c, { key: s.key, data: online }); }
      else if (s.channel === 'figures') send(c, { key: s.key, data: { ready: true } });
      else void refresh(c, s);
    } catch (status) { ws.close(status === 503 ? 1013 : 1008); }
  });
});
const hints = dgram.createSocket('udp4');
hints.on('message', msg => {
  if (msg.length <= 15 && /^walk:\d+$/.test(msg.toString())) {
    const node = Number(msg.toString().slice(5));
    if (positive(node) && walk.size < 128) walk.add(node);
    wake(); // Also wake the existing presence stream.
  }
  if (msg.length === 7 && msg.toString() === 'changed') wake();
  if (msg.length === 6 && msg.toString() === 'ground' &&
      [...clients].some(c => [...c.subs.values()].some(s => s.channel === 'ground'))) {
    groundDue = true;
    wake();
  }
});
hints.bind(port, listenHost);
setInterval(() => { groundDue = true; void tick(); }, 10000);
setInterval(() => {
  for (const c of clients) {
    if (!c.alive) { c.ws.terminate(); continue; }
    c.alive = false; c.ws.ping();
    // Revoked access must also clear an idle view. No API polling or unsolicited browser data on unchanged snapshots.
    if (c.user) rpc('auth', { token: c.token }).catch(() => c.ws.close(1008, 'session'));
    for (const s of c.subs.values()) {
      if (s.channel === 'ground') s.renew = true;
      if (s.channel === 'ground' || s.channel === 'presence' || histories.has(s.channel)) refresh(c, s);
    }
  }
  if (process.env.WORLD_SOCKET_METRICS === '1') {
    console.log(JSON.stringify({ clients: clients.size, channels: [...clients].flatMap(c => [...c.subs.values()].map(s => s.channel)), pulses, deliveries }));
    pulses = 0; deliveries = 0;
  }
}, 60000);
server.listen(port, listenHost, () => {
  console.log('Ablakin WebSocket listening on ' + port);
  void publishOnline(true);
  setInterval(() => void publishOnline(true), 30000);
});
