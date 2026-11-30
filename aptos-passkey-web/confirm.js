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

function normalizeS(sigBytes, fromFormat = 'der', toFormat = 'compact') {
  const sig = p256.Signature.fromBytes(sigBytes, fromFormat);
  if (!sig.hasHighS()) return sig.toBytes(toFormat);
  const sLow = p256.Point.Fn.neg(sig.s);
  const rec = sig.recovery != null ? sig.recovery ^ 1 : undefined;
  return new p256.Signature(sig.r, sLow, rec).toBytes(toFormat);
}

function makeAptos(ctx) {
  const net = String(ctx.network || 'MAINNET').toUpperCase() === 'TESTNET'
    ? Network.TESTNET
    : Network.MAINNET;
  return new Aptos(new AptosConfig({
    network: net,
    ...(ctx.fullnodeUrl ? { fullnode: ctx.fullnodeUrl } : {}),
  }));
}

function metadataFor(ctx) {
  const c = String(ctx.currency || 'USDC').toUpperCase();
  if (c === 'USDT') return String(ctx.usdtMetadata || '');
  return String(ctx.usdcMetadata || '');
}

/**
 * Build withFeePayer fungible transfer, Face ID sign, submit via token-gated SmoothSend relayer.
 */
export async function signAndSubmitAptosTransfer(ctx) {
  const sender = String(ctx.sender || '').trim();
  const recipient = String(ctx.recipient || '').trim();
  const credentialId = String(ctx.credentialId || '').trim();
  const pubHex = String(ctx.publicKeyHex || ctx.credential?.publicKey?.hex || '').trim();
  const relayerUrl = String(ctx.relayerUrl || '').trim();
  if (!sender || !recipient || !credentialId || !pubHex || !relayerUrl) {
    throw new Error('Missing sender, recipient, credential, or relayer');
  }

  const amountHuman = Number(ctx.amount);
  if (!Number.isFinite(amountHuman) || amountHuman <= 0) {
    throw new Error('Invalid amount');
  }
  const decimals = Number(ctx.decimals || 6);
  const rawAmount = Math.round(amountHuman * 10 ** decimals);
  if (rawAmount < 1) throw new Error('Amount too small');

  const metadata = metadataFor(ctx);
  if (!metadata) throw new Error('Token metadata not configured');

  const aptos = makeAptos(ctx);
  const expireTimestamp = Math.floor(Date.now() / 1000) + 120;
  const simpleTxn = await aptos.transaction.build.simple({
    sender,
    data: {
      function: '0x1::aptos_account::transfer_fungible_assets',
      functionArguments: [metadata, recipient, rawAmount],
      typeArguments: [],
    },
    withFeePayer: true,
    options: {
      maxGasAmount: 50000,
      expireTimestamp,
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
          id: Buffer.from(credentialId, 'base64'),
        },
      ],
      userVerification: 'required',
      timeout: 90_000,
      rpId: ctx.rpId || location.hostname,
    },
  });
  if (!assertion) throw new Error('Passkey assertion cancelled');

  const { clientDataJSON, authenticatorData, signature } = assertion.response;
  const signatureCompact = normalizeS(new Uint8Array(signature), 'der', 'compact');

  const senderAuthenticator = new AccountAuthenticatorSingleKey(
    new AnyPublicKey(
      new Secp256r1PublicKey(Hex.fromHexInput(pubHex).toUint8Array()),
    ),
    new AnySignature(
      new WebAuthnSignature(
        signatureCompact,
        new Uint8Array(authenticatorData),
        new Uint8Array(clientDataJSON),
      ),
    ),
  );

  const payload = {
    transaction_bcs: Hex.fromHexInput(simpleTxn.bcsToBytes()).toString(),
    sender_authenticator_bcs: Hex.fromHexInput(senderAuthenticator.bcsToBytes()).toString(),
    sender_address: sender,
    function_name: '0x1::aptos_account::transfer_fungible_assets',
  };

  const res = await fetch(relayerUrl, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify(payload),
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok || !data.success) {
    throw new Error(data.error || `Relayer failed (${res.status})`);
  }

  const hash = String(data.tx_hash || data.hash || '');
  if (!hash) throw new Error('Relayer returned no tx hash');

  return {
    txHash: hash,
    hash,
    explorer: data.explorer_url || null,
  };
}

window.SendraAptosPasskeyConfirm = { signAndSubmitAptosTransfer };
