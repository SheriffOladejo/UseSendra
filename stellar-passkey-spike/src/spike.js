/**
 * Sendra Stellar passkey spike — OpenZeppelin Smart Account via smart-account-kit.
 * Testnet only. Uses the shared SDF fee-sponsor relayer proxy.
 */
import { SmartAccountKit, IndexedDBStorage } from 'smart-account-kit';

const CONFIG = {
  rpcUrl: 'https://soroban-testnet.stellar.org',
  networkPassphrase: 'Test SDF Network ; September 2015',
  accountWasmHash: 'c514d35ea67eaea9bfc1fb3327854c0c06111bc1ddebd4fe217c504c1004b9e1',
  webauthnVerifierAddress: 'CC7EKIHQP3TN4CARQDND6CEOY2UXLWWC2X5GHTD5NLAT7BG5GPZIOM3F',
  nativeTokenContract: 'CDLZFC3SYJYDZT7K67VZ75HPJVIEUVNIXF47ZG2FB2RMQQVU2HHGCYSC',
  relayerUrl: (typeof location !== 'undefined' ? location.origin : 'https://usesendra.com') + '/stellar-passkey-relayer.php',
  rpId: typeof location !== 'undefined' ? location.hostname : 'usesendra.com',
  rpName: 'Sendra',
};

function makeKit() {
  return new SmartAccountKit({
    rpcUrl: CONFIG.rpcUrl,
    networkPassphrase: CONFIG.networkPassphrase,
    accountWasmHash: CONFIG.accountWasmHash,
    webauthnVerifierAddress: CONFIG.webauthnVerifierAddress,
    relayerUrl: CONFIG.relayerUrl,
    storage: new IndexedDBStorage(),
    rpId: CONFIG.rpId,
    rpName: CONFIG.rpName,
    timeoutInSeconds: 90,
  });
}

function requireDeploySuccess(submitResult, contractId, credentialId) {
  if (submitResult?.success) {
    return { contractId, credentialId, hash: submitResult.hash || null };
  }
  const detail = submitResult?.error?.message
    || submitResult?.error?.code
    || 'Deploy did not confirm on-chain';
  throw new Error(
    `Passkey was created on this phone, but the smart account was NOT deployed yet.\n`
    + `${detail}\n\n`
    + `Predicted C (not live): ${contractId}\n`
    + `Tap "Retry deploy" — do not Create again (that makes another orphan passkey).`,
  );
}

async function createPasskeyWallet(username) {
  const kit = makeKit();
  const user = String(username || 'sendra-spike').replace(/[^\w.@+-]+/g, '').slice(0, 64) || 'sendra-spike';
  const result = await kit.createWallet('Sendra', user, {
    autoSubmit: true,
    forceMethod: 'relayer',
  });
  return requireDeploySuccess(result.submitResult, result.contractId, result.credentialId);
}

async function listLocalCredentials() {
  const kit = makeKit();
  const creds = await kit.credentials.getAll();
  return (creds || []).map((c) => ({
    credentialId: c.credentialId,
    contractId: c.contractId,
    status: c.deploymentStatus || 'unknown',
    error: c.deploymentError || null,
    nickname: c.nickname || null,
  }));
}

async function retryPendingDeploy() {
  const kit = makeKit();
  const pending = await kit.credentials.getPending();
  if (!pending.length) {
    throw new Error('No pending/failed credentials in this browser. Use Create only if the list is empty.');
  }
  // Retry newest first
  const ordered = [...pending].sort((a, b) => (b.createdAt || 0) - (a.createdAt || 0));
  const target = ordered[0];
  const { contractId, submitResult } = await kit.credentials.deploy(target.credentialId, {
    autoSubmit: true,
    forceMethod: 'relayer',
  });
  return requireDeploySuccess(submitResult, contractId, target.credentialId);
}

async function clearFailedLocal() {
  const kit = makeKit();
  await kit.disconnect().catch(() => {});
  const pending = await kit.credentials.getPending();
  const removed = [];
  for (const c of pending) {
    try {
      await kit.credentials.delete(c.credentialId);
      removed.push(c.credentialId);
    } catch (e) {
      // deployed ones cannot be deleted — skip
      console.warn('skip delete', c.credentialId, e);
    }
  }
  return { removed, left: (await kit.credentials.getPending()).length };
}

async function connectExisting() {
  const kit = makeKit();
  const restored = await kit.connectWallet({ prompt: true });
  if (!restored) {
    throw new Error('No on-chain passkey wallet found for this device / origin');
  }
  return {
    contractId: kit.contractId || restored.contractId,
    credentialId: kit.credentialId || restored.credentialId,
  };
}

async function fundWithFriendbot() {
  const kit = makeKit();
  const ok = await kit.connectWallet();
  if (!ok) throw new Error('Connect a *deployed* wallet first (or Retry deploy)');
  const result = await kit.fundWallet(CONFIG.nativeTokenContract);
  if (!result.success) {
    throw new Error(result.error?.message || `fund failed [${result.error?.code}]`);
  }
  return { hash: result.hash };
}

async function transferNativeXlm(recipient, amountXlm) {
  const kit = makeKit();
  const ok = await kit.connectWallet();
  if (!ok) throw new Error('Connect a *deployed* wallet first (or Retry deploy)');
  const amount = Number(amountXlm);
  if (!Number.isFinite(amount) || amount <= 0) {
    throw new Error('Amount must be a positive number (XLM)');
  }
  const to = String(recipient || '').trim();
  if (!to.startsWith('G') && !to.startsWith('C')) {
    throw new Error('Recipient must be a G… or C… address');
  }
  const result = await kit.transfer(CONFIG.nativeTokenContract, to, amount);
  if (!result.success) {
    throw new Error(result.error?.message || `transfer failed [${result.error?.code}]`);
  }
  return { hash: result.hash };
}

window.SendraStellarPasskeySpike = {
  CONFIG,
  createPasskeyWallet,
  connectExisting,
  fundWithFriendbot,
  transferNativeXlm,
  listLocalCredentials,
  retryPendingDeploy,
  clearFailedLocal,
};
