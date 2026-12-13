import {execFileSync} from 'node:child_process';
import {createHash} from 'node:crypto';
import {lstat, readFile, unlink} from 'node:fs/promises';
import {realpathSync, renameSync, writeFileSync} from 'node:fs';
import {createConnection, createServer} from 'node:net';
import {join} from 'node:path';
import {fileURLToPath} from 'node:url';
import WebSocket from 'ws';

process.umask(0o077);

const state = realpathSync(process.env.DXSPIDER_STATE_DIRECTORY || '.dxspider-state');
const configFile = fileURLToPath(new URL('./live-spots.php', import.meta.url));
const config = JSON.parse(execFileSync(process.env.PHP_BINARY || 'php', [
  '-r', 'require $argv[1]; echo json_encode(liveSpotEndpoint($argv[2]), JSON_THROW_ON_ERROR);',
  configFile, state,
], {encoding: 'utf8', timeout: 5000}));
const upstream = new URL(config.websocket_url);
const origin = upstream.origin.replace(/^ws/, 'http');
const socketPath = join(state, 'live-spots.sock');
const historyPath = join(state, 'live-spots-history.json');
const temporaryPath = `${historyPath}.${process.pid}.tmp`;
const sourceKey = createHash('sha256').update(`${config.callsign}\n${upstream.href}`).digest('hex');
const spotLimit = 100;
const clients = new Set();
const months = 'jan feb mar apr may jun jul aug sep oct nov dec'.split(' ');
const callsign = /^[A-Z0-9][A-Z0-9/-]{1,23}$/i;
let spots = [];
let capturedAt = null;
let online = false;
let activeConnection;
let reconnect;
let retryDelay = 3000;
let stopping = false;

function spotDate(date, clock) {
  const day = /^(\d{1,2})-([a-z]{3})-(\d{4})$/i.exec(date.trim());
  const time = /^(\d{2})(\d{2})Z?$/i.exec(clock.trim());
  if (!day || !time) return null;
  const month = months.indexOf(day[2].toLowerCase());
  const timestamp = Date.UTC(Number(day[3]), month, Number(day[1]), Number(time[1]), Number(time[2]));
  if (month < 0 || Number(time[1]) > 23 || Number(time[2]) > 59
    || new Date(timestamp).getUTCDate() !== Number(day[1])) return null;
  return timestamp / 1000;
}

function spotRecord(freq, dx, date, time, comment, spotter) {
  const frequency = Number(freq);
  const timestamp = spotDate(date, time);
  if (!Number.isFinite(frequency) || frequency <= 0 || timestamp === null
    || !callsign.test(dx.trim()) || !callsign.test(spotter.trim())) return null;
  return {
    frequency_khz: frequency, dx: dx.trim().toUpperCase(), spotted_at: timestamp,
    comment: comment.replace(/[\x00-\x1f\x7f]/g, ' ').trim().slice(0, 200),
    spotter: spotter.trim().toUpperCase(),
  };
}

function feedSpot(payload) {
  if (typeof payload !== 'string' || !payload.startsWith('CC11^')) return null;
  const fields = payload.split('^', 7);
  return fields.length === 7 ? spotRecord(...fields.slice(1)) : null;
}

function historySpot(line) {
  if (typeof line !== 'string') return null;
  const row = /^\s*([0-9]+(?:\.[0-9]+)?)\s+(\S+)\s+(\d{1,2}-[A-Z]{3}-\d{4})\s+(\d{4}Z)\s*(.*?)\s*<(\S+)>\s*$/i.exec(line);
  return row ? spotRecord(...row.slice(1)) : null;
}

function reportedNode(value) {
  if (typeof value !== 'string') return null;
  const call = value.trim().toUpperCase();
  return /^[A-Z0-9]{2,10}(?:-[0-9]{1,2})?$/.test(call) ? call : null;
}

