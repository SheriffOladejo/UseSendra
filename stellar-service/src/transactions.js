import { Router } from 'express';
import { decryptKey } from './keyManager.js';
import { classicPoolPayment, gaslessTransfer, poolTransferToC, submitSponsoredSoroban } from './stellarOps.js';
import { buildX402Transfer } from './x402.js';

export const transactionRoutes = Router();

transactionRoutes.post('/execute-gasless', async (req, res) => {
  const {
    sender_address,
    encrypted_private_key,
    encrypted_stellar_private_key,
    recipient,
    amount,
    currency,
    memo,
    memo_type,
  } = req.body || {};

  const enc = encrypted_stellar_private_key || encrypted_private_key;
  if (!sender_address || !enc || !recipient || !amount) {
    res.status(400).json({
      success: false,
      error: 'sender_address, encrypted key, recipient, and amount are required',
    });
    return;
  }

  try {
    const userSecret = decryptKey(enc);
    const out = await gaslessTransfer({
      cAddress: sender_address,
      userSecret,
      dest: recipient,
      amount,
      currency: currency || 'USDC',
      memoType: memo_type || undefined,
      memo: memo || undefined,
    });
    res.json({
      success: true,
      tx_hash: out.tx_hash,
      explorer_url: out.explorer_url,
    });
  } catch (e) {
    console.error('[transactions/execute-gasless]', e);
    res.status(500).json({ success: false, error: e.message || String(e) });
  }
});

transactionRoutes.post('/sweep-to-c', async (req, res) => {
  const { recipient, amount, currency } = req.body || {};
  if (!recipient || !amount) {
    res.status(400).json({ success: false, error: 'recipient and amount are required' });
    return;
  }
  try {
    const out = await poolTransferToC({
      destC: recipient,
      amount,
      currency: currency || 'USDC',
    });
    res.json({ success: true, tx_hash: out.tx_hash, explorer_url: out.explorer_url });
  } catch (e) {
    console.error('[transactions/sweep-to-c]', e);
    res.status(500).json({ success: false, error: e.message || String(e) });
  }
});

/**
 * Classic G→G payment with memo (hop-2 for passkey memo sends).
 * Body: { recipient, amount, currency?, memo?, memo_type? }
 */
transactionRoutes.post('/classic-payment', async (req, res) => {
  const { recipient, amount, currency, memo, memo_type } = req.body || {};
  if (!recipient || !amount) {
    res.status(400).json({ success: false, error: 'recipient and amount are required' });
    return;
  }
  try {
    const out = await classicPoolPayment({
      dest: recipient,
      amount,
      currency: currency || 'USDC',
      memoType: memo_type || undefined,
      memo: memo || undefined,
    });
    res.json({
      success: true,
      tx_hash: out.tx_hash,
      explorer_url: out.explorer_url,
      memo_attached: out.memo_attached,
    });
  } catch (e) {
    console.error('[transactions/classic-payment]', e);
    const msg = e.message || String(e);
    const status = /memo|destination must be|need |Invalid/i.test(msg) ? 400 : 500;
    res.status(status).json({ success: false, error: msg });
  }
});

/**
 * Passkey / smart-account-kit fee sponsorship.
 * Body: { func: base64 HostFunction XDR, auth: base64 SorobanAuthorizationEntry[] }
 * Operator G pays fees; auth must already be signed (WebAuthn / shared deployer).
 */
/**
 * Unsigned Stellar x402 exact transfer (simulate + assemble, no submit).
 * Body: { from, asset, payTo, amountStroops, maxTimeoutSeconds? }
 */
transactionRoutes.post('/x402-prepare', async (req, res) => {
  const { from, asset, payTo, amountStroops, amount_stroops, maxTimeoutSeconds, max_timeout_seconds } = req.body || {};
  try {
    const out = await buildX402Transfer({
      from,
      asset,
      payTo: payTo || req.body?.pay_to,
      amountStroops: amountStroops || amount_stroops,
      maxTimeoutSeconds: maxTimeoutSeconds || max_timeout_seconds,
    });
    res.json({ success: true, ...out });
  } catch (e) {
    console.error('[transactions/x402-prepare]', e);
    const msg = e.message || String(e);
    const status = /required|must be|simulate/i.test(msg) ? 400 : 500;
    res.status(status).json({ success: false, error: msg });
  }
});

/**
 * Sign Stellar x402 auth entries with a Simple Account custodial key. Does not submit.
 * Body: { from, encrypted_stellar_private_key, asset, payTo, amountStroops, maxTimeoutSeconds? }
 */
transactionRoutes.post('/x402-sign', async (req, res) => {
  const {
    from,
    sender_address,
    encrypted_private_key,
    encrypted_stellar_private_key,
    asset,
    payTo,
    amountStroops,
    amount_stroops,
    maxTimeoutSeconds,
    max_timeout_seconds,
  } = req.body || {};
  const enc = encrypted_stellar_private_key || encrypted_private_key;
  const payer = from || sender_address;
  if (!payer || !enc) {
    res.status(400).json({
      success: false,
      error: 'from and encrypted key are required',
    });
    return;
  }
  try {
    const out = await buildX402Transfer({
      from: payer,
      asset,
      payTo: payTo || req.body?.pay_to,
      amountStroops: amountStroops || amount_stroops,
      maxTimeoutSeconds: maxTimeoutSeconds || max_timeout_seconds,
      userSecret: decryptKey(enc),
    });
    res.json({ success: true, ...out });
  } catch (e) {
    console.error('[transactions/x402-sign]', e);
    const msg = e.message || String(e);
    const status = /required|must be|simulate|decrypt/i.test(msg) ? 400 : 500;
    res.status(status).json({ success: false, error: msg });
  }
});

transactionRoutes.post('/submit-func-auth', async (req, res) => {
  const { func, auth, memo, memo_type } = req.body || {};
  if (typeof func !== 'string' || !Array.isArray(auth)) {
    res.status(400).json({
      success: false,
      error: "Request must include 'func' (string) and 'auth' (array)",
    });
    return;
  }
  try {
    const out = await submitSponsoredSoroban({
      func,
      auth,
      memoType: memo_type || undefined,
      memo: memo || undefined,
    });
    res.json({
      success: true,
      hash: out.hash,
      tx_hash: out.tx_hash,
      explorer_url: out.explorer_url,
    });
  } catch (e) {
    console.error('[transactions/submit-func-auth]', e);
    const msg = e.message || String(e);
    const status = /allowlisted|invalid XDR|Unsupported host|required|memo/i.test(msg) ? 400 : 500;
    res.status(status).json({ success: false, error: msg });
  }
});
