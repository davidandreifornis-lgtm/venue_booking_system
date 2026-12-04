// Static check: every page/module parses, every ES import resolves, every imported name is really exported,
// and every page's inline module script is syntactically valid. (Run: node tests/js/check-imports.mjs)
import fs from 'node:fs';
import path from 'node:path';
import { execFileSync } from 'node:child_process';

const root = path.resolve(new URL('../../', import.meta.url).pathname);
const problems = [];
const exportsCache = new Map();

function exportsOf(file) {
  if (exportsCache.has(file)) return exportsCache.get(file);
  const src = fs.readFileSync(file, 'utf8');
  const names = new Set();
  for (const m of src.matchAll(/export\s+(?:async\s+)?(?:function\*?|const|let|var|class)\s+([A-Za-z0-9_$]+)/g)) names.add(m[1]);
  for (const m of src.matchAll(/export\s*\{([^}]*)\}/g)) m[1].split(',').forEach((s) => { const n = s.trim().split(/\s+as\s+/).pop(); if (n) names.add(n); });
  if (/export\s+default/.test(src)) names.add('default');
  exportsCache.set(file, names);
  return names;
}

function checkSource(src, fromFile, label) {
  const re = /import\s+(?:([\s\S]*?)\s+from\s+)?['"]([^'"]+)['"]/g;
  for (const m of src.matchAll(re)) {
    const [, clause, spec] = m;
    if (!spec.startsWith('.')) continue;
    const target = path.resolve(path.dirname(fromFile), spec);
    if (!fs.existsSync(target)) { problems.push(`${label}: cannot resolve ${spec}`); continue; }
    if (!clause) continue;
    const named = clause.match(/\{([\s\S]*)\}/);
    if (named) {
      const have = exportsOf(target);
      named[1].split(',').map((s) => s.trim()).filter(Boolean).forEach((s) => {
        const n = s.split(/\s+as\s+/)[0].trim();
        if (!have.has(n)) problems.push(`${label}: '${n}' is not exported by ${path.relative(root, target)}`);
      });
    }
  }
}

function syntax(code, label) {
  const tmp = path.join(fs.mkdtempSync('/tmp/chk-'), 'x.mjs');
  fs.writeFileSync(tmp, code);
  try { execFileSync('node', ['--check', tmp], { stdio: 'pipe' }); } catch (e) { problems.push(`${label}: syntax error: ${String(e.stderr).split('\n').slice(0, 4).join(' | ')}`); }
}

const walk = (d) => fs.readdirSync(d, { withFileTypes: true }).flatMap((e) => (e.isDirectory() && !['vendor', 'node_modules', '.git', 'backend', 'database'].includes(e.name) ? walk(path.join(d, e.name)) : [path.join(d, e.name)]));
let nJs = 0; let nHtml = 0;
for (const f of walk(root)) {
  const rel = path.relative(root, f);
  if (f.endsWith('.js') && (rel.startsWith('js/') || rel.startsWith('components/'))) {
    const src = fs.readFileSync(f, 'utf8');
    syntax(src, rel); checkSource(src, f, rel); nJs++;
  }
  if (f.endsWith('.html') && rel.startsWith('pages/')) {
    const html = fs.readFileSync(f, 'utf8');
    nHtml++;
    if (!/<\/html>\s*$/.test(html)) problems.push(`${rel}: file does not end with </html> (truncated?)`);
    const opens = (html.match(/<script\b/g) || []).length; const closes = (html.match(/<\/script>/g) || []).length;
    if (opens !== closes) problems.push(`${rel}: ${opens} <script> vs ${closes} </script>`);
    for (const m of html.matchAll(/<script type="module">([\s\S]*?)<\/script>/g)) { syntax(m[1], rel); checkSource(m[1], f, rel); }
    for (const m of html.matchAll(/(?:href|src)="(\.\.\/[^"#?]+)"/g)) {
      if (!fs.existsSync(path.resolve(path.dirname(f), m[1]))) problems.push(`${rel}: missing asset ${m[1]}`);
    }
    for (const m of html.matchAll(/href="([a-z0-9-]+\.html)(?:[?#][^"]*)?"/g)) {
      if (!fs.existsSync(path.join(root, 'pages', m[1])) && m[1] !== 'index.html') problems.push(`${rel}: link to missing page ${m[1]}`);
    }
  }
}
// sidebar links must exist
const side = fs.readFileSync(path.join(root, 'components/sidebar.js'), 'utf8');
for (const m of side.matchAll(/href: '([a-z0-9-]+\.html)'/g)) if (!fs.existsSync(path.join(root, 'pages', m[1]))) problems.push(`sidebar: link to missing page ${m[1]}`);

console.log(`Checked ${nJs} modules and ${nHtml} pages.`);
if (problems.length) { console.log('\nPROBLEMS:\n - ' + [...new Set(problems)].join('\n - ')); process.exit(1); }
console.log('No problems found.');
