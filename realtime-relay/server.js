/**
 * CodeSync Dumb WebSocket Relay Server (Node.js + ws)
 * - Xac thuc JWT (HS256) do PHP MVC cap phat (Stateless, khong can truy van MySQL).
 * - Trung chuyen goi tin CRDT (insert/delete) co lap theo tung room_code.
 * - Kiem tra quyen ghi (owner/editor duoc phep sua; viewer chi duoc xem).
 * - Cung cap GET /health de Admin Dashboard kiem tra trang thai he thong.
 */
'use strict';

const http = require('http');
const crypto = require('crypto');
const { URL } = require('url');
const { WebSocketServer, WebSocket } = require('ws');

const PORT = Number(process.env.RELAY_PORT || 8765);
const HOST = process.env.RELAY_HOST || '0.0.0.0';
const JWT_SECRET =
  process.env.JWT_SECRET || 'codesync_is207_super_secret_key_change_in_prod_2026';

const startedAt = Date.now();
const rooms = new Map(); // roomCode -> { clients: Set<ws>, baseSnapshot: string, initialized: boolean, packetHistory: string[] }

function base64UrlToBuffer(str) {
  let b64 = str.replace(/-/g, '+').replace(/_/g, '/');
  const pad = b64.length % 4;
  if (pad) b64 += '='.repeat(4 - pad);
  return Buffer.from(b64, 'base64');
}

function verifyJwt(token) {
  if (!token || typeof token !== 'string') return null;
  const parts = token.split('.');
  if (parts.length !== 3) return null;

  const [headerB64, payloadB64, sigB64] = parts;
  let header;
  let payload;
  try {
    header = JSON.parse(base64UrlToBuffer(headerB64).toString('utf8'));
    payload = JSON.parse(base64UrlToBuffer(payloadB64).toString('utf8'));
  } catch (_) {
    return null;
  }

  if (!header || header.alg !== 'HS256') return null;

  const expectedSig = crypto
    .createHmac('sha256', JWT_SECRET)
    .update(`${headerB64}.${payloadB64}`)
    .digest();
  const actualSig = base64UrlToBuffer(sigB64);

  if (expectedSig.length !== actualSig.length) return null;
  if (!crypto.timingSafeEqual(expectedSig, actualSig)) return null;

  const nowSec = Math.floor(Date.now() / 1000);
  if (payload.exp && nowSec >= Number(payload.exp)) {
    return null;
  }
  if (!payload.room_code) return null;

  return payload;
}

function getOrCreateRoom(roomCode) {
  const key = String(roomCode).toLowerCase();
  if (!rooms.has(key)) {
    rooms.set(key, {
      clients: new Set(),
      baseSnapshot: '',
      initialized: false,
      packetHistory: [],
    });
  }
  return rooms.get(key);
}

function buildMembersList(room) {
  const seen = new Map();
  for (const client of room.clients) {
    if (client.readyState === WebSocket.OPEN && client.meta) {
      seen.set(client.meta.sub + ':' + client.meta.name, {
        name: client.meta.name,
        permission: client.meta.permission,
      });
    }
  }
  return Array.from(seen.values());
}

function broadcastPresence(room, roomCode) {
  const msg = JSON.stringify({
    relay_cmd: 'presence',
    room_code: roomCode,
    members: buildMembersList(room),
  });
  for (const peer of room.clients) {
    if (peer.readyState === WebSocket.OPEN) {
      peer.send(msg);
    }
  }
}

const server = http.createServer((req, res) => {
  res.setHeader('Access-Control-Allow-Origin', '*');
  res.setHeader('Access-Control-Allow-Methods', 'GET, OPTIONS');

  if (req.method === 'OPTIONS') {
    res.writeHead(204);
    res.end();
    return;
  }

  const parsedUrl = new URL(req.url || '/', `http://${req.headers.host || 'localhost'}`);
  if (parsedUrl.pathname === '/health') {
    let totalConnections = 0;
    for (const r of rooms.values()) {
      totalConnections += r.clients.size;
    }
    res.writeHead(200, { 'Content-Type': 'application/json; charset=utf-8' });
    res.end(
      JSON.stringify({
        status: 'ok',
        service: 'CodeSync Dumb WebSocket Relay',
        uptime_sec: Math.floor((Date.now() - startedAt) / 1000),
        active_rooms: rooms.size,
        total_connections: totalConnections,
      })
    );
    return;
  }

  res.writeHead(200, { 'Content-Type': 'text/plain; charset=utf-8' });
  res.end('CodeSync WebSocket Relay is running. Connect via /ws?token=<JWT>\n');
});

const wss = new WebSocketServer({ noServer: true });

