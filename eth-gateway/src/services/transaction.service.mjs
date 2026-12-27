import {
    Wallet,
    Contract,
    getAddress,
    parseEther,
    parseUnits,
    formatEther,
    formatUnits,
    ZeroAddress
} from "ethers";

import { assertEthereumSender } from "../lib/sender.mjs";
import { decryptPrivateKeySafe } from "../lib/crypto.mjs";
import { getProvider } from "../lib/provider.mjs";
import { logToFile } from "../lib/logger.mjs";

import {
    ERC20_ABI,
    getTokenConfig
} from "../../shared/tokens.mjs";


/**
 * Отправка нативного ETH
 */
export async function sendNativeTransaction({
                                                encrypted_private_key,
                                                expected_sender,
                                                to,
                                                amount
                                            }) {
    logToFile("=== sendNativeTransaction START ===", {
        to,
        amount
    });

    try {
        if (!encrypted_private_key) {
            throw new Error("encrypted_private_key is required");
        }

        if (!to) {
            throw new Error("to is required");
        }

        if (!amount) {
            throw new Error("amount is required");
        }

        const provider = getProvider();
        const privateKey = decryptPrivateKeySafe(
            encrypted_private_key
        );

        const normalizedTo = getAddress(to);

        const wallet = new Wallet(privateKey, provider);
        assertEthereumSender(expected_sender,wallet.address);

        if ((await provider.getNetwork()).chainId !== 1n) throw new Error("Unexpected Ethereum network");
        if (normalizedTo === ZeroAddress || typeof amount !== "string" || parseEther(amount) <= 0n) throw new Error("Invalid transfer");
        const tx = await wallet.sendTransaction({
            to: normalizedTo,
            value: parseEther(String(amount))
        });

        const result = {
            hash: tx.hash,
            from: wallet.address,
            to: normalizedTo,
            amount,
            nonce: tx.nonce
        };

        try { logToFile("Transaction sent:", result); } catch { /* broadcast already happened */ }

        return result;

    } catch (err) {
        logToFile(
            "sendNativeTransaction failed"
        );

        throw err;
    }
}


/**
 * Отправка токенов ERC-20 (USDT, USDC)
 */
