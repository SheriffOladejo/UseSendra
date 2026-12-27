import http from 'node:http';
import { bearerFrom, handleRpc } from './tools.js';

const PORT = Number(process.env.AGENT_MCP_PORT || 3004);

function send(res, status, body, extra = {}) {
  const json = typeof body === 'string' ? body : JSON.stringify(body);
  res.writeHead(status, {
    'Content-Type': 'application/json; charset=utf-8',
    'Cache-Control': 'no-store',
    'Access-Control-Allow-Origin': '*',
    'Access-Control-Allow-Headers': 'Content-Type, Authorization, Accept, Mcp-Session-Id',
    'Access-Control-Allow-Methods': 'GET, POST, OPTIONS',
    ...extra,
  });
  res.end(json);
}

const server = http.createServer(async (req, res) => {
  const url = new URL(req.url || '/', `http://${req.headers.host || 'localhost'}`);
  if (req.method === 'OPTIONS') {
    send(res, 204, '');
    return;
  }
  if (url.pathname === '/health') {
    send(res, 200, { status: 'ok', service: 'sendra-agent-mcp' });
    return;
  }
  if (url.pathname !== '/mcp' && url.pathname !== '/') {
    send(res, 404, { error: 'Not found' });
    return;
  }
  if (req.method === 'GET') {
    send(res, 405, { error: 'Use POST Streamable HTTP MCP' });
    return;
  }
  if (req.method !== 'POST') {
    send(res, 405, { error: 'Method not allowed' });
    return;
  }

  const apiKey = bearerFrom(req.headers.authorization);
  if (!apiKey.startsWith('sak_')) {
    send(res, 401, { error: 'Unauthorized' });
    return;
  }
  try {
    const probe = await fetch(`${(process.env.SENDRA_AGENT_API_BASE || 'https://api.usesendra.com/v1').replace(/\/$/, '')}/me`, {
      headers: { Authorization: `Bearer ${apiKey}` },
    });
    if (!probe.ok) {
      send(res, 401, { error: 'Unauthorized' });
      return;
    }
  } catch {
    send(res, 502, { error: 'Agent API unreachable' });
    return;
  }

  const chunks = [];
  for await (const chunk of req) chunks.push(chunk);
  let msg;
  try {
    msg = JSON.parse(Buffer.concat(chunks).toString('utf8') || '{}');
  } catch {
    send(res, 400, { jsonrpc: '2.0', error: { code: -32700, message: 'Parse error' }, id: null });
    return;
  }

  const messages = Array.isArray(msg) ? msg : [msg];
  const out = [];
  for (const item of messages) {
    const reply = await handleRpc(apiKey, item);
    if (reply) out.push(reply);
  }
  if (out.length === 0) {
    res.writeHead(202, { 'Cache-Control': 'no-store' });
    res.end();
    return;
  }
  send(res, 200, Array.isArray(msg) ? out : out[0]);
});

server.listen(PORT, '127.0.0.1', () => {
  console.log(`sendra-agent-mcp listening on 127.0.0.1:${PORT}`);
});
