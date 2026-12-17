// Guards for two bugs that were easy to miss (run: node tests/js/assets.test.mjs)
//  1. a page uses a library but never loads it ("Chart is not defined" on the old Reports page)
//  2. a PHP file prints something before <?php, which corrupts images and PDFs sent by the API
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
let n = 0;
const t = (name, fn) => { fn(); n++; console.log('  ok  -', name); };

t('every library a page draws with is actually loaded by that page', () => {
  const bad = [];
  for (const f of fs.readdirSync(path.join(root, 'pages')).filter((x) => x.endsWith('.html'))) {
    const html = fs.readFileSync(path.join(root, 'pages', f), 'utf8');
    if (/new Chart\(/.test(html) && !/chart(\.umd)?(\.min)?\.js|chart\.js/i.test(html.replace(/new Chart\(/g, ''))) bad.push(f);
  }
  assert.deepEqual(bad, [], 'pages use Chart without loading Chart.js');
});

t('no PHP file starts with output (blank line, BOM) before <?php', () => {
  const bad = [];
  const walk = (dir) => {
    for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
      if (e.name === 'node_modules') continue;
      const p = path.join(dir, e.name);
      if (e.isDirectory()) walk(p);
      else if (e.name.endsWith('.php') && !fs.readFileSync(p).subarray(0, 5).equals(Buffer.from('<?php'))) bad.push(path.relative(root, p));
    }
  };
  walk(path.join(root, 'backend'));
  assert.deepEqual(bad, []);
});

console.log(`\n${n} tests passed`);