function nodeFromUsers(line) {
  if (typeof line !== 'string') return null;
  const header = /^(?:Callsigns connected to|Utilisateurs connect.s sur|Indicativos conectados a|Rufzeichen verbunden mit)\s+(\S+)$/i.exec(line.trim());
  return header ? reportedNode(header[1]) : null;
}

function spotKey(spot) {
  return `${spot.spotted_at}|${spot.frequency_khz}|${spot.dx}|${spot.spotter}`;
}

function mergeSpots(records, fromHistory = false) {
  const known = new Map();
  for (const spot of fromHistory ? [...spots, ...records] : [...records, ...spots]) {
    const key = spotKey(spot);
    if (!known.has(key)) known.set(key, spot);
  }
  const next = [...known.values()].sort((a, b) => b.spotted_at - a.spotted_at).slice(0, spotLimit);
  if (JSON.stringify(next) === JSON.stringify(spots)) return false;
  spots = next;
  return true;
}

function payload() {
  return {node: config.callsign, title: config.title, captured_at: capturedAt, stale: !online, spots};
}

function send(client, text) {
  if (client.writableLength > 128 * 1024) client.destroy();
  else client.write(text);
}

function snapshotEvent() {
  return `event: snapshot\ndata: ${JSON.stringify(payload())}\n\n`;
}

function publish() {
  const message = snapshotEvent();
  for (const client of clients) send(client, message);

  try {
    writeFileSync(temporaryPath, JSON.stringify({source: sourceKey, payload: payload()}), {mode: 0o600});
    renameSync(temporaryPath, historyPath);
  } catch {
    console.error('Could not save the live spot history.');
  }
}

async function restoreHistory() {
  try {
    const saved = JSON.parse(await readFile(historyPath, 'utf8'));
    if (saved.source === sourceKey && Array.isArray(saved.payload?.spots)) {
      spots = saved.payload.spots.slice(0, spotLimit);
      capturedAt = saved.payload.captured_at;
    }
  } catch (error) {
    if (error.code !== 'ENOENT') console.error('Could not read the previous live spot history.');
  }
}

async function clearOldSocket() {
  const existing = await lstat(socketPath).catch(error => {
    if (error.code !== 'ENOENT') throw error;
  });
  if (!existing) return;
  if (!existing.isSocket()) throw new Error('Live spot socket path is occupied.');

  await new Promise((resolve, reject) => {
    const socket = createConnection(socketPath);
    socket.once('connect', () => {
      socket.destroy();
      reject(new Error('A live spot relay is already running.'));
    });
    socket.once('error', error => {
      if (error.code === 'ECONNREFUSED') resolve();
      else reject(error);
    });
  });
  await unlink(socketPath);
}

