/**
 * Aptos AIP-66 passkey spike (testnet).
 * Ported from aptos-labs/passkey-react-example helper/webauthn.ts
 */
import { Buffer } from 'buffer';
import { sha3_256 } from '@noble/hashes/sha3.js';
import { p256 } from '@noble/curves/nist.js';
import {
  Aptos,
  AptosConfig,
  Network,
  Hex,
  generateSigningMessageForTransaction,
  AccountAuthenticatorSingleKey,
  AnyPublicKey,
  AnySignature,
  WebAuthnSignature,
  Secp256r1PublicKey,
} from '@aptos-labs/ts-sdk';
import {
  parseAuthenticatorData,
  convertCOSEtoPKCS,
} from '@simplewebauthn/server/helpers';

const STORAGE_KEY = 'sendra_aptos_passkey_spike';
const NETWORK = Network.TESTNET;
const FULLNODE = 'https://fullnode.testnet.aptoslabs.com';
const EXPLORER = 'https://explorer.aptoslabs.com';

const aptos = new Aptos(new AptosConfig({ network: NETWORK }));

function normalizeS(sigBytes, fromFormat = 'der', toFormat = 'compact') {
  const sig = p256.Signature.fromBytes(sigBytes, fromFormat);
  if (!sig.hasHighS()) return sig.toBytes(toFormat);
  const sLow = p256.Point.Fn.neg(sig.s);
  const rec = sig.recovery != null ? sig.recovery ^ 1 : undefined;
  return new p256.Signature(sig.r, sLow, rec).toBytes(toFormat);
}

function calculateAptosAddressFromPublicKey(publicKeyBytes) {
  if (publicKeyBytes.length !== 65 || publicKeyBytes[0] !== 0x04) {
    throw new Error('Invalid P-256 uncompressed public key');
  }
  const publicKey = new Secp256r1PublicKey(publicKeyBytes);
  return publicKey.authKey().derivedAddress().toString();
}

function parsePublicKey(credential) {
  const authData = Buffer.from(
    new Uint8Array(credential.response.getAuthenticatorData()),
  );
  const parsed = parseAuthenticatorData(authData);
  return convertCOSEtoPKCS(parsed.credentialPublicKey);
}

function loadStored() {
  try {
    const raw = localStorage.getItem(STORAGE_KEY);
    if (!raw) return null;
    const data = JSON.parse(raw);
    if (!data?.id || !data?.publicKey?.hex || !data?.publicKey?.aptosAddress) return null;
    return data;
  } catch {
    return null;
  }
}

function saveStored(info) {
  localStorage.setItem(STORAGE_KEY, JSON.stringify(info));
}

function clearStored() {
  localStorage.removeItem(STORAGE_KEY);
}

/**
 * Create WebAuthn passkey + derive Aptos address (no on-chain deploy).
 */
async function createPasskeyWallet(username = 'Sendra Aptos') {
  const challenge = crypto.getRandomValues(new Uint8Array(32));
  const userId = crypto.getRandomValues(new Uint8Array(16));
  const label = String(username || 'Sendra Aptos').slice(0, 64);

  const credential = await navigator.credentials.create({
    publicKey: {
      rp: {
        id: location.hostname,
        name: 'Sendra',
      },
      user: {
        id: userId,
        name: label,
        displayName: label,
      },
      challenge,
      pubKeyCredParams: [{ type: 'public-key', alg: -7 }],
      authenticatorSelection: {
        authenticatorAttachment: 'platform',
        userVerification: 'required',
        residentKey: 'preferred',
        requireResidentKey: false,
      },
      timeout: 90_000,
    },
  });

  if (!credential || !(credential instanceof PublicKeyCredential)) {
    throw new Error('Passkey creation cancelled or failed');
  }

  const publicKeyBytes = parsePublicKey(credential);
  const aptosAddress = calculateAptosAddressFromPublicKey(publicKeyBytes);
  const info = {
    id: Buffer.from(credential.rawId).toString('base64'),
    type: credential.type,
    publicKey: {
      base64: Buffer.from(publicKeyBytes).toString('base64'),
      hex: Buffer.from(publicKeyBytes).toString('hex'),
      aptosAddress,
    },
    createdAt: new Date().toISOString(),
  };
  saveStored(info);
  return {
    address: aptosAddress,
    credentialId: info.id,
    credential: info,
  };
}

