import express from "express";
import { commission } from "../../wallet/commission.mjs";

import { getTronWeb } from "../../shared/tronWebClient.mjs";
import { TOKENS } from "../../shared/tokens.mjs";
import { tronPreflight, exactTokenBalance } from "../../signer/preflight.mjs";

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
            units = exactTokenBalance(await contract.balanceOf(address).call({from:address}));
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
        res.json(await tronPreflight(tron, {asset,from,to,amount}));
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
