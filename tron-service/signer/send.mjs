import { assertTronSender, submissionResult } from "./submission.mjs";
import { exactSun } from "./amount.mjs";
import { decryptPrivateKeySafe } from "./crypto.mjs";
import { TOKENS } from "../shared/tokens.mjs";
import path from "path";
import { fileURLToPath } from "node:url";
import fs from "fs";
import { createTronWebWithPrivateKey } from "../shared/tronWebClient.mjs";

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const logFile = path.resolve(__dirname, "../send_logs.log");

function logToFile(...args) {
    const timestamp = new Date().toISOString();
    const message = args
        .map(a => (typeof a === "object" ? JSON.stringify(a, null, 2) : a))
        .join(" ");
    fs.appendFileSync(logFile, `[${timestamp}] ${message}\n`);
}

export async function sendTransaction(token, body) {
    token = token.toUpperCase();

    logToFile("sendTransaction", token, { to: body.to, amount: body.amount });

    const { privateKey: encrypted_private_key, expected_sender, to, amount } = body;
    if (!["TRX","USDT"].includes(token)) throw new Error("Unsupported asset");
    const units = exactSun(amount);
    const privateKey = decryptPrivateKeySafe(encrypted_private_key);

    const tronWeb = createTronWebWithPrivateKey(privateKey);
    assertTronSender(expected_sender, tronWeb.defaultAddress.base58);
    if (typeof to !== "string" || !/^T[1-9A-HJ-NP-Za-km-z]{33}$/.test(to) || !tronWeb.isAddress(to)) throw new Error("Invalid recipient");

    logToFile("tronWeb created", tronWeb.defaultAddress.base58);

    if (token === "TRX") {
        return submissionResult(token, await tronWeb.trx.sendTransaction(to, units));
    }

    const tokenInfo = TOKENS[token];
    if (!tokenInfo || tokenInfo.decimals !== 6) throw new Error("Unknown token or decimals");

    logToFile(
        "SENDING FROM",
        tronWeb.defaultAddress.base58,
        "TO",
        to,
        "AMOUNT",
        amount
    );

    const contract = await tronWeb.contract().at(tokenInfo.address);

    const result = await contract.methods
        .transfer(
            to,
            units
        )
        .send({
            feeLimit: 100_000_000,
            shouldPollResponse: false,
        });
    return submissionResult(token, result);
}
