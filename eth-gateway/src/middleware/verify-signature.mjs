import {
    createHmac,
    timingSafeEqual,
    createHash
} from "node:crypto";

const MAX_TIME_DIFF = 60;
const NONCE_TTL = 120;
const MAX_NONCES = 100000;

const usedNonces = new Map();

export async function verifySignature(request, reply) {

    const secret = process.env.ETH_SERVICE_SECRET;

    if (!secret || secret.length < 64) {
        request.log.error("ETH_SERVICE_SECRET is not configured");

        return reply.code(503).send({
            ok: false,
            error: "Service authentication unavailable"
        });
    }

    const signature = request.headers["x-signature"];
    const timestamp = request.headers["x-timestamp"];
    const nonce = request.headers["x-nonce"];

    if (
        typeof signature !== "string" ||
        typeof timestamp !== "string" ||
        typeof nonce !== "string" ||
        !/^[a-f0-9]{64}$/i.test(signature) ||
        !/^\d{10}$/.test(timestamp) ||
        !/^[a-f0-9]{32}$/i.test(nonce)
    ) {
        return reply.code(401).send({
            ok: false,
            error: "Invalid authentication headers"
        });
    }

    const now = Math.floor(Date.now() / 1000);
    const requestTime = Number(timestamp);

    if (Math.abs(now - requestTime) > MAX_TIME_DIFF) {
        return reply.code(401).send({
            ok: false,
            error: "Request timestamp expired"
        });
    }

    const rawBody = request.rawBody;

    if (
        request.method === "POST" &&
        !Buffer.isBuffer(rawBody)
    ) {
        return reply.code(500).send({
            ok: false,
            error: "Request body verification unavailable"
        });
    }

    const bodyHash = createHash("sha256")
        .update(rawBody ?? "")
        .digest("hex");

    const payload = [
        request.method.toUpperCase(),
        request.raw.url,
        timestamp,
        nonce,
        bodyHash
    ].join("\n");

    const expectedSignature = createHmac("sha256", secret)
        .update(payload)
        .digest();

    const receivedSignature = Buffer.from(
        signature,
        "hex"
    );

    if (
        receivedSignature.length !== expectedSignature.length ||
        !timingSafeEqual(
            receivedSignature,
            expectedSignature
        )
    ) {
        return reply.code(401).send({
            ok: false,
            error: "Invalid request signature"
        });
    }

    // Удаляем просроченные nonce.

    for (const [key, expiresAt] of usedNonces) {
        if (expiresAt <= now) {
            usedNonces.delete(key);
        }
    }

    // Защита от повторного использования запроса.

    if (usedNonces.has(nonce)) {
        return reply.code(409).send({
            ok: false,
            error: "Duplicate request"
        });
    }

    if (usedNonces.size >= MAX_NONCES) {
        return reply.code(503).send({
            ok: false,
            error: "Authentication capacity exceeded"
        });
    }

    usedNonces.set(nonce, now + NONCE_TTL + 1);
}
