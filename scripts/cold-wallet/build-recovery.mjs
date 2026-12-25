import { build } from 'esbuild';

import {
    readFile,
    writeFile,
    mkdir,
} from 'node:fs/promises';

import { createHash } from 'node:crypto';
import { fileURLToPath } from 'node:url';
import { join } from 'node:path';

const root = fileURLToPath(
    new URL('../../', import.meta.url)
);

const sourceDirectory = join(
    root,
    'resources',
    'cold-wallet-recovery'
);

const outputDirectory = join(
    root,
    'dist',
    'cold-wallet'
);

const result = await build({
    entryPoints: [
        join(sourceDirectory, 'recovery.mjs'),
    ],

    bundle: true,
    platform: 'browser',
    format: 'iife',
    target: ['es2022'],
    minify: true,
    sourcemap: false,
    write: false,
    legalComments: 'inline',
});

if (result.outputFiles.length !== 1) {
    throw new Error('Expected one JavaScript bundle');
}

const javascript = result.outputFiles[0].text
    .replace(/<\/script/gi, '<\\/script');

const template = await readFile(
    join(sourceDirectory, 'index.html'),
    'utf8'
);

const marker = '<!-- ZAYA_RECOVERY_BUNDLE -->';

if (template.split(marker).length !== 2) {
    throw new Error('Invalid HTML bundle marker');
}

const html = template.replace(
    marker,
    () => `<script>\n${javascript}\n</script>`
);

await mkdir(outputDirectory, {
    recursive: true,
});

const outputFile = join(
    outputDirectory,
    'zaya-wallet-recovery.html'
);

await writeFile(outputFile, html, 'utf8');

const checksum = createHash('sha256')
    .update(html, 'utf8')
    .digest('hex');

await writeFile(
    join(outputDirectory, 'SHA256.txt'),
    `${checksum}  zaya-wallet-recovery.html\n`,
    'utf8'
);

console.log('\n===== RECOVERY TOOL BUILT =====');
console.log('File:', outputFile);
console.log('Size:', Buffer.byteLength(html), 'bytes');
console.log('SHA256:', checksum);
