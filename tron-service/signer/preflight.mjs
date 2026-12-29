import { TOKENS } from "../shared/tokens.mjs";
import { exactSun } from "./amount.mjs";

function parameter(params,key,allowZero=false) {
    if (!Array.isArray(params)) throw new Error("Invalid chain parameters");
    const matches=params.filter(p=>p?.key===key);
    const value=matches[0]?.value;
    if (matches.length!==1 || !Number.isSafeInteger(value) || value<0 || (!allowZero && value===0))
        throw new Error("Invalid chain parameter");
    return value;
}

export function exactTokenBalance(value) {
    if (typeof value==="number" && (!Number.isSafeInteger(value) || value<0)) throw new Error("Inexact token balance");
    if (value==null || typeof value==="boolean" || Array.isArray(value)) throw new Error("Invalid token balance");
    const text=value.toString();
    if (!/^[0-9]{1,78}$/.test(text)) throw new Error("Invalid token balance");
    return BigInt(text).toString();
}

// Read-only conservative reserve; never estimates zero on a failed lookup.
export async function tronPreflight(tron, {asset,from,to,amount}) {
    if (!["TRX", "USDT"].includes(asset) || !tron.isAddress(from) || !tron.isAddress(to)) throw new Error("Invalid transfer");
    exactSun(amount);
    const native = await tron.trx.getBalance(from);
    if (!Number.isSafeInteger(native) || native < 0) throw new Error("Invalid balance");
    let balance = String(native);
    let fee = 100000000n; // token signer feeLimit, plus separate bandwidth reserve below
    const params = await tron.trx.getChainParameters();
    const price = parameter(params,"getTransactionFee");
    // Conservative bandwidth reserve for standard single-signature transfers.
    const bandwidth = BigInt(price) * 1024n;
    if (asset === "TRX") {
        const activation = parameter(params,"getCreateNewAccountFeeInSystemContract",true);
        const accountFee = parameter(params,"getCreateAccountFee",true);
        fee = BigInt(activation) + BigInt(accountFee);
    } else {
        const contract = await tron.contract([{constant:true,inputs:[{name:"owner",type:"address"}],name:"balanceOf",outputs:[{name:"",type:"uint256"}],type:"function"}], TOKENS.USDT.address);
        balance = exactTokenBalance(await contract.balanceOf(from).call({from}));
    }
    return {asset_units:balance,native_units:String(native),fee_units:String(fee+bandwidth)};
}
