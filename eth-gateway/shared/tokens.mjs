export const TOKENS = Object.freeze({
    USDT: Object.freeze({
        envKey: "ETH_USDT_CONTRACT",
        decimals: 6
    }),

    USDC: Object.freeze({
        envKey: "ETH_USDC_CONTRACT",
        decimals: 6
    })
});

export const ERC20_ABI = [
    "function balanceOf(address owner) view returns (uint256)",
    "function decimals() view returns (uint8)",
    "function transfer(address to, uint256 amount)"
];

export function getTokenConfig(token) {
    const symbol = String(token ?? "").trim().toUpperCase();

    if (!Object.hasOwn(TOKENS, symbol)) {
        throw new Error(`Unsupported token ${symbol}`);
    }

    const config = TOKENS[symbol];
    const address = process.env[config.envKey]?.trim();

    if (!address) {
        throw new Error(`Contract for ${symbol} is not configured`);
    }

    return {
        symbol,
        address,
        decimals: config.decimals
    };
}
