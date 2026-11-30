import { SmartAccountKit, MemoryStorage } from 'smart-account-kit';

function makeKit(cfg, storage) {
  return new SmartAccountKit({
    rpcUrl: cfg.rpcUrl,
    networkPassphrase: cfg.networkPassphrase,
    accountWasmHash: cfg.accountWasmHash,
    webauthnVerifierAddress: cfg.webauthnVerifierAddress,
    relayerUrl: cfg.relayerUrl,
    storage,
    rpId: cfg.rpId || (typeof location !== 'undefined' ? location.hostname : 'usesendra.com'),
    rpName: cfg.rpName || 'Sendra',
    timeoutInSeconds: 90,
  });
}

function sacForCurrency(ctx) {
  const c = String(ctx.currency || 'USDC').toUpperCase();
  if (c === 'USDT' || c === 'USDT0') {
    const id = String(ctx.usdtSac || '').trim();
    if (!id) throw new Error('USDT on Stellar is not configured');
    return id;
  }
  const id = String(ctx.usdcSac || '').trim();
  if (!id) throw new Error('USDC on Stellar is not configured');
  return id;
}

function toUint8Array(value) {
  if (!value) return null;
  if (value instanceof Uint8Array) return value;
  if (Array.isArray(value)) return new Uint8Array(value);
  if (typeof value === 'object' && value.type === 'Buffer' && Array.isArray(value.data)) {
    return new Uint8Array(value.data);
  }
  return null;
}

/**
 * Load server-persisted birth into in-memory kit storage.
 * Confirm must not depend on IndexedDB (WhatsApp / Safari often have an empty DB).
 */
async function seedCredentialFromRecord(storage, ctx) {
  const rec = ctx.credentialRecord;
  if (!rec || typeof rec !== 'object') {
    throw new Error('Stellar passkey birth data missing on server. Re-run passkey setup or contact support.');
  }

  const credentialId = String(rec.credentialId || rec.id || ctx.credentialId || '').trim();
  const contractId = String(rec.contractId || ctx.sender || '').trim();
  const birthWasmHash = String(rec.birthWasmHash || '').trim().toLowerCase();
  const creationTransactionHash = String(rec.creationTransactionHash || '').trim().toLowerCase();
  const birthConstructorArgsHash = String(rec.birthConstructorArgsHash || '').trim().toLowerCase();
  const creationLedger = Number(rec.creationLedger);
  if (!credentialId || !contractId || !birthWasmHash || !creationTransactionHash
      || !birthConstructorArgsHash || !Number.isSafeInteger(creationLedger) || creationLedger < 1) {
    throw new Error(
      'Stellar passkey birth provenance is incomplete on server. '
      + 'Re-run Stellar passkey setup or contact support to backfill.',
    );
  }

  const publicKey = toUint8Array(rec.publicKey);
  if (!publicKey) {
    throw new Error('Stellar passkey public key missing from stored credential');
  }

  await storage.save({
    credentialId,
    contractId,
    publicKey,
    nickname: rec.nickname || 'sendra-key',
    createdAt: Number(rec.createdAt) || Date.now(),
    isPrimary: rec.isPrimary !== false,
    deploymentStatus: 'deployed',
    deploymentError: undefined,
    birthWasmHash,
    creationTransactionHash,
    creationLedger,
    birthConstructorArgsHash,
    deploymentTransactionHash: String(rec.deploymentTransactionHash || creationTransactionHash).toLowerCase(),
  });
}

/**
 * Connect passkey wallet and transfer USDC or USDT (human units; kit resolves SAC decimals).
 */
export async function signStellarUsdcTransfer(ctx) {
  const storage = new MemoryStorage();
  await seedCredentialFromRecord(storage, ctx);
  const kit = makeKit(ctx, storage);
  const connected = await kit.connectWallet({
    prompt: true,
    ...(ctx.credentialId ? { credentialId: ctx.credentialId } : {}),
    ...(ctx.sender ? { contractId: ctx.sender } : {}),
  });
  if (!connected) {
    throw new Error('Could not unlock Stellar passkey wallet');
  }
  const contractId = kit.contractId || connected.contractId || ctx.sender;
  if (
    ctx.sender
    && String(contractId).toUpperCase() !== String(ctx.sender).toUpperCase()
  ) {
    throw new Error('Passkey does not match the Stellar passkey wallet on file.');
  }

  const amount = Number(ctx.amount);
  if (!Number.isFinite(amount) || amount <= 0) {
    throw new Error('Invalid transfer amount');
  }

  const sac = sacForCurrency(ctx);
  const result = await kit.transfer(sac, ctx.recipient, amount, {
    forceMethod: 'relayer',
  });
  if (!result.success) {
    throw new Error(result.error?.message || `Transfer failed [${result.error?.code}]`);
  }
  return { txHash: result.hash, hash: result.hash };
}

window.SendraStellarPasskeyConfirm = { signStellarUsdcTransfer };
