import test from 'node:test';
import assert from 'node:assert/strict';
import * as eth from '../../eth-gateway/shared/internalHmac.mjs';
import * as tron from '../../tron-service/shared/internalHmac.mjs';
const body='{"network":"tron","amount":"1"}';
const secret='x'.repeat(64),path='/cold-wallet/prepare',nonce='ab'.repeat(16);
for(const [name,module] of [['ETH',eth],['TRON',tron]]){
    test(name+' HMAC matches PHP vector',()=>{
        assert.equal(module.signature(secret,'POST',path,'1798200000',nonce,body),'25e6ef26e5f1c2dde8141cac2d96ed8fb277648f9325bfe8dfb86c9b2a94d65e');
    });
    test(name+' HMAC accepts exact bytes once and rejects mutations',()=>{
        const ts=String(Math.floor(Date.now()/1000));
        const headers={'x-signature':module.signature(secret,'POST',path,ts,nonce,body),'x-timestamp':ts,'x-nonce':nonce};
        const verify=module.verifier();
        assert.equal(verify(secret,'POST',path,headers,body+' '),401);
        assert.equal(verify(secret,'POST','/cold-wallet/broadcast',headers,body),401);
        assert.equal(verify(secret,'POST',path,headers,body),200);
        assert.equal(verify(secret,'POST',path,headers,body),409);
    });
}
