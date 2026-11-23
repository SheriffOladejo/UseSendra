import {
  createPublicClient,
  createWalletClient,
  defineChain,
  encodeFunctionData,
  formatUnits,
  http,
  keccak256,
  parseUnits,
} from 'viem';
import { generatePrivateKey, privateKeyToAccount } from 'viem/accounts';

export const USDC_ADDRESS = '0x3600000000000000000000000000000000000000';
export const ENTRY_POINT_V07 = '0x0000000071727de22e5e9d8baf0edac6f37da032';
const GAS_FLOOR = 20_000_000_000n;

/** Observed Circle MSCA UserOp gas on Arc (passkey). Prefund is padded above actual burn. */
const PASSKEY_GAS_USED_DEPLOY = 1_300_000n;
const PASSKEY_GAS_USED_SEND = 380_000n;
const PASSKEY_GAS_PREFUND_DEPLOY = 3_500_000n;
const PASSKEY_GAS_PREFUND_SEND = 900_000n;

const erc20Abi = [
  {
    type: 'function',
    name: 'balanceOf',
    stateMutability: 'view',
    inputs: [{ name: 'account', type: 'address' }],
    outputs: [{ type: 'uint256' }],
  },
  {
    type: 'function',
    name: 'transfer',
    stateMutability: 'nonpayable',
    inputs: [
      { name: 'to', type: 'address' },
      { name: 'amount', type: 'uint256' },
    ],
    outputs: [{ type: 'bool' }],
  },
];

const entryPointAbi = [
  {
    type: 'function',
    name: 'balanceOf',
    stateMutability: 'view',
    inputs: [{ name: 'account', type: 'address' }],
    outputs: [{ type: 'uint256' }],
  },
];

export function arcChain() {
  const rpc = process.env.ARC_RPC_URL || 'https://rpc.mainnet.arc.io';
  const id = Number(process.env.ARC_CHAIN_ID || 5042);
  return defineChain({
    id,
    name: 'Arc',
    nativeCurrency: { name: 'USDC', symbol: 'USDC', decimals: 18 },
    rpcUrls: { default: { http: [rpc] } },
    blockExplorers: { default: { name: 'Arc Explorer', url: 'https://explorer.arc.io' } },
  });
}

function rpcTransport() {
  const rpc = process.env.ARC_RPC_URL || 'https://rpc.mainnet.arc.io';
  return http(rpc, { timeout: 20_000, retryCount: 0 });
}

function publicClient() {
  return createPublicClient({ chain: arcChain(), transport: rpcTransport() });
}

function isUncertainBroadcast(error) {
  const msg = String(error?.shortMessage || error?.message || error || '');
  return /took too long|timed out|timeout|already known|already imported/i.test(msg);
}

export function explorerTx(hash) {
  return `https://explorer.arc.io/tx/${hash}`;
}

export function createAccount() {
  const privateKey = generatePrivateKey();
  const account = privateKeyToAccount(privateKey);
  return { address: account.address, privateKey };
}

export async function usdcBalance(address) {
  const client = publicClient();
  const raw = await client.readContract({
    address: USDC_ADDRESS,
    abi: erc20Abi,
    functionName: 'balanceOf',
    args: [address],
  });
  return {
    raw: raw.toString(),
    display: formatUnits(raw, 6),
  };
}

function formatUsdc18(amount18) {
  const asFixed = formatUnits(amount18 < 0n ? 0n : amount18, 18);
  const n = Number(asFixed);
  if (!Number.isFinite(n) || n <= 0) return '0';
  if (n < 0.001) return n.toFixed(6).replace(/0+$/, '').replace(/\.$/, '');
  if (n < 1) return n.toFixed(3).replace(/0+$/, '').replace(/\.$/, '');
  return n.toFixed(2).replace(/0+$/, '').replace(/\.$/, '');
}

/**
 * Estimate Arc USDC network fee for a transfer.
 * mode=passkey: Circle modular UserOp (self-funded, no paymaster).
 * mode=custodial: plain ERC-20 transfer from EOA.
 */