export async function sendTokenTransaction({
                                               asset,
                                               contract,
                                               privateKey: encryptedPrivateKey,
                                               expected_sender,
                                               to,
                                               amount
                                           }) {
    logToFile("=== sendTokenTransaction START ===", {
        asset,
        contract,
        to,
        amount
    });

    try {
        // Проверка обязательных параметров

        if (!asset) {
            throw new Error("asset is required");
        }

        if (!contract) {
            throw new Error("contract is required");
        }

        if (!encryptedPrivateKey) {
            throw new Error("privateKey is required");
        }

        if (!to) {
            throw new Error("to is required");
        }

        if (typeof amount !== "string") {
            throw new Error("amount must be a string");
        }

        // Получение конфигурации токена

        const tokenConfig = getTokenConfig(asset);

        const normalizedContract = getAddress(contract);

        const configuredContract = getAddress(
            tokenConfig.address
        );

        if (normalizedContract !== configuredContract) {
            throw new Error(
                `Invalid contract for ${tokenConfig.symbol}`
            );
        }

        // Проверка адреса получателя

        const normalizedTo = getAddress(to);

        if (normalizedTo === ZeroAddress) {
            throw new Error("Invalid recipient: zero address");
        }

        // Проверка суммы

        const normalizedAmount = amount.trim();

        if (!/^\d+(\.\d+)?$/.test(normalizedAmount)) {
            throw new Error("Invalid amount format");
        }

        const fraction = normalizedAmount.split(".")[1] || "";

        if (fraction.length > tokenConfig.decimals) {
            throw new Error("Too many decimal places");
        }

        const amountRaw = parseUnits(
            normalizedAmount,
            tokenConfig.decimals
        );

        if (amountRaw <= 0n) {
            throw new Error("Amount must be greater than zero");
        }

        // Подключение к Ethereum

        const provider = getProvider();

        const network = await provider.getNetwork();

        if (network.chainId !== 1n) {
            throw new Error("Unexpected Ethereum network");
        }

        // Расшифровка приватного ключа

        const privateKey = decryptPrivateKeySafe(
            encryptedPrivateKey
        );

        const wallet = new Wallet(privateKey, provider);
        assertEthereumSender(expected_sender,wallet.address);

        // Подключение к контракту ERC-20

        const tokenContract = new Contract(
            configuredContract,
            ERC20_ABI,
            wallet
        );

        // Проверка decimals контракта

        const contractDecimals = Number(
            await tokenContract.decimals()
        );

        if (contractDecimals !== tokenConfig.decimals) {
            throw new Error("Token decimals mismatch");
        }

        // Проверка баланса токена

        const tokenBalance = await tokenContract.balanceOf(
            wallet.address
        );

        if (tokenBalance < amountRaw) {
            throw new Error(
                `Insufficient ${tokenConfig.symbol} balance`
            );
        }

        // Проверка выполнения transfer без отправки.
        // USDT может не возвращать значение,
        // USDC возвращает boolean.

        const transferRequest =
            await tokenContract.transfer.populateTransaction(
                normalizedTo,
                amountRaw
            );

        const simulationResult = await provider.call({
            ...transferRequest,
            from: wallet.address
        });

        const successResult = `0x${"0".repeat(63)}1`;

        if (
            simulationResult !== "0x" &&
            simulationResult !== successResult
        ) {
            throw new Error("Token transfer simulation failed");
        }

        // Расчёт необходимого количества газа

        const estimatedGas =
            await tokenContract.transfer.estimateGas(
                normalizedTo,
                amountRaw
            );

        // Используем gasLimit, рассчитанный Ethereum RPC

        const gasLimit = estimatedGas;

        // Получение стоимости газа

        const feeData = await provider.getFeeData();

        let feeOverrides;
        let feePerGas;

        if (
            feeData.maxFeePerGas !== null &&
            feeData.maxPriorityFeePerGas !== null
        ) {
            feePerGas = feeData.maxFeePerGas;

            feeOverrides = {
                maxFeePerGas: feeData.maxFeePerGas,
                maxPriorityFeePerGas:
                feeData.maxPriorityFeePerGas
            };
        } else if (feeData.gasPrice !== null) {
            feePerGas = feeData.gasPrice;

            feeOverrides = {
                gasPrice: feeData.gasPrice
            };
        } else {
            throw new Error("Unable to determine gas price");
        }

        if (feePerGas <= 0n) {
            throw new Error("Invalid gas price");
        }

        const maxFee = gasLimit * feePerGas;

        // Проверка баланса ETH для оплаты комиссии

        const ethBalance = await provider.getBalance(
            wallet.address
        );

        if (ethBalance < maxFee) {
            throw new Error(
                "Insufficient ETH balance for transaction fee"
            );
        }

        logToFile("ERC20 transaction prepared:", {
            asset: tokenConfig.symbol,
            contract: configuredContract,
            from: wallet.address,
            to: normalizedTo,
            amount: normalizedAmount,
            amount_raw: amountRaw.toString(),
            token_balance: formatUnits(
                tokenBalance,
                tokenConfig.decimals
            ),
            eth_balance: formatEther(ethBalance),
            gas_limit: gasLimit.toString(),
            max_fee_eth: formatEther(maxFee)
        });

        // Отправка транзакции ERC-20

        const tx = await tokenContract.transfer(
            normalizedTo,
            amountRaw,
            {
                gasLimit,
                ...feeOverrides
            }
        );

        // Формирование результата для Laravel

        const result = {
            hash: tx.hash,
            asset: tokenConfig.symbol,
            contract: configuredContract,
            from: wallet.address,
            to: normalizedTo,
            amount: normalizedAmount,
            amount_raw: amountRaw.toString(),
            decimals: tokenConfig.decimals,
            nonce: tx.nonce,
            gas_limit: gasLimit.toString(),
            max_fee_wei: maxFee.toString(),
            max_fee_eth: formatEther(maxFee)
        };

        // Ошибка логирования после отправки не должна
        // превращать успешную отправку в ошибку API.

        try {
            logToFile("ERC20 transaction sent:", result);
            logToFile("=== sendTokenTransaction END ===\n");
        } catch {
            // Транзакция уже отправлена.
        }

        return result;

    } catch (err) {
        const message =
            err.shortMessage ||
            err.reason ||
            err.message ||
            "ERC20 transaction failed";

        logToFile("sendTokenTransaction error:", {
            code: err.code || null
        });

        throw new Error(message);
    }
}


