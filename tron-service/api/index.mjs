import express from "express";
import dotenv from "dotenv";
import path from "path";
import { fileURLToPath } from "url";

import verifyHmac from "./middlewares/verifyHmac.mjs";
import merchantSweepRoutes from "./routes/merchant-sweep.mjs";
import coldWalletRoutes from "./routes/cold-wallet.mjs";

import walletRoutes from "./routes/wallet.mjs";
import sendRoutes from "./routes/send.mjs";
import balanceRoutes from "./routes/balance.mjs";

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
dotenv.config({ path: path.resolve(__dirname, "../../.env") });

const app = express();
app.use(express.json({limit: "1mb", verify(req, res, buf) { req.rawBody = Buffer.from(buf); }}));

// 🔐 защита ВСЕХ запросов к сервису
app.use(verifyHmac);

// routes
app.use("/wallet", walletRoutes);
app.use("/send", sendRoutes);
app.use("/cold-wallet", coldWalletRoutes);
app.use("/merchant-sweep", merchantSweepRoutes);
app.use("/", balanceRoutes);

const PORT = process.env.API_PORT || 4000;
app.listen(PORT, "127.0.0.1", () => {
    console.log(`🚀 Tron API running on port ${PORT}`);
});

