// Minimal PHP-CLI runner over php-wasm.
// Usage: node prun.mjs <hostProjectDir> <entryRelativePath> [args...] [--out wasmDir:hostDir]
// Syncs hostProjectDir -> /app in wasm FS, runs entry with argv, prints stdout/stderr.
import { PHP } from '@php-wasm/universal';
import { loadNodeRuntime } from '@php-wasm/node';
import fs from 'node:fs';
import path from 'node:path';

const rawArgs = process.argv.slice(2);
const outIdx = rawArgs.indexOf('--out');
let outMap = null;
let args = rawArgs;
if (outIdx >= 0) { outMap = rawArgs[outIdx+1]; args = rawArgs.slice(0, outIdx); }
const [hostDir, entry, ...scriptArgs] = args;
if (!hostDir || !entry) { console.error('usage: node prun.mjs <hostDir> <entry.php> [args] [--out /wasmDir:hostDir]'); process.exit(2); }

const php = new PHP(await loadNodeRuntime('8.3', { emscriptenOptions: { processId: 1 } }));

function syncDir(host, wasm) {
  php.mkdirTree(wasm);
  for (const name of fs.readdirSync(host)) {
    const hp = path.join(host, name);
    const wp = wasm + '/' + name;
    const st = fs.statSync(hp);
    if (st.isDirectory()) syncDir(hp, wp);
    else if (st.isFile()) php.writeFile(wp, fs.readFileSync(hp));
  }
}
syncDir(hostDir, '/app');

const entryWasm = '/app/' + entry;
const runnerCode = `<?php
$__argv = json_decode(getenv('PRUN_ARGV') ?: '[]', true);
if (!is_array($__argv)) $__argv = [];
$_SERVER['argv'] = $GLOBALS['argv'] = $__argv;
$_SERVER['argc'] = $GLOBALS['argc'] = count($__argv);
chdir('/app');
require ${JSON.stringify(entryWasm)};
`;
php.writeFile('/app/__prun_boot.php', runnerCode);
const res = await php.run({ scriptPath: '/app/__prun_boot.php', env: { PRUN_ARGV: JSON.stringify([entryWasm, ...scriptArgs]) } });
process.stdout.write(res.text || '');
if (res.errors) process.stderr.write(String(res.errors));
if (outMap) {
  const [wasmDir, hostOut] = outMap.split(':');
  fs.mkdirSync(hostOut, { recursive: true });
  const walk = (wd, hd) => {
    fs.mkdirSync(hd, { recursive: true });
    for (const n of php.listFiles(wd)) {
      if (n === '.' || n === '..') continue;
      const wp = wd + '/' + n;
      try {
        const buf = php.readFileAsBuffer(wp);
        fs.writeFileSync(path.join(hd, n), Buffer.from(buf));
      } catch { walk(wp, path.join(hd, n)); }
    }
  };
  try { walk(wasmDir, hostOut); } catch (e) { console.error('out copy failed:', e.message); }
}
process.exit(res.exitCode ?? 0);
