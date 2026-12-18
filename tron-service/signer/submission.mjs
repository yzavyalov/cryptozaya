export function assertTronSender(expected, actual) {
    if (typeof expected !== "string" || !/^T[1-9A-HJ-NP-Za-km-z]{33}$/.test(expected) || expected !== actual) {
        throw new Error("Signer address mismatch");
    }
}

export function submissionResult(asset, reply) {
    const hash = asset === "TRX"
        ? (reply?.result === true ? reply.transaction?.txID ?? reply.txid : null)
        : reply;
    if (typeof hash !== "string" || !/^[a-fA-F0-9]{64}$/.test(hash)) {
        throw new Error("Uncertain submission");
    }
    // A broadcast acknowledgement is not proof of inclusion or success.
    return {code:"SUCCESS", txid:hash.toLowerCase(), status:"submitted"};
}
