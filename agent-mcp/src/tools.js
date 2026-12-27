const API_BASE = (process.env.SENDRA_AGENT_API_BASE || 'https://api.usesendra.com/v1').replace(/\/$/, '');

export const TOOLS = [
  {
    name: 'sendra_whoami',
    description:
      'Return this agent name, modes, spend policy, remaining daily budget, approved merchants, and agent wallet. Never ask the user for a passkey in chat.',
    inputSchema: { type: 'object', properties: {}, additionalProperties: false },
  },
  {
    name: 'sendra_balances',
    description: 'Owner wallet balances plus this agent autonomous wallet balance.',
    inputSchema: { type: 'object', properties: {}, additionalProperties: false },
  },
  {
    name: 'sendra_addresses',
    description: 'Owner receive addresses and this agent wallet address.',
    inputSchema: { type: 'object', properties: {}, additionalProperties: false },
  },
  {
    name: 'sendra_list_merchants',
    description: 'Approved merchant allowlist for this agent: Stellar wallets and https domains. x402 pays to a domain require the live URL host to match.',
    inputSchema: { type: 'object', properties: {}, additionalProperties: false },
  },
  {
    name: 'sendra_send',
    description:
      'Propose or execute a Stellar USDC/USDT payment. Default mode is passkey: the owner must tap WhatsApp Authenticate and confirm with Face ID. Use mode=autonomous only if the owner enabled it and the agent wallet is funded. Always set idempotency_key. Recipient must be an approved merchant wallet. Domain allowlisting does not apply to direct sends.',
    inputSchema: {
      type: 'object',
      required: ['amount', 'recipient', 'purpose'],
      properties: {
        amount: { type: 'string', description: 'Decimal Stellar amount, up to 7 places, e.g. 1.00 or 0.001' },
        recipient: { type: 'string', description: 'Stellar G/C address or Sendra phone' },
        purpose: { type: 'string' },
        currency: { type: 'string', enum: ['USDC', 'USDT'] },
        mode: { type: 'string', enum: ['passkey', 'autonomous'] },
        idempotency_key: { type: 'string' },
      },
    },
  },
  {
    name: 'sendra_send_naira',
    description:
      'Propose a Nigerian naira bank payout. Always passkey: the owner must tap WhatsApp Authenticate and confirm with Face ID. Amounts with kobo are rounded up to the next whole naira, so 15115.43 becomes 15116. Pass account, bank, and purpose. Optional merchant_url is checked against approved domains when the allowlist is on. Always set idempotency_key.',
    inputSchema: {
      type: 'object',
      required: ['amount', 'account', 'bank', 'purpose'],
      properties: {
        amount: { type: 'string', description: 'Naira amount, e.g. 15115.43 or 15116. Decimals are rounded up.' },
        account: { type: 'string', description: '10-digit Nigerian account number' },
        bank: { type: 'string', description: 'Bank name, e.g. OPay, GTBank, Paystack-Titan' },
        purpose: { type: 'string' },
        currency: { type: 'string', enum: ['USDC', 'USDT'], description: 'Owner Stellar asset used to fund the payout. Default USDC.' },
        merchant_url: { type: 'string', description: 'https checkout URL, e.g. https://chowdeck.com/store/checkout' },
        idempotency_key: { type: 'string' },
      },
    },
  },
  {
    name: 'sendra_quote_x402',
    description:
      'Fetch a public https x402 URL and return the payment quote (amount, payTo, network) without paying.',
    inputSchema: {
      type: 'object',
      required: ['url'],
      properties: {
        url: { type: 'string', description: 'https URL that returns HTTP 402' },
      },
    },
  },
  {
    name: 'sendra_pay_x402',
    description:
      'Pay an x402 resource with Stellar USDC. Prefer passing the https url; Sendra fetches the 402 over TLS, checks the live host, signs the Stellar auth entry, and retries with PAYMENT-SIGNATURE. Same passkey vs autonomous rules as sendra_send. Always set idempotency_key. Either payTo must be an approved wallet, or the live https host must match an approved merchant domain.',
    inputSchema: {
      type: 'object',
      properties: {
        url: { type: 'string', description: 'https x402 resource URL, e.g. https://stellar.org/x402-demo/api/protected/mainnet' },
        amount: { type: 'string', description: 'USDC decimal from the 402 quote, e.g. 0.01 or 0.001' },
        pay_to: { type: 'string' },
        resource: { type: 'string' },
        purpose: { type: 'string' },
        mode: { type: 'string', enum: ['passkey', 'autonomous'] },
        idempotency_key: { type: 'string' },
      },
    },
  },
  {
    name: 'sendra_get_intent',
    description: 'Poll a payment intent by id.',
    inputSchema: {
      type: 'object',
      required: ['intent_id'],
      properties: { intent_id: { type: 'string' } },
    },
  },
  {
    name: 'sendra_wait_intent',
    description:
      'Poll until the intent is completed, failed, cancelled, or expired. For passkey mode, tell the owner to approve on WhatsApp.',
    inputSchema: {
      type: 'object',
      required: ['intent_id'],
      properties: {
        intent_id: { type: 'string' },
        timeout_ms: { type: 'number' },
      },
    },
  },
  {
    name: 'sendra_cancel_intent',
    description: 'Cancel a pending passkey intent.',
    inputSchema: {
      type: 'object',
      required: ['intent_id'],
      properties: { intent_id: { type: 'string' } },
    },
  },
  {
    name: 'sendra_notify_owner',
    description: 'Re-ping the owner on WhatsApp after they open the chat (needs_user_open_chat).',
    inputSchema: {
      type: 'object',
      required: ['intent_id'],
      properties: { intent_id: { type: 'string' } },
    },
  },
];

