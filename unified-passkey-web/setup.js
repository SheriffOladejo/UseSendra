import { Buffer } from 'buffer';
import { Secp256r1PublicKey } from '@aptos-labs/ts-sdk';
import { p256 } from '@noble/curves/nist.js';
import {
  toPasskeyTransport,
  toWebAuthnCredential,
  toModularTransport,
  toCircleSmartAccount,
  WebAuthnMode,
} from '@circle-fin/modular-wallets-core';
import { createPublicClient } from 'viem';
import { toWebAuthnAccount } from 'viem/account-abstraction';
import { arc, arcTestnet } from 'viem/chains';
import { SmartAccountKit, IndexedDBStorage } from 'smart-account-kit';

function resolveChain(path) {
  if (path === 'arc' || path === 'arcMainnet') return arc;
  return arcTestnet;
}

function errText(e) {
  return [e?.details, e?.shortMessage, e?.message, e?.cause?.details, e?.cause?.message, e]
    .filter(Boolean)
    .map(String)
    .join(' | ');
}

function isDuplicateUsername(e) {
  return /username is duplicated|\bduplicated\b|already exists|already registered/i.test(errText(e));
}

function randomSuffix() {
  const a = new Uint8Array(4);
  crypto.getRandomValues(a);
  return Array.from(a, (b) => b.toString(16).padStart(2, '0')).join('');
}

function hexToBytes(hex) {
  const h = String(hex).replace(/^0x/i, '');
  if (h.length % 2 !== 0 || !/^[0-9a-fA-F]*$/.test(h)) {
    throw new Error('Invalid hex public key');
  }
  const out = new Uint8Array(h.length / 2);
  for (let i = 0; i < out.length; i++) {
    out[i] = parseInt(h.slice(i * 2, i * 2 + 2), 16);
  }
  return out;
}

/**
 * Circle returns compressed (33) or XY (64) hex. Stellar/Aptos want uncompressed 65 (0x04||X||Y).
 */
function toUncompressedP256(publicKeyHex) {
  const raw = hexToBytes(publicKeyHex);
  if (raw.length === 65 && raw[0] === 0x04) {
    return raw;
  }
  if (raw.length === 64) {
    const out = new Uint8Array(65);
    out[0] = 0x04;
    out.set(raw, 1);
    return out;
  }
  if (raw.length === 33 && (raw[0] === 0x02 || raw[0] === 0x03)) {
    return p256.ProjectivePoint.fromHex(raw).toRawBytes(false);
  }
  throw new Error(`Unsupported P-256 public key length ${raw.length}`);
}

function aptosAddressFromUncompressed(uncompressed) {
  if (uncompressed.length !== 65 || uncompressed[0] !== 0x04) {
    throw new Error('Aptos address requires uncompressed P-256 key');
  }
  return new Secp256r1PublicKey(uncompressed).authKey().derivedAddress().toString();
}

async function obtainArcCredential(passkeyTransport, phoneDigits) {
  // Circle usernames must be unique per client key. Visible passkey label is chain-agnostic.
  const base = ('sendra-key-' + (phoneDigits || 'user')).slice(0, 36);
  let lastErr = null;
  for (let attempt = 0; attempt < 5; attempt++) {
    const username = `${base}-${randomSuffix()}`.slice(0, 50);
    try {
      const credential = await toWebAuthnCredential({
        transport: passkeyTransport,
        mode: WebAuthnMode.Register,
        username,
      });
      return { credential, username };
    } catch (regErr) {
      lastErr = regErr;
      if (!isDuplicateUsername(regErr)) throw regErr;
      try {
        const credential = await toWebAuthnCredential({
          transport: passkeyTransport,
          mode: WebAuthnMode.Login,
          username,
        });
        return { credential, username };
      } catch {
        continue;
      }
    }
  }
  throw lastErr || new Error('Could not register Sendra passkey');
}