server.on('upgrade', (request, socket, head) => {
  const parsedUrl = new URL(request.url || '/', `http://${request.headers.host || 'localhost'}`);
  if (parsedUrl.pathname !== '/ws') {
    socket.destroy();
    return;
  }

  wss.handleUpgrade(request, socket, head, (ws) => {
    const token = parsedUrl.searchParams.get('token') || '';
    const claims = verifyJwt(token);
    if (!claims) {
      ws.close(4001, 'Invalid or expired JWT token');
      return;
    }

    const roomCode = String(claims.room_code).toLowerCase();
    ws.meta = {
      sub: String(claims.sub || claims.name || 'anon'),
      name: String(claims.name || 'Anonymous'),
      permission: String(claims.permission || 'viewer'),
      roomCode,
    };

    wss.emit('connection', ws, request);
  });
});

wss.on('connection', (ws) => {
  const { roomCode, name, permission } = ws.meta;
  const room = getOrCreateRoom(roomCode);
  room.clients.add(ws);

  console.log(`[RELAY:${roomCode}] + '${name}' (${permission}) joined. Peers=${room.clients.size}`);
  broadcastPresence(room, roomCode);

  ws.on('message', (data) => {
    const rawText = data.toString('utf8');
    let parsed;
    try {
      parsed = JSON.parse(rawText);
    } catch (_) {
      return;
    }

    // 1. Sync request from client (new joiner or reconnect after offline)
    if (parsed.relay_cmd === 'sync') {
      const fromOffset = Math.max(0, Number(parsed.from_offset || 0));
      const missed = room.packetHistory.slice(fromOffset);
      ws.send(
        JSON.stringify({
          relay_cmd: 'sync_batch',
          room_code: roomCode,
          initialized: room.initialized,
          base_snapshot: room.baseSnapshot,
          current_offset: room.packetHistory.length,
          packets: missed,
        })
      );
      return;
    }

    // 2. Initialize base snapshot if room is brand new in relay RAM
    if (parsed.relay_cmd === 'init_snapshot') {
      if (permission === 'viewer') return;
      if (!room.initialized && room.packetHistory.length === 0) {
        room.baseSnapshot = String(parsed.text || '');
        room.initialized = true;
      }
      return;
    }

    // 3. Reset room snapshot (when owner/editor restores a previous Snapshot from MySQL)
    if (parsed.relay_cmd === 'reset_snapshot') {
      if (permission === 'viewer') {
        ws.send(
          JSON.stringify({
            relay_cmd: 'error',
            message: 'Bạn chỉ có quyền Xem, không thể khôi phục Snapshot.',
          })
        );
        return;
      }
      room.baseSnapshot = String(parsed.text || '');
      room.packetHistory = [];
      room.initialized = true;

      const resetMsg = JSON.stringify({
        relay_cmd: 'base_reset',
        room_code: roomCode,
        base_snapshot: room.baseSnapshot,
        current_offset: 0,
        actor: name,
      });
      for (const peer of room.clients) {
        if (peer.readyState === WebSocket.OPEN) {
          peer.send(resetMsg);
        }
      }
      return;
    }

    // 4. CRDT operation (insert / delete)
    if (parsed.action === 'insert' || parsed.action === 'delete') {
      if (permission === 'viewer') {
        ws.send(
          JSON.stringify({
            relay_cmd: 'error',
            message: 'Quyền Viewer không được phép chỉnh sửa nội dung.',
          })
        );
        return;
      }

      if (!room.initialized) {
        room.initialized = true;
      }

      const seqId = room.packetHistory.length + 1;
      room.packetHistory.push(rawText);

      const envelope = JSON.stringify({
        relay_seq: seqId,
        room_code: roomCode,
        payload: parsed,
      });

      for (const peer of room.clients) {
        if (peer !== ws && peer.readyState === WebSocket.OPEN) {
          peer.send(envelope);
        }
      }

      ws.send(
        JSON.stringify({
          relay_cmd: 'ack',
          relay_seq: seqId,
        })
      );
    }
  });

  ws.on('close', () => {
    room.clients.delete(ws);
    console.log(`[RELAY:${roomCode}] - '${name}' left. Peers=${room.clients.size}`);
    if (room.clients.size === 0 && room.packetHistory.length === 0) {
      rooms.delete(roomCode);
    } else {
      broadcastPresence(room, roomCode);
    }
  });
});

server.listen(PORT, HOST, () => {
  console.log('==============================================================');
  console.log(`  CODESYNC DUMB WEBSOCKET RELAY LISTENING ON ws://${HOST}:${PORT}/ws`);
  console.log(`  Health check endpoint: http://${HOST}:${PORT}/health`);
  console.log('==============================================================');
});
