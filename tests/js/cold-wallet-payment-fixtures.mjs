export const senderHex = '41'+'11'.repeat(20);
export const recipientHex = '41'+'22'.repeat(20);
export const contractHex = '41a614f803b6fd780986a42c78ec9c7f77e6ded13c';
export const NOW = 1798200000000;
export const vi = n => {
    n=BigInt(n); const b=[];
    while(n>=128n){b.push(Number(n&127n)|128);n >>=7n;}
    b.push(Number(n));return Buffer.from(b);
};
export const bytes = (n,v) => Buffer.concat([vi(n*8+2),vi(v.length),v]);
export const integer = (n,v) => Buffer.concat([vi(n*8),vi(v)]);
const h = (n,v) => bytes(n,Buffer.from(v,'hex'));
export function fixture({asset='TRX', sender=senderHex, recipient=recipientHex,
    units=1234567n, fee=100000000n, now=NOW, extraRaw=Buffer.alloc(0),
    extraContract=Buffer.alloc(0), extraCall=Buffer.alloc(0)}={}) {
    const native=asset==='TRX';
    const value=Buffer.concat([h(1,sender),h(2,native?recipient:contractHex),
        native?integer(3,units):h(4,'a9059cbb'+'0'.repeat(24)+recipient.slice(2)+units.toString(16).padStart(64,'0')),extraCall]);
    const any=Buffer.concat([bytes(1,Buffer.from('type.googleapis.com/protocol.'+(native?'TransferContract':'TriggerSmartContract'))),bytes(2,value)]);
    const c=Buffer.concat([integer(1,native?1:31),bytes(2,any),extraContract]);
    return Buffer.concat([h(1,'abcd'),h(4,'0123456789abcdef'),
        integer(8,now+60000),bytes(11,c),integer(14,now),
        native?Buffer.alloc(0):integer(18,fee),extraRaw]).toString('hex');
}
