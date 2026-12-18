import crypto from "crypto";
import dotenv from "dotenv";
import path from "path";
import { fileURLToPath } from "url";

// Получаем путь к текущему файлу
const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);

// Загружаем .env из корня проекта
dotenv.config({ path: path.resolve(__dirname, "../../.env") });

// Проверяем, что ключ задан
if (!process.env.ENCRYPT_KEY) {
    throw new Error("ENCRYPT_KEY is not set in .env");
}

const KEY = crypto.createHash("sha256").update(process.env.ENCRYPT_KEY).digest();
const ALGO = "aes-256-gcm";
const hex = (value, length) => typeof value === "string" && value.length === length && /^[0-9a-f]+$/i.test(value);

export function encryptPrivateKey(pk) {
    if (!/^(0x)?[0-9a-f]{64}$/i.test(pk)) throw new Error("Invalid private key");
    const iv = crypto.randomBytes(12);
    const cipher = crypto.createCipheriv(ALGO, KEY, iv);
    const content = Buffer.concat([cipher.update(pk, "utf8"), cipher.final()]);
    return { iv: iv.toString("hex"), tag: cipher.getAuthTag().toString("hex"), content: content.toString("hex") };
}

export function decryptPrivateKey(enc) {
    if (!enc || typeof enc !== "object" || Array.isArray(enc) || !hex(enc.iv, 24) || !hex(enc.tag, 32) || !(hex(enc.content, 128) || hex(enc.content, 132))) {
        throw new Error("Invalid encrypted private key envelope");
    }
    try {
        const decipher = crypto.createDecipheriv(ALGO, KEY, Buffer.from(enc.iv, "hex"), { authTagLength: 16 });
        decipher.setAuthTag(Buffer.from(enc.tag, "hex"));
        return Buffer.concat([decipher.update(Buffer.from(enc.content, "hex")), decipher.final()]).toString("utf8");
    } catch {
        throw new Error("Private key authentication failed");
    }
}

export function decryptPrivateKeySafe(encrypted) {
    let enc;
    try { enc = typeof encrypted === "string" ? JSON.parse(encrypted) : encrypted; }
    catch { throw new Error("Invalid encrypted private key envelope"); }
    const privateKey = decryptPrivateKey(enc);
    if (!/^[0-9a-fA-F]{64}$/.test(privateKey)) throw new Error("Invalid decrypted private key");
    const scalar = BigInt(privateKey.startsWith("0x") ? privateKey : `0x${privateKey}`);
    if (scalar === 0n || scalar >= 0xfffffffffffffffffffffffffffffffebaaedce6af48a03bbfd25e8cd0364141n) throw new Error("Invalid decrypted private key");
    return privateKey;
}