function makeStellarKit(cfg) {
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
 * One Face ID (Circle Register) → Arc SA + Aptos address + Stellar C deploy.
 */
export async function createUnifiedPasskeyWallets(cfg, onProgress) {
  const progress = typeof onProgress === 'function' ? onProgress : () => {};
  const digits = String(cfg.phone || '').replace(/\D+/g, '');
  if (('sendra-key-' + digits).length < 5) {
    throw new Error('Missing phone for passkey username');
  }

  progress('Create passkey (Face ID / fingerprint)…');
  const passkeyTransport = toPasskeyTransport(cfg.clientUrl, cfg.clientKey);
  const { credential, username } = await obtainArcCredential(passkeyTransport, digits);
  const credentialId = String(credential?.id || credential?.credentialId || '');
  if (!credentialId) throw new Error('Passkey credential id missing');
  if (!credential.publicKey) throw new Error('Passkey public key missing');

  const uncompressed = toUncompressedP256(credential.publicKey);
  const xyHex = '0x' + Buffer.from(uncompressed.slice(1)).toString('hex');

  progress('Deriving Arc wallet…');
  const chain = resolveChain(cfg.chainPath);
  const modularTransport = toModularTransport(`${cfg.clientUrl}/${cfg.chainPath}`, cfg.clientKey);
  const client = createPublicClient({ chain, transport: modularTransport });
  const smartAccount = await toCircleSmartAccount({
    client,
    owner: toWebAuthnAccount({ credential }),
  });
  const arcAddress = String(smartAccount.address || '');
  if (!/^0x[a-fA-F0-9]{40}$/.test(arcAddress)) {
    throw new Error('Arc smart account address missing');
  }

  progress('Deriving Aptos wallet…');
  const aptosAddress = aptosAddressFromUncompressed(uncompressed);

  let stellarAddress = null;
  let stellarHash = null;
  let stellarBirth = null;
  if (!cfg.skipStellar) {
    progress('Deploying Stellar wallet (no extra Face ID)…');
    const kit = makeStellarKit(cfg);
    await kit.credentials.save({
      credentialId,
      publicKey: uncompressed,
      nickname: 'sendra-key',
      isPrimary: true,
    });
    const deployed = await kit.credentials.deploy(credentialId, {
      autoSubmit: true,
      forceMethod: 'relayer',
    });
    if (!deployed.submitResult?.success) {
      const detail = deployed.submitResult?.error?.message
        || deployed.submitResult?.error
        || 'Stellar deploy did not confirm on-chain';
      throw new Error(String(detail));
    }
    stellarAddress = deployed.contractId;
    stellarHash = deployed.submitResult?.hash || null;

    // Persist immutable birth + contractId so confirm can seed IndexedDB on any device.
    const stored = await kit.storage.get(credentialId);
    if (!stored?.birthWasmHash || !stored?.creationTransactionHash || !stored?.creationLedger
        || !stored?.birthConstructorArgsHash) {
      throw new Error('Stellar deploy succeeded but birth provenance was not saved locally');
    }
    stellarBirth = {
      contractId: stellarAddress,
      nickname: stored.nickname || 'sendra-key',
      isPrimary: true,
      deploymentStatus: 'deployed',
      birthWasmHash: stored.birthWasmHash,
      creationTransactionHash: stored.creationTransactionHash || stellarHash,
      creationLedger: stored.creationLedger,
      birthConstructorArgsHash: stored.birthConstructorArgsHash,
      deploymentTransactionHash: stored.deploymentTransactionHash || stellarHash || undefined,
    };
  }

  const arcCredential = {
    ...credential,
    publicKey: typeof credential.publicKey === 'string' ? credential.publicKey : xyHex,
    circleUsername: username,
  };

  const aptosCredential = {
    id: credentialId,
    type: 'public-key',
    publicKey: {
      base64: Buffer.from(uncompressed).toString('base64'),
      hex: Buffer.from(uncompressed).toString('hex'),
      aptosAddress,
    },
    circleUsername: username,
  };

  const stellarCredential = stellarAddress && stellarBirth
    ? {
        id: credentialId,
        credentialId,
        publicKey: Array.from(uncompressed),
        circleUsername: username,
        ...stellarBirth,
      }
    : null;

  return {
    credentialId,
    circleUsername: username,
    arc: { address: arcAddress, credential: arcCredential },
    aptos: { address: aptosAddress, credential: aptosCredential },
    stellar: stellarAddress
      ? { address: stellarAddress, credential: stellarCredential, hash: stellarHash }
      : null,
  };
}

window.SendraUnifiedPasskey = { createUnifiedPasskeyWallets };
