import {
  Keypair,
  Operation,
  TransactionBuilder,
  nativeToScVal,
  rpc,
} from '@stellar/stellar-sdk';
import {
  authorizeSimpleAccount,
  operatorKeypair,
  passphrase,
  server,
} from './stellarOps.js';

function ledgerTimeout(maxTimeoutSeconds) {
  const seconds = Math.max(30, Number(maxTimeoutSeconds) || 60);
  return Math.ceil(seconds / 5);
}

function assertQuote({ from, asset, payTo, amountStroops }) {
  if (!from || !asset || !payTo) {
    throw new Error('from, asset, and payTo are required');
  }
  let amount;
  try {
    amount = BigInt(amountStroops);
  } catch {
    throw new Error('amountStroops must be an integer');
  }
  if (amount <= 0n) {
    throw new Error('amountStroops must be positive');
  }
  return amount;
}

async function simulateOrThrow(srv, tx) {
  const sim = await srv.simulateTransaction(tx);
  if (rpc.Api.isSimulationError(sim)) {
    const detail = sim.error || JSON.stringify(sim).slice(0, 1500);
    throw new Error(`x402 simulate error: ${detail}`);
  }
  return sim;
}

/**
 * Build a Stellar x402 exact-scheme transfer. Optionally sign Simple Account auth entries.
 * Never submits — the merchant facilitator settles after PAYMENT-SIGNATURE.
 *
 * Source account is the operator G so C payers (no classic sequence) can still build.
 */
export async function buildX402Transfer({
  from,
  asset,
  payTo,
  amountStroops,
  maxTimeoutSeconds,
  userSecret,
}) {
  const amount = assertQuote({ from, asset, payTo, amountStroops });
  const srv = server();
  const opKp = operatorKeypair();
  const account = await srv.getAccount(opKp.publicKey());
  const timeout = Math.max(30, Number(maxTimeoutSeconds) || 60);

  const unsigned = new TransactionBuilder(account, {
    fee: '100000',
    networkPassphrase: passphrase(),
  })
    .addOperation(
      Operation.invokeContractFunction({
        contract: asset,
        function: 'transfer',
        args: [
          nativeToScVal(from, { type: 'address' }),
          nativeToScVal(payTo, { type: 'address' }),
          nativeToScVal(amount, { type: 'i128' }),
        ],
      }),
    )
    .setTimeout(timeout)
    .build();

  let sim = await simulateOrThrow(srv, unsigned);
  const latest = await srv.getLatestLedger();
  const validUntil = latest.sequence + ledgerTimeout(timeout);
  const secret = String(userSecret || '').trim();

  if (!secret) {
    const assembled = rpc.assembleTransaction(unsigned, sim).build();
    return {
      transaction: assembled.toXDR(),
      valid_until_ledger: validUntil,
      latest_ledger: latest.sequence,
      signed: false,
    };
  }

  const userKp = Keypair.fromSecret(secret);
  const signedAuth = [];
  for (const entry of sim.result?.auth ?? []) {
    signedAuth.push(await authorizeSimpleAccount(entry, userKp, validUntil, passphrase()));
  }
  unsigned.operations[0].auth = signedAuth;

  const signedOnce = rpc.assembleTransaction(unsigned, sim).build();
  signedOnce.operations[0].auth = signedAuth;
  sim = await simulateOrThrow(srv, signedOnce);

  const assembled = rpc.assembleTransaction(signedOnce, sim).build();
  assembled.operations[0].auth = signedAuth;

  return {
    transaction: assembled.toXDR(),
    valid_until_ledger: validUntil,
    latest_ledger: latest.sequence,
    signed: true,
  };
}