/**
 * Получение информации о транзакции
 */
export async function getTransactionByHash(hash) {
    logToFile("=== getTransactionByHash START ===", {
        hash
    });

    try {
        if (!hash) {
            throw new Error("hash is required");
        }

        const provider = getProvider();

        const [tx, receipt, currentBlock] =
            await Promise.all([
                provider.getTransaction(hash),
                provider.getTransactionReceipt(hash),
                provider.getBlockNumber()
            ]);

        if (!tx) {
            const notFoundResult = {
                hash,
                found: false,
                status: "not_found"
            };

            logToFile(
                "Transaction not found:",
                notFoundResult
            );

            logToFile(
                "=== getTransactionByHash END ===\n"
            );

            return notFoundResult;
        }

        const network = await provider.getNetwork();
        if (network.chainId !== 1n) throw new Error("Unexpected chain");
        if (receipt) {
            const canonical = await provider.getBlock(receipt.blockNumber);
            if (!canonical || canonical.hash !== receipt.blockHash || tx.blockHash !== receipt.blockHash) throw new Error("Noncanonical receipt");
        }
        let finalized = false;
        if (receipt) {
            try {
                const finalBlock = await provider.getBlock("finalized");
                finalized = !!finalBlock && finalBlock.number >= receipt.blockNumber;
            } catch { finalized = false; }
        }
        let confirmations = 0;
        let status = "pending";

        if (receipt?.blockNumber) {
            confirmations = Math.max(
                currentBlock - receipt.blockNumber + 1,
                0
            );

            status = receipt.status === 1
                ? "confirmed"
                : "failed";
        }

        let actualFee = null;
        if (receipt && typeof receipt.gasUsed === 'bigint' && typeof receipt.gasPrice === 'bigint') {
            actualFee=receipt.gasUsed*receipt.gasPrice;
            if (receipt.blobGasUsed!=null || receipt.blobGasPrice!=null) {
                actualFee=typeof receipt.blobGasUsed==='bigint' && typeof receipt.blobGasPrice==='bigint'
                    ? actualFee+receipt.blobGasUsed*receipt.blobGasPrice : null;
            }
        }
        const result = {
            found: true,
            hash: tx.hash,
            from: tx.from,
            to: tx.to,
            value_wei: tx.value.toString(),
            chain_id: network.chainId.toString(),
            input: tx.data,
            logs: receipt?.logs.map(l => ({address:l.address, topics:Array.from(l.topics), data:l.data, index:l.index})) ?? [],
            value_eth: formatEther(tx.value),
            nonce: tx.nonce,
            block_number: receipt?.blockNumber ?? null,
            block_hash: receipt?.blockHash ?? null,
            finalized,
            fee_wei: actualFee===null?null:actualFee.toString(),
            confirmations,
            status
        };

        logToFile("Transaction result:", result);
        logToFile("=== getTransactionByHash END ===\n");

        return result;

    } catch (err) {
        logToFile(
            "getTransactionByHash error:",
            err.message || err
        );

        throw err;
    }
}
