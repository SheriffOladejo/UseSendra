import { Buffer } from 'buffer';
import { Secp256r1PublicKey } from '@aptos-labs/ts-sdk';
import {
  parseAuthenticatorData,
  convertCOSEtoPKCS,
} from '@simplewebauthn/server/helpers';

function parsePublicKey(credential) {
  const authData = Buffer.from(
    new Uint8Array(credential.response.getAuthenticatorData()),
  );
  const parsed = parseAuthenticatorData(authData);
  return convertCOSEtoPKCS(parsed.credentialPublicKey);
}

function calculateAptosAddressFromPublicKey(publicKeyBytes) {
  if (publicKeyBytes.length !== 65 || publicKeyBytes[0] !== 0x04) {
    throw new Error('Invalid P-256 uncompressed public key');
  }
  return new Secp256r1PublicKey(publicKeyBytes).authKey().derivedAddress().toString();
}

/**
 * Create WebAuthn passkey labeled "Sendra Aptos" and derive Aptos address.
 */
export async function createAptosPasskeyWallet(cfg = {}) {
  const challenge = crypto.getRandomValues(new Uint8Array(32));
  const userId = crypto.getRandomValues(new Uint8Array(16));
  const label = String(cfg.username || 'Sendra Aptos').slice(0, 64);

  const credential = await navigator.credentials.create({
    publicKey: {
      rp: {
        id: cfg.rpId || location.hostname,
        name: cfg.rpName || 'Sendra',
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
  const address = calculateAptosAddressFromPublicKey(publicKeyBytes);
  const credentialId = Buffer.from(credential.rawId).toString('base64');
  const credentialPayload = {
    id: credentialId,
    type: credential.type,
    publicKey: {
      base64: Buffer.from(publicKeyBytes).toString('base64'),
      hex: Buffer.from(publicKeyBytes).toString('hex'),
      aptosAddress: address,
    },
  };

  return {
    address,
    credentialId,
    credential: credentialPayload,
  };
}

window.SendraAptosPasskey = { createAptosPasskeyWallet };
