import { Transaction, Interface } from 'ethers';
import { checkedIntent, ETH_CONTRACTS } from '../../../scripts/cold-wallet/gateway-intent.mjs';
import { inspectPayment } from '../../../resources/js/cold-wallet/payment.mjs';

const abi = new Interface(['function transfer(address,uint256)']);
const fail = () => { throw new Error('Ethereum cold payment preparation rejected.'); };

// provider and configured token resolver are injected for offline testing.
export async function prepareEthereum(body,provider,tokenAddress) {
    const {intent,units,cap}=checkedIntent(body,'ethereum');
    if ((await provider.getNetwork()).chainId!==1n) fail();
    const native=intent.asset==='ETH';
    const target=native?intent.recipient:ETH_CONTRACTS[intent.asset];
    if (!native && String(tokenAddress(intent.asset)).toLowerCase()!==target) fail();
    const data=native?'0x':abi.encodeFunctionData('transfer',[intent.recipient,units]);
    const value=native?units:0n;
    const [nonce,fee,gas]=await Promise.all([
        provider.getTransactionCount(intent.sender,'pending'),
        provider.getFeeData(),
        provider.estimateGas({from:intent.sender,to:target,value,data})
    ]);
    if (!Number.isSafeInteger(nonce)||nonce<0 ||
        typeof gas!=='bigint'||gas<=0n ||
        typeof fee?.maxFeePerGas!=='bigint'||fee.maxFeePerGas<=0n ||
        typeof fee.maxPriorityFeePerGas!=='bigint'||fee.maxPriorityFeePerGas<0n ||
        fee.maxPriorityFeePerGas>fee.maxFeePerGas||gas*fee.maxFeePerGas>cap) fail();
    const unsigned=Transaction.from({
        type:2,chainId:1,nonce,to:target,value,data,gasLimit:gas,
        maxFeePerGas:fee.maxFeePerGas,maxPriorityFeePerGas:fee.maxPriorityFeePerGas,accessList:[]
    }).unsignedSerialized;
    return {unsigned,...inspectPayment(intent,unsigned)};
}
