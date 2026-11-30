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

function resolveChain(path) {
  if (path === 'arc' || path === 'arcMainnet') return arc;
  return arcTestnet;
}

function errText(e) {
  // viem puts the useful bit in `details`; `shortMessage` is often just "An unknown RPC error".
  return [
    e?.details,
    e?.shortMessage,
    e?.message,
    e?.cause?.details,
    e?.cause?.message,
    e,
  ]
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

/**
 * Circle usernames are global per client key. Always use a unique suffix so a
 * prior failed attempt cannot block setup. On rare collision: login, else retry.
 */
async function obtainArcCredential(passkeyTransport, phoneDigits) {
  const base = ('sendra-arc-' + (phoneDigits || 'user')).slice(0, 36);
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
      if (!isDuplicateUsername(regErr)) {
        throw regErr;
      }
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

  throw lastErr || new Error('Could not register Arc passkey (username conflict)');
}

export async function createArcPasskeyWallet(cfg) {
  const passkeyTransport = toPasskeyTransport(cfg.clientUrl, cfg.clientKey);
  const digits = String(cfg.phone || '').replace(/\D+/g, '');
  if (('sendra-arc-' + (digits || '')).length < 5) {
    throw new Error('Missing phone for Arc passkey username');
  }

  const { credential, username } = await obtainArcCredential(passkeyTransport, digits);

  const chain = resolveChain(cfg.chainPath);
  const modularTransport = toModularTransport(`${cfg.clientUrl}/${cfg.chainPath}`, cfg.clientKey);
  const client = createPublicClient({ chain, transport: modularTransport });
  const smartAccount = await toCircleSmartAccount({
    client,
    owner: toWebAuthnAccount({ credential }),
  });
  const address = String(smartAccount.address || '');
  if (!/^0x[a-fA-F0-9]{40}$/.test(address)) {
    throw new Error('Smart account address missing');
  }

  // Persist Circle username so confirm Login can reuse it later.
  const credentialOut = {
    ...credential,
    circleUsername: username,
  };

  return {
    address,
    credential: credentialOut,
    credentialId: credential?.id || credential?.credentialId || '',
    circleUsername: username,
  };
}

window.SendraArcPasskey = { createArcPasskeyWallet };
