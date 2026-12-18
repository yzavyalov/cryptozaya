import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

// No imports of the live services, no RPC, no access to keys, no transaction.
const roots = [
    {url: new URL("file:///C:/xampp/my%20app/tron-service/"), impl:path.win32, windows:true, root:"C:\\xampp\\my app\\tron-service"},
    {url: new URL("file:///opt/my%20app/tron-service/"), impl:path.posix, windows:false, root:"/opt/my app/tron-service"},
];
const modules = [
    ["signer/send.mjs", "send_logs.log"],
    ["wallet/wallet.mjs", "wallet_token.log"],
    ["wallet/commission.mjs", "comission_token.log"],
    ["scanner/saveWallets.mjs", "../.env"],
];
for (const [module, target] of modules) {
    const source = readFileSync(new URL(`./tron-service/${module}`, import.meta.url), "utf8");
    assert.match(source, /import\s*\{\s*fileURLToPath\s*\}\s*from\s*["']node:url["']/);
    assert.match(source, /path\.dirname\(fileURLToPath\(import\.meta\.url\)\)/);
    assert.doesNotMatch(source, /new URL\(import\.meta\.url\)\.pathname/);
    for (const {url, impl, windows, root} of roots) {
        const filename = fileURLToPath(new URL(module, url), {windows});
        const actual = impl.resolve(impl.dirname(filename), "..", target);
        assert.equal(actual, impl.resolve(root, target));
    }
}
console.log("PASS: TRON paths on Windows and Linux including spaces; no RPC or broadcast");