export async function estimateTransferFee({
  sender,
  recipient,
  amount,
  mode = 'passkey',
}) {
  const client = publicClient();
  const from = String(sender || '');
  const code = await client.getCode({ address: from });
  const walletDeployed = Boolean(code && code !== '0x');

  let deposit18 = 0n;
  try {
    deposit18 = await client.readContract({
      address: ENTRY_POINT_V07,
      abi: entryPointAbi,
      functionName: 'balanceOf',
      args: [from],
    });
  } catch {
    deposit18 = 0n;
  }

  if (mode === 'custodial') {
    const value = parseUnits(String(amount || '0'), 6);
    const to = recipient && String(recipient).startsWith('0x') ? recipient : USDC_ADDRESS;
    let gas = 65_000n;
    try {
      gas = await client.estimateContractGas({
        address: USDC_ADDRESS,
        abi: erc20Abi,
        functionName: 'transfer',
        args: [to, value > 0n ? value : 1n],
        account: from,
      });
    } catch {
      // Keep fallback gas if simulation fails (e.g. empty balance).
    }
    const padded = (gas * 12n) / 10n;
    const cost18 = padded * GAS_FLOOR;
    return {
      mode: 'custodial',
      wallet_deployed: true,
      estimated_usdc: formatUsdc18(cost18),
      prefund_usdc: formatUsdc18(cost18),
      estimated_usdc_raw_18: cost18.toString(),
      prefund_usdc_raw_18: cost18.toString(),
      entrypoint_deposit_usdc: formatUsdc18(deposit18),
      max_fee_per_gas_wei: GAS_FLOOR.toString(),
      gas_units_estimate: padded.toString(),
      first_send: false,
    };
  }

  const block = await client.getBlock({ blockTag: 'latest' });
  const base = block.baseFeePerGas && block.baseFeePerGas > 0n ? block.baseFeePerGas : GAS_FLOOR;
  const priority = 5_000_000_000n;
  let maxFee = base + priority;
  if (maxFee < GAS_FLOOR) maxFee = GAS_FLOOR;
  // Bundlers commonly pad maxFee; match observed Arc passkey prefund headroom.
  const paddedMaxFee = (maxFee * 12n) / 10n;

  const gasUsed = walletDeployed ? PASSKEY_GAS_USED_SEND : PASSKEY_GAS_USED_DEPLOY;
  const gasPrefund = walletDeployed ? PASSKEY_GAS_PREFUND_SEND : PASSKEY_GAS_PREFUND_DEPLOY;
  const estimatedCost18 = gasUsed * paddedMaxFee;
  const prefundCost18 = gasPrefund * paddedMaxFee;

  const estimatedFromWallet =
    estimatedCost18 > deposit18 ? estimatedCost18 - deposit18 : 0n;
  const prefundFromWallet =
    prefundCost18 > deposit18 ? prefundCost18 - deposit18 : 0n;

  return {
    mode: 'passkey',
    wallet_deployed: walletDeployed,
    first_send: !walletDeployed,
    estimated_usdc: formatUsdc18(estimatedFromWallet),
    prefund_usdc: formatUsdc18(prefundFromWallet),
    // Gross network cost before applying EntryPoint deposit credit.
    gross_estimated_usdc: formatUsdc18(estimatedCost18),
    gross_prefund_usdc: formatUsdc18(prefundCost18),
    estimated_usdc_raw_18: estimatedFromWallet.toString(),
    prefund_usdc_raw_18: prefundFromWallet.toString(),
    entrypoint_deposit_usdc: formatUsdc18(deposit18),
    max_fee_per_gas_wei: paddedMaxFee.toString(),
    gas_units_estimate: gasUsed.toString(),
    gas_units_prefund: gasPrefund.toString(),
  };
}

export async function transferUsdc({ privateKey, recipient, amount }) {
  const account = privateKeyToAccount(privateKey);
  const chain = arcChain();
  const client = publicClient();
  const wallet = createWalletClient({ account, chain, transport: rpcTransport() });
  const value = parseUnits(String(amount), 6);
  if (value <= 0n) {
    throw new Error('amount must be a positive number');
  }

  const balance = await client.readContract({
    address: USDC_ADDRESS,
    abi: erc20Abi,
    functionName: 'balanceOf',
    args: [account.address],
  });
  const gas = await client.estimateContractGas({
    address: USDC_ADDRESS,
    abi: erc20Abi,
    functionName: 'transfer',
    args: [recipient, value],
    account,
  });
  const gasNative = gas * GAS_FLOOR;
  const gasUsdc = (gasNative + 10n ** 12n - 1n) / 10n ** 12n;
  if (balance < value + gasUsdc) {
    throw new Error(
      `insufficient USDC for amount plus gas (have ${formatUnits(balance, 6)}, need ${formatUnits(value + gasUsdc, 6)})`,
    );
  }

  const nonce = await client.getTransactionCount({
    address: account.address,
    blockTag: 'pending',
  });
  const data = encodeFunctionData({
    abi: erc20Abi,
    functionName: 'transfer',
    args: [recipient, value],
  });
  const serialized = await account.signTransaction({
    chainId: chain.id,
    nonce,
    gas,
    maxFeePerGas: GAS_FLOOR,
    maxPriorityFeePerGas: GAS_FLOOR,
    to: USDC_ADDRESS,
    data,
    type: 'eip1559',
  });
  const hash = keccak256(serialized);
  console.log(`[transfer] from=${account.address} to=${recipient} amount=${amount} hash=${hash}`);

  let broadcastUncertain = false;
  try {
    await wallet.sendRawTransaction({ serializedTransaction: serialized });
  } catch (error) {
    if (!isUncertainBroadcast(error)) throw error;
    broadcastUncertain = true;
    console.error(`[transfer] broadcast uncertain hash=${hash}`, error?.shortMessage || error?.message || error);
  }

  try {
    const receipt = await client.waitForTransactionReceipt({
      hash,
      timeout: 25_000,
      pollingInterval: 2_000,
    });
    if (receipt.status !== 'success') {
      throw new Error(`transaction reverted: ${hash}`);
    }
    return { tx_hash: hash, explorer_url: explorerTx(hash) };
  } catch (error) {
    if (broadcastUncertain) {
      throw new Error(`Arc network did not confirm the transfer (${hash}). Check the balance before retrying.`);
    }
    throw error;
  }
}
