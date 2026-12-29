import { fileURLToPath } from 'node:url';
import { initializeCreditBudget } from './dailyCreditBudget.mjs';

const args = process.argv.slice(2);
if (args.length !== 1 || !['--hold-today', '--fresh-day'].includes(args[0])) {
    console.error('Use --hold-today (safe default for an exhausted day) or --fresh-day (only after verified unused scanner quota).');
    process.exitCode = 1;
} else {
    const file = fileURLToPath(new URL('../scanner_state_v2.json.credit-budget.json', import.meta.url));
    try {
        const state = initializeCreditBudget(file, { holdToday: args[0] === '--hold-today' });
        console.info('Initialized scanner credit budget:', JSON.stringify(state));
    } catch (error) {
        console.error(error?.code === 'EEXIST' ? 'Budget state already exists; unchanged.' : 'Budget state initialization failed; inspect permissions and existing state.');
        process.exitCode = 1;
    }
}
