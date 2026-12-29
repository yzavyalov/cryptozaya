// A read-only simulation of the exact signed TRC20 call. No signing or broadcast.
import { decodeTronRaw } from '../../resources/js/cold-wallet/tron-raw.mjs';

export async function checkMerchantTokenCall(tron,unsigned) {
    const tx=decodeTronRaw(unsigned);
    if (tx.asset!=='USDT' || tx.contract!=='41a614f803b6fd780986a42c78ec9c7f77e6ded13c' ||
        tx.feeLimit!==100000000n) throw new Error('Unexpected merchant token call.');
    const parameter=tx.recipient.slice(2).padStart(64,'0')+tx.units.toString(16).padStart(64,'0');
    const reply=await tron.fullNode.request('wallet/triggerconstantcontract',{
        owner_address:tx.sender,contract_address:tx.contract,
        function_selector:'transfer(address,uint256)',parameter,visible:false
    },'post');
    // USDT may use the legacy no-return ABI. Require an explicit successful
    // constant result; never accept undefined, false, a revert or garbage.
    if (reply?.result?.result!==true || !Array.isArray(reply.constant_result) ||
        reply.constant_result.length!==1 ||
        !['','0'.repeat(63)+'1'].includes(reply.constant_result[0]))
        throw new Error('Merchant token simulation rejected.');
}