async function agentFetch(apiKey, path, init = {}) {
  const res = await fetch(`${API_BASE}${path}`, {
    ...init,
    headers: {
      Authorization: `Bearer ${apiKey}`,
      'Content-Type': 'application/json',
      ...(init.headers || {}),
    },
  });
  const body = await res.json().catch(() => ({}));
  if (!res.ok) {
    const err = new Error(body.error || res.statusText);
    err.code = body.code;
    err.status = res.status;
    err.body = body;
    throw err;
  }
  return body;
}

function textResult(data) {
  return {
    content: [{ type: 'text', text: JSON.stringify(data, null, 2) }],
  };
}

function errorResult(err) {
  return {
    isError: true,
    content: [
      {
        type: 'text',
        text: JSON.stringify(
          { error: err.message, code: err.code || null, status: err.status || null },
          null,
          2
        ),
      },
    ],
  };
}

export async function callTool(apiKey, name, args = {}) {
  if (!apiKey) {
    return errorResult(new Error('Missing agent API key'));
  }
  try {
    if (name === 'sendra_whoami') return textResult(await agentFetch(apiKey, '/me'));
    if (name === 'sendra_balances') return textResult(await agentFetch(apiKey, '/balances'));
    if (name === 'sendra_addresses') return textResult(await agentFetch(apiKey, '/addresses'));
    if (name === 'sendra_list_merchants') return textResult(await agentFetch(apiKey, '/merchants'));
    if (name === 'sendra_send') {
      const idem = args.idempotency_key || `mcp-${Date.now()}`;
      return textResult(
        await agentFetch(apiKey, '/intents/send', {
          method: 'POST',
          headers: { 'Idempotency-Key': idem },
          body: JSON.stringify({
            amount: args.amount,
            recipient: args.recipient,
            purpose: args.purpose,
            currency: args.currency || 'USDC',
            chain: 'stellar',
            mode: args.mode || 'passkey',
            idempotency_key: idem,
          }),
        })
      );
    }
    if (name === 'sendra_send_naira') {
      const idem = args.idempotency_key || `mcp-naira-${Date.now()}`;
      return textResult(
        await agentFetch(apiKey, '/intents/naira', {
          method: 'POST',
          headers: { 'Idempotency-Key': idem },
          body: JSON.stringify({
            amount: args.amount,
            account: args.account,
            bank: args.bank,
            purpose: args.purpose,
            currency: args.currency || 'USDC',
            merchant_url: args.merchant_url,
            mode: 'passkey',
            idempotency_key: idem,
          }),
        })
      );
    }
    if (name === 'sendra_quote_x402') {
      const url = encodeURIComponent(args.url || '');
      return textResult(await agentFetch(apiKey, `/x402?url=${url}`));
    }
    if (name === 'sendra_pay_x402') {
      const idem = args.idempotency_key || `mcp-x402-${Date.now()}`;
      const resource = args.url || args.resource;
      return textResult(
        await agentFetch(apiKey, '/intents/x402', {
          method: 'POST',
          headers: { 'Idempotency-Key': idem },
          body: JSON.stringify({
            amount: args.amount,
            pay_to: args.pay_to,
            resource,
            url: args.url,
            purpose: args.purpose,
            currency: 'USDC',
            mode: args.mode || 'passkey',
            idempotency_key: idem,
          }),
        })
      );
    }
    if (name === 'sendra_get_intent') {
      return textResult(await agentFetch(apiKey, `/intents/${encodeURIComponent(args.intent_id)}`));
    }
    if (name === 'sendra_wait_intent') {
      const timeout = Number(args.timeout_ms || 180000);
      const start = Date.now();
      for (;;) {
        const intent = await agentFetch(apiKey, `/intents/${encodeURIComponent(args.intent_id)}`);
        if (['completed', 'failed', 'cancelled', 'expired'].includes(intent.status)) {
          return textResult(intent);
        }
        if (Date.now() - start > timeout) {
          return textResult({ timeout: true, intent });
        }
        await new Promise((r) => setTimeout(r, 2000));
      }
    }
    if (name === 'sendra_cancel_intent') {
      return textResult(
        await agentFetch(apiKey, `/intents/${encodeURIComponent(args.intent_id)}/cancel`, {
          method: 'POST',
          body: '{}',
        })
      );
    }
    if (name === 'sendra_notify_owner') {
      return textResult(
        await agentFetch(apiKey, `/intents/${encodeURIComponent(args.intent_id)}/notify`, {
          method: 'POST',
          body: '{}',
        })
      );
    }
    return errorResult(new Error(`Unknown tool ${name}`));
  } catch (err) {
    return errorResult(err);
  }
}

