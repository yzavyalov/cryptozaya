export function assertEthereumSender(expected, actual) {
    const valid = value => typeof value === "string" && /^0x[0-9a-fA-F]{40}$/.test(value);
    if (!valid(expected) || !valid(actual) || expected.toLowerCase() !== actual.toLowerCase() || /^0x0{40}$/.test(expected)) {
        throw new Error("Signer address mismatch");
    }
}
