import { SmartAccountKit, IndexedDBStorage } from 'smart-account-kit';

function makeKit(cfg) {
  return new SmartAccountKit({
    rpcUrl: cfg.rpcUrl,
    networkPassphrase: cfg.networkPassphrase,
    accountWasmHash: cfg.accountWasmHash,
    webauthnVerifierAddress: cfg.webauthnVerifierAddress,
    relayerUrl: cfg.relayerUrl,
    storage: new IndexedDBStorage(),
    rpId: cfg.rpId || (typeof location !== 'undefined' ? location.hostname : 'usesendra.com'),
    rpName: cfg.rpName || 'Sendra',
    timeoutInSeconds: 90,
  });
}

/**
 * Create WebAuthn passkey + deploy OZ Smart Account. Relayer must confirm on-chain.
 */
export async function createStellarPasskeyWallet(cfg) {
  const kit = makeKit(cfg);
  // WebAuthn user.name / displayName — label by chain so Arc vs Stellar keys are distinct.
  const username = 'Sendra Stellar';
  const result = await kit.createWallet('Sendra', username, {
    autoSubmit: true,
    forceMethod: 'relayer',
  });
  if (!result.submitResult?.success) {
    const detail = result.submitResult?.error?.message
      || result.submitResult?.error
      || 'Deploy did not confirm on-chain';
    throw new Error(String(detail));
  }
  const stored = await kit.storage.get(result.credentialId);
  if (!stored?.birthWasmHash || !stored?.creationTransactionHash || !stored?.creationLedger
      || !stored?.birthConstructorArgsHash) {
    throw new Error('Stellar deploy succeeded but birth provenance was not saved locally');
  }
  const publicKey = result.publicKey
    ? Array.from(result.publicKey instanceof Uint8Array ? result.publicKey : new Uint8Array(result.publicKey))
    : (stored.publicKey
      ? Array.from(stored.publicKey instanceof Uint8Array ? stored.publicKey : new Uint8Array(stored.publicKey))
      : null);
  const hash = result.submitResult.hash || stored.creationTransactionHash || null;
  return {
    address: result.contractId,
    credentialId: result.credentialId,
    credential: {
      id: result.credentialId,
      credentialId: result.credentialId,
      publicKey,
      contractId: result.contractId,
      nickname: stored.nickname || 'Sendra Stellar',
      isPrimary: true,
      deploymentStatus: 'deployed',
      birthWasmHash: stored.birthWasmHash,
      creationTransactionHash: stored.creationTransactionHash || hash,
      creationLedger: stored.creationLedger,
      birthConstructorArgsHash: stored.birthConstructorArgsHash,
      deploymentTransactionHash: stored.deploymentTransactionHash || hash || undefined,
    },
    hash,
  };
}

window.SendraStellarPasskey = { createStellarPasskeyWallet };
