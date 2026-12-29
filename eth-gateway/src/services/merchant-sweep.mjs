import { Transaction, Contract, Interface, getAddress } from 'ethers';
import { checkedIntent, ETH_CONTRACTS, exactFields } from '../../../scripts/cold-wallet/gateway-intent.mjs';
import { verifyPayment } from '../../../resources/js/cold-wallet/payment.mjs';
import { signSweep } from '../../../scripts/merchant-sweep/sign.mjs';
import { prepareEthereum } from './cold-wallet.service.mjs';
import { broadcastEthereum } from './cold-wallet-broadcast.mjs';

const abi = new Interface(['function transfer(address,uint256)','function balanceOf(address) view returns(uint256)']);
const fail = () => { throw new Error('Sweep funds or identity unavailable.'); };

export async function checkEthereumFunds(intent, prepared, provider, tokenAddress) {
    const { units, cap } = checkedIntent(intent, 'ethereum');
    const tx = Transaction.from(prepared.unsigned);
    const native = intent.asset === 'ETH';
    if ((await provider.getNetwork()).chainId !== 1n) fail();
    const [latest,pending,balance] = await Promise.all([
        provider.getTransactionCount(intent.sender,'latest'),
        provider.getTransactionCount(intent.sender,'pending'),
        provider.getBalance(intent.sender,'latest')
    ]);
    if (latest !== pending || pending !== tx.nonce || typeof balance !== 'bigint') fail();
    const fee = tx.gasLimit * tx.maxFeePerGas;
    if (fee <= 0n || fee > cap || balance < fee + (native ? units : 0n)) fail();
    if (!native) {
        const address = getAddress(tokenAddress(intent.asset)).toLowerCase();
        if (address !== ETH_CONTRACTS[intent.asset]) fail();
        const contract = new Contract(address, abi, provider);
        if (await contract.balanceOf(intent.sender) < units) fail();
        const result = await provider.call({from:intent.sender,to:address,data:tx.data,value:0n});
        if (result !== '0x'+'0'.repeat(63)+'1' && !(intent.asset==='USDT' && result==='0x')) fail();
    }
}

export function prepareMerchantEthereum(body, provider, tokenAddress, decrypt) {
    return signSweep(body, 'ethereum',
        intent => prepareEthereum(intent, provider, tokenAddress), decrypt,
        (intent, prepared) => checkEthereumFunds(intent, prepared, provider, tokenAddress));
}

export async function broadcastMerchantEthereum(body, provider, tokenAddress) {
    exactFields(body,['intent','unsigned','signature','expectedHash']);
    const { intent } = checkedIntent(body.intent, 'ethereum');
    if (verifyPayment(intent,body.unsigned,body.signature).hash !== body.expectedHash) fail();
    await checkEthereumFunds(intent, {unsigned:body.unsigned}, provider, tokenAddress);
    const tx=Transaction.from(body.unsigned);
    const gas=await provider.estimateGas({from:intent.sender,to:tx.to,value:tx.value,data:tx.data});
    if (typeof gas!=='bigint' || gas<=0n || gas>tx.gasLimit) fail();
    return broadcastEthereum(body, provider);
}