async function getAptBalance(address) {
  try {
    const bal = await aptos.getAccountAPTAmount({ accountAddress: address });
    return Number(bal) / 1e8;
  } catch (e) {
    // Account may not exist yet
    if (String(e?.message || e).includes('Account not found') || e?.status === 404) {
      return 0;
    }
    throw e;
  }
}

/**
 * Fund via Aptos testnet faucet (SDK). Creates the account on-chain.
 */
async function fundFromFaucet(address) {
  const addr = address || loadStored()?.publicKey?.aptosAddress;
  if (!addr) throw new Error('Create a passkey wallet first');
  // 0.1 APT
  await aptos.fundAccount({ accountAddress: addr, amount: 10_000_000 });
  const bal = await getAptBalance(addr);
  return { address: addr, balanceApt: bal };
}

/**
 * Face ID sign + submit APT transfer (sender pays gas from faucet APT).
 */
async function transferWithPasskey({ to, amountApt }) {
  const stored = loadStored();
  if (!stored) throw new Error('Create a passkey wallet first');

  const recipient = String(to || '').trim();
  if (!/^0x[a-fA-F0-9]{1,64}$/.test(recipient)) {
    throw new Error('Recipient must be an Aptos 0x… address');
  }
  const apt = Number(amountApt);
  if (!Number.isFinite(apt) || apt <= 0) throw new Error('Invalid amount');
  const octas = Math.round(apt * 1e8);
  if (octas < 1) throw new Error('Amount too small');

  const sender = stored.publicKey.aptosAddress;
  const simpleTxn = await aptos.transaction.build.simple({
    sender,
    data: {
      function: '0x1::aptos_account::transfer',
      functionArguments: [recipient, octas],
      typeArguments: [],
    },
    options: {
      maxGasAmount: 12000,
      gasUnitPrice: 100,
    },
  });

  const message = generateSigningMessageForTransaction(simpleTxn);
  const challenge = sha3_256(message);

  const assertion = await navigator.credentials.get({
    publicKey: {
      challenge: challenge.buffer,
      allowCredentials: [
        {
          type: 'public-key',
          id: Buffer.from(stored.id, 'base64'),
        },
      ],
      userVerification: 'required',
      timeout: 90_000,
      rpId: location.hostname,
    },
  });
  if (!assertion) throw new Error('Passkey assertion cancelled');

  const { clientDataJSON, authenticatorData, signature } =
    assertion.response;

  const signatureCompact = normalizeS(
    new Uint8Array(signature),
    'der',
    'compact',
  );

  const senderAuthenticator = new AccountAuthenticatorSingleKey(
    new AnyPublicKey(
      new Secp256r1PublicKey(
        Hex.fromHexInput(stored.publicKey.hex).toUint8Array(),
      ),
    ),
    new AnySignature(
      new WebAuthnSignature(
        signatureCompact,
        new Uint8Array(authenticatorData),
        new Uint8Array(clientDataJSON),
      ),
    ),
  );

  const result = await aptos.transaction.submit.simple({
    transaction: simpleTxn,
    senderAuthenticator,
  });

  const hash = result.hash;
  // Wait briefly for confirmation
  try {
    await aptos.waitForTransaction({ transactionHash: hash, options: { timeoutSecs: 30 } });
  } catch {
    // still return hash if pending
  }

  return {
    hash,
    explorer: `${EXPLORER}/txn/${hash}?network=testnet`,
    sender,
    recipient,
    amountApt: apt,
  };
}

function showLocal() {
  return loadStored();
}

window.SendraAptosPasskeySpike = {
  createPasskeyWallet,
  fundFromFaucet,
  transferWithPasskey,
  getAptBalance,
  showLocal,
  clearStored,
  FULLNODE,
  EXPLORER,
};
