import assert from 'node:assert/strict';
import { exactSun } from './tron-service/signer/amount.mjs';
assert.equal(exactSun('0.000001'),1);
assert.equal(exactSun('1.000001'),1000001);
assert.equal(exactSun('9007199254.740991'),Number.MAX_SAFE_INTEGER);
for (const value of ['0','-1','1e3','1.0000001','9007199254.740992',' 1',1,null]) assert.throws(()=>exactSun(value));
console.log('PASS: exact TRON units, precision, safe integer bound, invalid inputs');
