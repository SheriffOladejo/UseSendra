/**
 * Sendra spike relayer — submits smart-account-kit {func,auth}|{xdr} on Stellar testnet.
 * Fee payer: var/testnet-relayer.json (Friendbot-funded). Never expose this secret to the browser.
 *
 * Listens on 127.0.0.1:3015. Nginx proxies /stellar-passkey-relayer.php → this process
 * (path kept for existing spike bundles).
 */
import express from 'express';
import fs from 'fs';
import {
  Keypair,
  Networks,
  Operation,
  TransactionBuilder,
  Transaction,
  xdr,
  rpc,
} from '@stellar/stellar-sdk';

const PORT = Number(process.env.SPIKE_RELAYER_PORT || 3015);
const RPC_URL = process.env.STELLAR_RPC_URL || 'https://soroban-testnet.stellar.org';
const PASSPHRASE = Networks.TESTNET;
const KEY_PATH =
  process.env.SPIKE_RELAYER_KEY_PATH ||
  '/var/www/sendra/wallet/stellar-passkey-spike/var/testnet-relayer.json';

const keyJson = JSON.parse(fs.readFileSync(KEY_PATH, 'utf8'));
const feePayer = Keypair.fromSecret(keyJson.secret);
const server = new rpc.Server(RPC_URL, { allowHttp: false });

const app = express();
app.use(express.json({ limit: '2mb' }));

app.get('/health', (_req, res) => {
  res.json({
    ok: true,
    network: 'testnet',
    feePayer: feePayer.publicKey(),
  });
});

app.options(['/', '/stellar-passkey-relayer.php'], (_req, res) => {
  res.setHeader('Access-Control-Allow-Methods', 'POST, OPTIONS');
  res.setHeader('Access-Control-Allow-Headers', 'Content-Type, X-Client-Name, X-Client-Version');
  res.status(204).end();
});

app.post(['/', '/stellar-passkey-relayer.php'], async (req, res) => {
  try {
    const body = req.body || {};
    let result;
    if (typeof body.xdr === 'string' && body.xdr) {
      result = await submitSignedXdr(body.xdr);
    } else if (typeof body.func === 'string' && Array.isArray(body.auth)) {
      result = await submitFuncAuth(body.func, body.auth);
    } else {
      return res.status(400).json({
        success: false,
        error: "Request must include 'xdr' OR ('func' and 'auth')",
      });
    }
    return res.status(result.success ? 200 : 400).json(result);
  } catch (e) {
    console.error('relayer error', e);
    return res.status(500).json({
      success: false,
      error: e?.message || String(e),
    });
  }
});

async function submitFuncAuth(funcB64, authB64) {
  let func;
  let auth;
  try {
    func = xdr.HostFunction.fromXDR(funcB64, 'base64');
    auth = authB64.map((a) => xdr.SorobanAuthorizationEntry.fromXDR(a, 'base64'));
  } catch (e) {
    return {
      success: false,
      error: `func/auth contains invalid XDR: ${e?.message || e}`,
    };
  }

  const account = await server.getAccount(feePayer.publicKey());
  const tx = new TransactionBuilder(account, {
    fee: '100000',
    networkPassphrase: PASSPHRASE,
  })
    .addOperation(Operation.invokeHostFunction({ func, auth }))
    .setTimeout(90)
    .build();

  const sim = await server.simulateTransaction(tx);
  if (rpc.Api.isSimulationError(sim)) {
    const detail = sim.error || JSON.stringify(sim).slice(0, 1200);
    console.error('simulate error', detail);
    return { success: false, error: `Submission simulation failed: ${detail}` };
  }
  if (rpc.Api.isSimulationRestore(sim)) {
    return {
      success: false,
      error: 'Submission simulation requires restore; fund/restore fee-payer footprint first',
    };
  }

  const assembled = rpc.assembleTransaction(tx, sim).build();
  // Bump resources a bit for flaky testnet
  const sorobanData = assembled.toEnvelope().v1().tx().ext().sorobanData();
  const resources = sorobanData.resources();
  const bumped = xdr.SorobanTransactionData.fromXDR(sorobanData.toXDR());
  bumped.resources().instructions(Math.min(resources.instructions() * 2, 100000000));
  const prepared = TransactionBuilder.cloneFrom(assembled, {
    fee: String(Math.max(Number(sim.minResourceFee || 0) * 2, 500000)),
    sorobanData: bumped,
  }).build();
  prepared.sign(feePayer);

  return sendAndWait(prepared);
}

async function submitSignedXdr(xdrB64) {
  const tx = new Transaction(xdrB64, PASSPHRASE);
  // Fee-bump path not needed for spike custom-deployer; just forward if already signed by fee payer.
  if (!tx.signatures.length) {
    tx.sign(feePayer);
  }
  return sendAndWait(tx);
}

async function sendAndWait(tx) {
  const sent = await server.sendTransaction(tx);
  if (sent.status === 'ERROR') {
    const detail = JSON.stringify(sent.errorResult || sent).slice(0, 1200);
    console.error('send ERROR', detail);
    return { success: false, error: `sendTransaction ERROR: ${detail}`, hash: sent.hash };
  }
  const hash = sent.hash;
  const deadline = Date.now() + 90_000;
  while (Date.now() < deadline) {
    const got = await server.getTransaction(hash);
    if (got.status === 'SUCCESS') {
      return { success: true, hash, status: 'SUCCESS', ledger: got.ledger };
    }
    if (got.status === 'FAILED') {
      return {
        success: false,
        error: `Transaction failed on-chain: ${JSON.stringify(got.resultXdr || got).slice(0, 800)}`,
        hash,
      };
    }
    await new Promise((r) => setTimeout(r, 1500));
  }
  return {
    success: false,
    error: 'Transaction confirmation timed out',
    hash,
  };
}

app.listen(PORT, '127.0.0.1', () => {
  console.log(`stellar-passkey spike relayer on 127.0.0.1:${PORT} feePayer=${feePayer.publicKey()}`);
});
