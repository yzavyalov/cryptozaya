import express from "express";
import { commission } from "../../wallet/commission.mjs";

import { getTronWeb } from "../../shared/tronWebClient.mjs";
import { TOKENS } from "../../shared/tokens.mjs";
import { exactSun } from "../../signer/amount.mjs";

const router = express.Router();

// Read-only exact balances; RPC failures are not represented as zero.
router.get("/exact-balance/:asset/:address", async (req, res) => {
    try {
        const { asset, address } = req.params;
        const tron = getTronWeb();
        if (!["TRX", "USDT"].includes(asset) || !tron.isAddress(address)) return res.status(400).json({error:"Invalid balance request"});
        let units;
        if (asset === "TRX") {
            const value = await tron.trx.getBalance(address);
            if (!Number.isSafeInteger(value) || value < 0) throw new Error("Invalid balance");
            units = String(value);
        } else {
            const contract = await tron.contract([{constant:true,inputs:[{name:"owner",type:"address"}],name:"balanceOf",outputs:[{name:"",type:"uint256"}],type:"function"}], TOKENS.USDT.address);
            units = (await contract.balanceOf(address).call({from:address})).toString();
        }
        if (!/^[0-9]{1,78}$/.test(units)) throw new Error("Invalid balance");
        res.json({units});
    } catch { res.status(503).json({error:"Balance unavailable"}); }
});

// Conservative reserves: no credit for staked resources. Fail closed on RPC errors.
router.post("/preflight", async (req, res) => {
    try {
        const { asset, from, to, amount } = req.body;
        const tron = getTronWeb();
        if (!["TRX", "USDT"].includes(asset) || !tron.isAddress(from) || !tron.isAddress(to)) throw new Error("Invalid transfer");
        const units = exactSun(amount);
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
        res.json({asset_units:balance,native_units:String(native),fee_units:String(fee+bandwidth)});
    } catch {
        res.status(503).json({error:"Preflight unavailable"});
    }
});


router.post("/estimate-fee", async (req, res) => {
    try {
        // 1. Получаем данные из тела запроса
        const { token, from, to, amount } = req.body;

        // 2. Проверяем наличие обязательных данных
        if (!token || !from || !to || !amount) {
            return res.status(400).json({ error: "Missing required parameters" });
        }

        // 3. Вызываем функцию расчета (передаем параметры, если commission их принимает)
        const result = await commission(token, from, to, amount);

        // 4. Возвращаем результат в формате JSON
        res.json(result);
    } catch {
        res.status(500).json({ error: "We were unable to calculate the commission." });
    }
});

export default router;
