import { merchantLedgerRoutes } from './controllers/merchant-ledger.controller.mjs';
import { merchantSweepRoutes } from './controllers/merchant-sweep.controller.mjs';
import { walletRoutes } from "./controllers/wallet.controller.mjs";
import { balanceRoutes } from "./controllers/balance.controller.mjs";
import { transactionRoutes } from "./controllers/transaction.controller.mjs";
import { coldWalletRoutes } from "./controllers/cold-wallet.controller.mjs";

export async function registerRoutes(app) {
    await walletRoutes(app);
    await balanceRoutes(app);
    await transactionRoutes(app);
    await coldWalletRoutes(app);
    await merchantSweepRoutes(app);
    await merchantLedgerRoutes(app);
}
