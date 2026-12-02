"use strict";
Object.defineProperty(exports, "__esModule", { value: true });
exports.aptos = void 0;
// src/services/aptosClient.ts
const ts_sdk_1 = require("@aptos-labs/ts-sdk");
require("dotenv/config");
const networkMap = {
    MAINNET: ts_sdk_1.Network.MAINNET,
    TESTNET: ts_sdk_1.Network.TESTNET,
    DEVNET: ts_sdk_1.Network.DEVNET,
};
const networkName = process.env.APTOS_NETWORK || 'TESTNET';
const network = networkMap[networkName] ?? ts_sdk_1.Network.TESTNET;
function resolveFullnodeUrl() {
    const explicit = (process.env.APTOS_FULLNODE_URL || '').trim();
    if (explicit !== '') {
        return explicit;
    }
    return undefined;
}
const fullnodeUrl = resolveFullnodeUrl();
const apiKey = (process.env.APTOS_NODE_API_KEY || '').trim();
const geomiOrigin = (process.env.APTOS_GEOMI_ORIGIN || 'https://coinectra.stipendly.app').trim();
function buildAptosAuthConfig() {
    if (apiKey === '') {
        return {};
    }
    const headers = apiKey.startsWith('AG-') && geomiOrigin !== '' ? { Origin: geomiOrigin } : undefined;
    const auth = {
        API_KEY: apiKey,
        ...(headers ? { HEADERS: headers } : {}),
    };
    // Mirror into fullnodeConfig so every Fullnode RPC (simulate, estimate_gas_price, view) sends the key.
    return { clientConfig: auth, fullnodeConfig: auth };
}
const { clientConfig, fullnodeConfig } = buildAptosAuthConfig();
exports.aptos = fullnodeUrl !== undefined
    ? new ts_sdk_1.Aptos(new ts_sdk_1.AptosConfig({
        network: ts_sdk_1.Network.CUSTOM,
        fullnode: fullnodeUrl,
        ...(clientConfig ? { clientConfig } : {}),
        ...(fullnodeConfig ? { fullnodeConfig } : {}),
    }))
    : new ts_sdk_1.Aptos(new ts_sdk_1.AptosConfig({
        network,
        ...(clientConfig ? { clientConfig } : {}),
        ...(fullnodeConfig ? { fullnodeConfig } : {}),
    }));
const fullnodeLabel = fullnodeUrl !== undefined
    ? `custom fullnode (APTOS_FULLNODE_URL)`
    : apiKey !== ''
        ? 'Aptos Labs fullnode (Geomi API key set)'
        : 'anonymous Aptos Labs fullnode (rate limits apply — set APTOS_NODE_API_KEY)';
console.log(`[AptosClient] Connected to ${networkName} via ${fullnodeLabel}`);