export async function handleRpc(apiKey, msg) {
  if (!msg || msg.jsonrpc !== '2.0') {
    return { jsonrpc: '2.0', id: msg?.id ?? null, error: { code: -32600, message: 'Invalid Request' } };
  }
  const { id, method, params } = msg;
  if (method === 'initialize') {
    return {
      jsonrpc: '2.0',
      id,
      result: {
        protocolVersion: '2024-11-05',
        capabilities: { tools: {} },
        serverInfo: { name: 'sendra-agent-mcp', version: '1.0.0' },
      },
    };
  }
  if (method === 'notifications/initialized' || method === 'initialized') {
    return null;
  }
  if (method === 'ping') {
    return { jsonrpc: '2.0', id, result: {} };
  }
  if (method === 'tools/list') {
    return { jsonrpc: '2.0', id, result: { tools: TOOLS } };
  }
  if (method === 'tools/call') {
    const result = await callTool(apiKey, params?.name, params?.arguments || {});
    return { jsonrpc: '2.0', id, result };
  }
  return { jsonrpc: '2.0', id, error: { code: -32601, message: `Method not found: ${method}` } };
}

export function bearerFrom(header) {
  const h = String(header || '');
  const m = h.match(/^Bearer\s+(\S+)$/i);
  return m ? m[1] : '';
}
