import fs from 'node:fs';
import path from 'node:path';
import { randomBytes } from 'node:crypto';

export const RPC_CREDIT_COSTS = Object.freeze({
    getnowblock: 80,
    getblockbynum: 80,
    gettransactioninfobyblocknum: 1000,
    gettransactioninfobyid: 80,
    eth_getLogs: 255,
});

export const DEFAULT_DAILY_CREDIT_LIMIT = 10_000_000;
const ACCOUNT_DAILY_LIMIT = 30_000_000;
const DAY_MS = 86_400_000;
const PAUSE_REASONS = new Set([
    null, 'initial_hold', 'local_credit_budget_exhausted', 'provider_daily_quota_exceeded',
]);

export function parseDailyCreditLimit(value = String(DEFAULT_DAILY_CREDIT_LIMIT)) {
    if (typeof value !== 'string' || !/^[1-9][0-9]*$/.test(value)) {
        throw new Error('Invalid TRON_SCAN_DAILY_CREDIT_LIMIT');
    }
    const limit = Number(value);
    if (!Number.isSafeInteger(limit) || limit > ACCOUNT_DAILY_LIMIT) {
        throw new Error('Invalid TRON_SCAN_DAILY_CREDIT_LIMIT');
    }
    return limit;
}

function utcDay(now) {
    if (!Number.isSafeInteger(now) || now < 0 || !Number.isFinite(new Date(now).getTime())) {
        throw new Error('Invalid scanner budget clock');
    }
    return new Date(now).toISOString().slice(0, 10);
}

function nextUtcDayDelay(now) {
    return DAY_MS - now % DAY_MS + 5000;
}

function initialState(day, pause = null) {
    return { version: 1, utc_day: day, spent: 0, pause };
}

function validState(state) {
    return state && state.version === 1 &&
        typeof state.utc_day === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(state.utc_day) &&
        Number.isFinite(Date.parse(state.utc_day + 'T00:00:00.000Z')) &&
        utcDay(Date.parse(state.utc_day + 'T00:00:00.000Z')) === state.utc_day &&
        Number.isSafeInteger(state.spent) && state.spent >= 0 &&
        state.spent <= ACCOUNT_DAILY_LIMIT && PAUSE_REASONS.has(state.pause);
}

function syncDirectory(file) {
    // POSIX directory fsync makes rename durable. Windows does not support this
    // directory handle operation; the data file itself is still fsynced.
    if (process.platform !== 'win32') {
        const fd = fs.openSync(path.dirname(file), 'r');
        try { fs.fsyncSync(fd); }
        finally { fs.closeSync(fd); }
    }
}

function writeExclusive(file, state) {
    const fd = fs.openSync(file, 'wx', 0o600);
    try {
        fs.writeFileSync(fd, JSON.stringify(state) + '\n');
        fs.fsyncSync(fd);
    } finally { fs.closeSync(fd); }
}

function replaceState(file, state) {
    const tmp = file + '.' + randomBytes(8).toString('hex') + '.tmp';
    try {
        writeExclusive(tmp, state);
        fs.renameSync(tmp, file);
        syncDirectory(file);
    } finally {
        if (fs.existsSync(tmp)) fs.unlinkSync(tmp);
    }
}

/** Explicit, one-time initialization only. Never replaces existing state. */
export function initializeCreditBudget(file, { now = Date.now(), holdToday = true } = {}) {
    if (typeof holdToday !== 'boolean') throw new Error('Invalid initialization policy');
    const state = initialState(utcDay(now), holdToday ? 'initial_hold' : null);
    writeExclusive(file, state);
    syncDirectory(file);
    return state;
}

export class CreditBudgetError extends Error {
    constructor(reason, retryAfterMs, dailyQuota = false) {
        super('Scanner credit budget: ' + reason);
        this.name = 'CreditBudgetError';
        this.creditBudget = true;
        this.dailyQuota = dailyQuota;
        this.retryAfterMs = retryAfterMs;
    }
}

/** One writer, protected by the scanner's existing exclusive cursor lock. */
export function createDailyCreditBudget(file, { limit = DEFAULT_DAILY_CREDIT_LIMIT, clock = Date.now } = {}) {
    if (typeof file !== 'string' || !file || typeof clock !== 'function') throw new Error('Invalid scanner budget configuration');
    if (!Number.isSafeInteger(limit) || limit < 1 || limit > ACCOUNT_DAILY_LIMIT) throw new Error('Invalid scanner budget limit');
    let cached = null;
    let stateOk = false;
    let writeFailed = false;

    function read(now) {
        try {
            if (writeFailed || !fs.lstatSync(file).isFile()) throw new Error('Budget state unavailable');
            const state = JSON.parse(fs.readFileSync(file, 'utf8'));
            const today = utcDay(now);
            if (!validState(state) || state.utc_day > today) throw new Error('Invalid budget state');
            cached = state.utc_day === today ? state : initialState(today);
            stateOk = true;
            return cached;
        } catch {
            stateOk = false;
            throw new CreditBudgetError('budget_state_unavailable', 900000);
        }
    }

    function save(state) {
        try {
            replaceState(file, state);
            cached = state;
            stateOk = true;
        } catch {
            // Do not continue writing or requesting until operator review/restart.
            stateOk = false;
            writeFailed = true;
            throw new CreditBudgetError('budget_state_write_failed', 900000);
        }
    }

    function paused(reason, now) {
        return new CreditBudgetError(reason, nextUtcDayDelay(now), reason === 'provider_daily_quota_exceeded');
    }

    return {
        reserve(method) {
            if (!Object.hasOwn(RPC_CREDIT_COSTS, method)) throw new Error('Unknown scanner RPC credit cost');
            const now = clock();
            const state = read(now);
            if (state.pause !== null) throw paused(state.pause, now);
            // Give the existing 20-second HTTP timeout a margin before UTC rollover.
            if (DAY_MS - now % DAY_MS <= 30000) throw paused('utc_rollover_hold', now);
            const cost = RPC_CREDIT_COSTS[method];
            if (state.spent + cost > limit) {
                save({ ...state, pause: 'local_credit_budget_exhausted' });
                throw paused('local_credit_budget_exhausted', now);
            }
            // Persist first, including requests that later fail or have uncertain status.
            save({ ...state, spent: state.spent + cost });
        },
        providerQuota() {
            const now = clock();
            const state = read(now);
            save({ ...state, pause: 'provider_daily_quota_exceeded' });
            return paused('provider_daily_quota_exceeded', now);
        },
        stats() {
            // Metrics must not throw while reporting a storage failure.
            return {
                scanner_credit_day_utc: cached?.utc_day ?? 'unknown',
                scanner_credit_limit: limit,
                scanner_credit_spent: cached?.spent ?? 'unknown',
                scanner_credit_remaining: stateOk && cached ? (cached.pause ? 0 : Math.max(0, limit - cached.spent)) : 'unknown',
                scanner_credit_pause: cached?.pause ?? 'none',
                scanner_credit_state_ok: stateOk ? 1 : 0,
            };
        },
    };
}
