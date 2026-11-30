import {
  toPasskeyTransport,
  toWebAuthnCredential,
  toModularTransport,
  toCircleSmartAccount,
  encodeTransfer,
  ContractAddress,
  WebAuthnMode,
} from '@circle-fin/modular-wallets-core';
import { createPublicClient, formatUnits, parseUnits } from 'viem';
import { toWebAuthnAccount, createBundlerClient } from 'viem/account-abstraction';
import { arc, arcTestnet } from 'viem/chains';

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

/**
 * User pays Arc gas from their wallet USDC (native gas token). No Gas Station.
 */
export async function signArcUsdcTransfer(ctx) {
  const chain = resolveChain(ctx.chainPath);
  const passkeyTransport = toPasskeyTransport(ctx.clientUrl, ctx.clientKey);
  let credential = ctx.credential;
  // Prefer stored credential. Circle Login with LIVE key fails for owners that
  // were first registered under TEST ("Owner identifier already exists in another environment").
  if (!credential?.publicKey || !credential?.id) {
    try {
      credential = await toWebAuthnCredential({
        transport: passkeyTransport,
        mode: WebAuthnMode.Login,
        username: String(
          ctx.credential?.circleUsername
            || ctx.circleUsername
            || ('sendra-key-' + String(ctx.phone || '').replace(/\D+/g, ''))
        ).slice(0, 50),
      });
    } catch (loginErr) {
      const msg = errText(loginErr);
      if (/another environment|TEST\/LIVE|Owner identifier/i.test(msg)) {
        throw new Error(
          'This Arc passkey was created with Circle TEST keys and cannot be used on LIVE/mainnet. '
          + 'Open a fresh Arc passkey setup link to create a new mainnet Arc wallet.',
        );
      }
      throw loginErr;
    }
  }

  const modularTransport = toModularTransport(`${ctx.clientUrl}/${ctx.chainPath}`, ctx.clientKey);
  const client = createPublicClient({ chain, transport: modularTransport });
  const smartAccount = await toCircleSmartAccount({
    client,
    owner: toWebAuthnAccount({ credential }),
  });
  if (String(smartAccount.address).toLowerCase() !== String(ctx.sender).toLowerCase()) {
    throw new Error('Passkey does not match the Arc passkey wallet on file.');
  }

  const amountRaw = parseUnits(String(ctx.amount), 6);
  if (amountRaw <= 0n) {
    throw new Error('Invalid transfer amount');
  }

  // Arc native gas is USDC (18 decimals). ERC-20 USDC is 6 decimals at the same asset.
  const nativeBal = await client.getBalance({ address: smartAccount.address });
  const nativeUsdc6 = nativeBal / 10n ** 12n; // 18 → 6 decimal units
  // Prefund is reserved before the ERC-20 transfer; first UserOp also deploys the SCA.
  const code = await client.getCode({ address: smartAccount.address });
  const walletDeployed = Boolean(code && code !== '0x');
  let gasReserveRaw;
  if (ctx.feePrefundUsdc != null && ctx.feePrefundUsdc !== '' && Number.isFinite(Number(ctx.feePrefundUsdc))) {
    // Server estimate (may be 0 when EntryPoint deposit covers gas).
    gasReserveRaw = parseUnits(String(ctx.feePrefundUsdc), 6);
  } else {
    gasReserveRaw = parseUnits(walletDeployed ? '0.03' : '0.12', 6);
  }
  const need = amountRaw + gasReserveRaw;
  if (nativeUsdc6 < need) {
    throw new Error(
      `Not enough USDC for amount + gas. Have ${formatUnits(nativeUsdc6, 6)} USDC; `
      + `need about ${formatUnits(need, 6)} USDC `
      + `(send ${formatUnits(amountRaw, 6)} + ~${formatUnits(gasReserveRaw, 6)} gas`
      + `${walletDeployed ? '' : '; first send also deploys the wallet'}).`,
    );
  }

  const tokenAddr = ContractAddress[ctx.usdcToken] || ContractAddress.ArcTestnet_USDC;
  // Defend against native/ERC-20 reporting drift: ERC-20 balance must cover the transfer.
  try {
    const erc20Bal = await client.readContract({
      address: tokenAddr,
      abi: [{
        type: 'function',
        name: 'balanceOf',
        stateMutability: 'view',
        inputs: [{ name: 'account', type: 'address' }],
        outputs: [{ type: 'uint256' }],
      }],
      functionName: 'balanceOf',
      args: [smartAccount.address],
    });
    if (erc20Bal < amountRaw) {
      throw new Error(
        `Not enough Arc USDC to send. Have ${formatUnits(erc20Bal, 6)} USDC; `
        + `tried to send ${formatUnits(amountRaw, 6)} USDC.`,
      );
    }
  } catch (e) {
    if (/Not enough Arc USDC/i.test(String(e?.message || e))) {
      throw e;
    }
    // If balanceOf probe fails, continue — bundler / receipt checks still apply.
  }

  const { to, data } = encodeTransfer(ctx.recipient, tokenAddr, amountRaw);

  const bundlerClient = createBundlerClient({
    account: smartAccount,
    chain,
    transport: modularTransport,
  });

  let userOpHash;
  try {
    userOpHash = await bundlerClient.sendUserOperation({
      calls: [{ to, data }],
    });
  } catch (e) {
    const msg = errText(e);
    if (/balance and deposit|must be at least|precheck failed|AA21/i.test(msg)) {
      throw new Error(
        `Not enough USDC to cover network gas for this send. `
        + `Fund ${smartAccount.address} with more USDC and try again. `
        + `(First send deploys the wallet and needs ~0.001+ USDC for gas.)`,
      );
    }
    throw e;
  }

  const uoReceipt = await bundlerClient.waitForUserOperationReceipt({ hash: userOpHash });
  const txHash = uoReceipt?.receipt?.transactionHash || userOpHash;
  // Bundle tx can be status=1 while the inner UserOp reverted (no USDC moved).
  if (uoReceipt?.success === false) {
    throw new Error(
      `Arc send failed on-chain (UserOp reverted). No USDC was transferred. `
      + `Tx: ${txHash}`,
    );
  }

  return { txHash, userOpHash, userOpSuccess: true };
}

window.SendraArcPasskeyConfirm = { signArcUsdcTransfer };
