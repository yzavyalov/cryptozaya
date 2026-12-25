import { stdin } from 'node:process';

import { verifyOwnershipRequest } from './ownership-request.mjs';

async function main() {
    const chunks = [];
    let size = 0;

    for await (const chunk of stdin) {
        size += chunk.length;

        if (size > 16384) {
            throw new Error('Request too large');
        }

        chunks.push(chunk);
    }

    const request = JSON.parse(
        Buffer.concat(chunks).toString('utf8')
    );

    const result = verifyOwnershipRequest(request, request?.network);
    console.log(JSON.stringify(result));
    process.exitCode = 0;
}

main().catch(() => {
    console.log(JSON.stringify({
        valid: false,
    }));

    process.exitCode = 1;
});
