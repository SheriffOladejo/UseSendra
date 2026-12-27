import readline from 'node:readline';
import { handleRpc } from './tools.js';

const apiKey = process.env.SENDRA_AGENT_API_KEY || '';

const rl = readline.createInterface({ input: process.stdin, crlfDelay: Infinity });
rl.on('line', async (line) => {
  const trimmed = line.trim();
  if (!trimmed) return;
  let msg;
  try {
    msg = JSON.parse(trimmed);
  } catch {
    process.stdout.write(JSON.stringify({ jsonrpc: '2.0', id: null, error: { code: -32700, message: 'Parse error' } }) + '\n');
    return;
  }
  const reply = await handleRpc(apiKey, msg);
  if (reply) process.stdout.write(JSON.stringify(reply) + '\n');
});
