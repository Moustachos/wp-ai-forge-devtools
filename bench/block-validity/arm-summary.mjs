// Invalid-block share per model for one exported campaign arm (S26 decision rule).
// Reads <dir>/editor.jsonl, written by editor.mjs. Templates are left out.
//
//   node arm-summary.mjs --dir=out/<arm>

import { createReadStream } from 'node:fs';
import { createInterface } from 'node:readline';

const args = Object.fromEntries(process.argv.slice(2).map((a) => a.replace(/^--/, '').split('=')));
if (!args.dir) {
    process.stderr.write('usage: node arm-summary.mjs --dir=out/<arm>\n');
    process.exit(1);
}

const byModel = new Map();
const lines = createInterface({ input: createReadStream(`${args.dir}/editor.jsonl`), crlfDelay: Infinity });

for await (const line of lines) {
    if (!line.trim()) continue;
    const row = JSON.parse(line);
    if (row.kind !== 'generation') continue;

    const model = row.model_id ?? '?';
    const acc = byModel.get(model) ?? { docs: 0, docsWithInvalid: 0, blocks: 0, invalid: 0 };
    acc.docs += 1;
    acc.blocks += row.blocks ?? 0;
    acc.invalid += (row.invalid ?? []).length;
    if ((row.invalid ?? []).length > 0) acc.docsWithInvalid += 1;
    byModel.set(model, acc);
}

console.log('| model | generations | with an invalid block | blocks | invalid | invalid share |');
console.log('|---|---|---|---|---|---|');
for (const [model, a] of [...byModel.entries()].sort()) {
    const share = a.blocks > 0 ? (100 * a.invalid) / a.blocks : 0;
    console.log(`| ${model} | ${a.docs} | ${a.docsWithInvalid} | ${a.blocks} | ${a.invalid} | ${share.toFixed(2)} % |`);
}
