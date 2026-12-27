import { TOKENS } from "../shared/tokens.mjs";
import { exactSun } from "./amount.mjs";

// Read-only conservative reserve; never estimates zero on a failed lookup.
export async function tronPreflight(tron, {asset,from,to,amount}) {
    if (!["TRX", "USDT"].includes(asset) || !tron.isAddress(from) || !tron.isAddress(to)) throw new Error("Invalid transfer");
    exactSun(amount);
    const native = await tron.trx.getBalance(from);
    if (!Number.isSafeInteger(native) || native < 0) throw new Error("Invalid balance");
    let balance = String(native);
    let fee = 100000000n; // token signer feeLimit, plus separate bandwidth reserve below
    const params = await tron.trx.getChainParameters();
    const price = params.find(p => p.key === "getTransactionFee")?.value;
    if (!Number.isSafeInteger(price) || price <= 0) throw new Error("Invalid bandwidth price");
    // Conservative bandwidth reserve for standard single-signature transfers.
    const bandwidth = BigInt(price) * 1024n;
    if (asset === "TRX") {
        const activation = params.find(p => p.key === "getCreateNewAccountFeeInSystemContract")?.value;
        const accountFee = params.find(p => p.key === "getCreateAccountFee")?.value;
        if (![activation, accountFee].every(v => Number.isSafeInteger(v) && v >= 0)) throw new Error("Invalid activation fee");
        fee = BigInt(activation) + BigInt(accountFee);
    } else {
        const contract = await tron.contract([{constant:true,inputs:[{name:"owner",type:"address"}],name:"balanceOf",outputs:[{name:"",type:"uint256"}],type:"function"}], TOKENS.USDT.address);
        balance = (await contract.balanceOf(from).call({from})).toString();
        if (!/^[0-9]+$/.test(balance)) throw new Error("Invalid token balance");
    }
    return {asset_units:balance,native_units:String(native),fee_units:String(fee+bandwidth)};
}
