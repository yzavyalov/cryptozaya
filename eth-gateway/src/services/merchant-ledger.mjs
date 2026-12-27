const contracts = Object.freeze({
    USDT:'0xdac17f958d2ee523a2206206994597c13d831ec7',
    USDC:'0xa0b86991c6218b36c1d19d4a2e9eb0ce3606eb48'
});
const reject = () => { throw new Error('Finalized balance evidence unavailable.'); };
function quantity(value) {
    if (typeof value !== 'string' || !/^0x(?:0|[1-9a-f][0-9a-f]*)$/i.test(value) || value.length > 66) reject();
    return BigInt(value);
}

/** EIP-1898: no fallback to latest, pending or a different block. */
export async function finalizedEthereumBalances(body, provider, tokenAddress) {
    if (!body || Object.keys(body).length !== 1 || typeof body.address !== 'string'
        || !/^0x[0-9a-f]{40}$/.test(body.address) || /^0x0{40}$/.test(body.address)) reject();
    if (await provider.send('eth_chainId',[]) !== '0x1') reject();
    const block=await provider.send('eth_getBlockByNumber',['finalized',false]);
    if (!block || typeof block.hash!=='string' || !/^0x[0-9a-f]{64}$/.test(block.hash)) reject();
    const n=quantity(block.number);
    if (n<1n || n>BigInt(Number.MAX_SAFE_INTEGER)) reject();
    const blockRef={blockHash:block.hash,requireCanonical:true};
    const balances={ETH:quantity(await provider.send('eth_getBalance',[body.address,blockRef])).toString()};
    const data='0x70a08231'+body.address.slice(2).padStart(64,'0');
    for (const [asset,contract] of Object.entries(contracts)) {
        const configured=tokenAddress(asset);
        if (typeof configured!=='string' || configured.toLowerCase()!==contract) reject();
        const raw=await provider.send('eth_call',[{to:contract,data},blockRef]);
        if (typeof raw!=='string' || !/^0x[0-9a-f]{64}$/i.test(raw)) reject();
        balances[asset]=BigInt(raw).toString();
    }
    return {network:'ethereum',address:body.address,block_number:Number(n),block_hash:block.hash.slice(2),
        method:'ethereum_finalized_hash',balances};
}