function connectDxWeb() {
  const ws = new WebSocket(upstream, {
    origin, handshakeTimeout: 10000, maxPayload: 65536, perMessageDeflate: false,
  });
  activeConnection = ws;
  let loginSent = false;
  let authenticated = false;
  let nodeVerified = false;
  let checkingNode = false;
  let usersNode = null;
  let history = [];
  let alive = true;
  const authDeadline = setTimeout(() => {
    console.error('DXWeb did not complete authentication and node identification in time.');
    ws.terminate();
  }, 30000);
  const heartbeat = setInterval(() => {
    if (ws.readyState !== WebSocket.OPEN) return;
    if (!alive) {
      ws.terminate();
      return;
    }
    alive = false;
    ws.ping();
  }, 25000);
  ws.on('pong', () => { alive = true; });
  ws.on('error', error => console.error(`DXWeb connection: ${error.message}`));
  function wrongNode(node) {
    console.error(`DXWeb reported node ${node}; expected ${config.callsign}. Check live_spots.callsign and websocket_url.`);
    ws.terminate();
  }

  function startFeed() {
    clearTimeout(authDeadline);
    online = true;
    retryDelay = 3000;
    ws.send(JSON.stringify({type: 'command', command: 'show/dx 100'}));
    publish();
  }

  ws.on('message', (raw, binary) => {
    if (binary) return;
    let message;
    try { message = JSON.parse(raw.toString('utf8')); } catch { return; }
    if (!message || typeof message !== 'object') return;

    if (message.type === 'status') {
      if (message.state !== 'ready' || (authenticated && message.authenticated === false)) {
        if (authenticated) ws.terminate();
        return;
      }
      const node = reportedNode(message.node_call);
      if (node !== null && node !== config.callsign) {
        wrongNode(node);
        return;
      }
      if (node === config.callsign) nodeVerified = true;
      if (!loginSent) {
        loginSent = true;
        ws.send(JSON.stringify({type: 'auth', call: config.login, password: config.password}));
      }
      return;
    }

    if (message.type === 'auth') {
      if (!loginSent || authenticated) return;
      if (message.status !== 'ok' || message.call !== config.login) {
        const reason = /^[a-z0-9_ -]{1,80}$/i.test(message.error ?? '') ? message.error : 'authentication failed';
        console.error(`DXWeb authentication: ${reason}`);
        ws.close();
        return;
      }
      authenticated = true;
      if (nodeVerified) {
        startFeed();
      } else {
        checkingNode = true;
        ws.send(JSON.stringify({type: 'command', command: 'show/users'}));
      }
      return;
    }

    if (!authenticated) return;
    if (message.type === 'session_evicted') {
      ws.close();
      return;
    }
    if (checkingNode) {
      if (message.type !== 'command_result') return;
      if (message.status === 'ok' && Array.isArray(message.messages)) {
        for (const line of message.messages) {
          usersNode ??= nodeFromUsers(line);
        }
      }
      if (message.final !== false) {
        if (usersNode !== null && usersNode !== config.callsign) {
          wrongNode(usersNode);
        } else if (message.status !== 'ok' || (usersNode === null && !nodeVerified)) {
          console.error(`DXWeb omitted its node callsign and show/users could not verify ${config.callsign}.`);
          ws.terminate();
        } else {
          checkingNode = false;
          startFeed();
        }
      }
      return;
    }

    if (message.type === 'feed' && message.feed === 'human') {
      const spot = feedSpot(message.payload);
      if (spot && !spots.some(previous => spotKey(previous) === spotKey(spot))) {
        // DXWeb spot times have minute precision. Keep the arrival time for the live highlight.
        spot.received_at = Date.now() / 1000;
        if (mergeSpots([spot])) {
          capturedAt = Math.floor(spot.received_at);
          publish();
        }
      }
    }
    if (message.type === 'command_result' && history !== null) {
      if (message.status === 'ok' && Array.isArray(message.messages)) {
        for (const line of message.messages) {
          const spot = historySpot(line);
          if (spot && history.length < spotLimit) history.push(spot);
        }
      }
      if (message.final !== false) {
        if (message.status === 'ok') {
          mergeSpots(history, true);
          capturedAt = Math.floor(Date.now() / 1000);
          publish();
        } else {
          console.error('DXWeb could not load the initial spot history; waiting for live spots.');
        }
        history = null;
      }
    }
  });
  ws.on('close', () => {
    clearTimeout(authDeadline);
    clearInterval(heartbeat);
    if (online) {
      online = false;
      publish();
    }
    if (!stopping) {
      reconnect = setTimeout(connectDxWeb, retryDelay);
      retryDelay = Math.min(retryDelay * 2, 60000);
    }
  });
}

await clearOldSocket();
await restoreHistory();
const server = createServer(client => {
  clients.add(client);
  client.on('error', () => client.destroy());
  client.on('close', () => clients.delete(client));
  send(client, snapshotEvent());
});
server.maxConnections = 128;
server.listen(socketPath, () => {
  publish();
  connectDxWeb();
});
const keepalive = setInterval(() => {
  for (const client of clients) send(client, ': keepalive\n\n');
}, 10000);

function stop() {
  if (stopping) return;
  stopping = true;
  clearTimeout(reconnect);
  clearInterval(keepalive);
  for (const client of clients) client.destroy();
  server.close();
  activeConnection?.terminate();
}

process.on('SIGINT', stop);
process.on('SIGTERM', stop);
