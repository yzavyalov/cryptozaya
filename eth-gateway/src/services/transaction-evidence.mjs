// Read-only provider boundary. Never derive failure from incomplete evidence.
const reject = () => { throw new Error('Transaction evidence unavailable or inconsistent.'); };
const hash = v => typeof v === 'string' && /^0x[0-9a-f]{64}$/i.test(v);
const equal = (a,b) => hash(a) && hash(b) && a.toLowerCase()===b.toLowerCase();
const address = v => typeof v==='string' && /^0x[0-9a-f]{40}$/i.test(v);
const sameAddress = (a,b) => a===null && b===null ||
    address(a) && address(b) && a.toLowerCase()===b.toLowerCase();
const positiveHeight = n => Number.isSafeInteger(n) && n>0;
const index = n => Number.isSafeInteger(n) && n>=0;
const uint = n => typeof n==='bigint' && n>=0n;
const bytes = v => typeof v==='string' && /^0x(?:[0-9a-f]{2})*$/i.test(v);

function logsFrom(receipt) {
    if (!Array.isArray(receipt.logs)) reject();
    const seen=new Set();
    return receipt.logs.map(l=>{
        if (!address(l?.address) || !bytes(l.data) || !index(l.index) || seen.has(l.index) ||
            !equal(l.transactionHash,receipt.hash) || !equal(l.blockHash,receipt.blockHash) ||
            l.blockNumber!==receipt.blockNumber || l.transactionIndex!==receipt.index ||
            l.removed!==false || !Array.isArray(l.topics) || l.topics.length>4 || !l.topics.every(hash)) reject();
        seen.add(l.index);
        return {address:l.address,topics:Array.from(l.topics),data:l.data,index:l.index};
    });
}

function feeFrom(receipt,tx) {
    if (!uint(receipt.gasUsed) || !uint(receipt.gasPrice) || !uint(tx.gasLimit) ||
        receipt.gasUsed===0n || receipt.gasUsed>tx.gasLimit ||
        (tx.maxFeePerGas!=null && (!uint(tx.maxFeePerGas) || receipt.gasPrice>tx.maxFeePerGas))) return null;
    let fee=receipt.gasUsed*receipt.gasPrice;
    if (receipt.blobGasUsed!=null || receipt.blobGasPrice!=null) {
        if (!uint(receipt.blobGasUsed) || !uint(receipt.blobGasPrice)) return null;
        fee+=receipt.blobGasUsed*receipt.blobGasPrice;
    }
    return fee.toString();
}

function ether(wei) {
    const s=wei.toString().padStart(19,'0');
    return s.slice(0,-18)+'.'+(s.slice(-18).replace(/0+$/,'')||'0');
}

export async function readTransactionEvidence(requested,provider) {
    if (!hash(requested) || (await provider.getNetwork()).chainId!==1n) reject();
    const [tx,receipt,currentBlock]=await Promise.all([
        provider.getTransaction(requested),provider.getTransactionReceipt(requested),provider.getBlockNumber()
    ]);
    if (!tx) {
        if (receipt) reject();
        return {hash:requested,found:false,status:'not_found'};
    }
    if (!equal(tx.hash,requested) || !address(tx.from) || !(tx.to===null||address(tx.to)) ||
        !uint(tx.value) || !bytes(tx.data) || !index(tx.nonce) || !positiveHeight(currentBlock)) reject();

    let finalized=false, confirmations=0, status='pending', logs=[], fee=null;
    if (receipt) {
        if (!equal(receipt.hash,requested) || !hash(receipt.blockHash) || !equal(tx.blockHash,receipt.blockHash) ||
            !positiveHeight(receipt.blockNumber) || tx.blockNumber!==receipt.blockNumber ||
            receipt.blockNumber>currentBlock || !index(receipt.index) || tx.index!==receipt.index ||
            !sameAddress(receipt.from,tx.from) || !sameAddress(receipt.to,tx.to) ||
            ![0,1].includes(receipt.status)) reject();
        logs=logsFrom(receipt);
        if (receipt.status===0 && logs.length!==0) reject();

        // Observe the finality head first, then confirm canonical inclusion.
        // Unsupported finality remains false, preserving read-only legacy status.
        let finalBlock=null;
        try { finalBlock=await provider.getBlock('finalized'); } catch { /* no finality evidence */ }
        const canonical=await provider.getBlock(receipt.blockNumber);
        if (!canonical || canonical.number!==receipt.blockNumber ||
            !equal(canonical.hash,receipt.blockHash) || !Array.isArray(canonical.transactions) ||
            !equal(canonical.transactions[receipt.index],requested)) reject();
        if (finalBlock && positiveHeight(finalBlock.number) && hash(finalBlock.hash) &&
            finalBlock.number<=currentBlock && finalBlock.number>=receipt.blockNumber) {
            if (finalBlock.number===receipt.blockNumber && !equal(finalBlock.hash,canonical.hash)) reject();
            finalized=true;
        }
        confirmations=currentBlock-receipt.blockNumber+1;
        status=receipt.status===1?'confirmed':'failed';
        fee=feeFrom(receipt,tx);
    }
    return {found:true,hash:tx.hash,from:tx.from,to:tx.to,value_wei:tx.value.toString(),
        chain_id:'1',input:tx.data,logs,value_eth:ether(tx.value),nonce:tx.nonce,
        block_number:receipt?.blockNumber??null,block_hash:receipt?.blockHash??null,
        finalized,fee_wei:fee,confirmations,status};
}
