#!/usr/bin/env node
// package.js - the release package: dist/<version>/sslplugin.tar.gz (DirectAdmin's plugin manager takes .tar.gz
// and names the plugin's folder after the file, so the file name carries no version: the folder does)
//
// Runs tools/build.sh and packs dist/build with fixed times, root owner and Unix modes (pages, hooks and
// scripts executable), so the same commit always gives the same file. Refuses to run with uncommitted
// changes: a release is what is in git. Node only, no packages.
'use strict';
const fs = require('fs');
const path = require('path');
const zlib = require('zlib');
const crypto = require('crypto');
const { execFileSync } = require('child_process');

const root = path.dirname(__dirname);
process.chdir(root);
if (execFileSync('git', ['status', '--porcelain'], { encoding: 'utf8' }).trim()) {
  console.error('Uncommitted changes: commit first.');
  process.exit(1);
}
execFileSync('bash', ['tools/build.sh'], { stdio: 'inherit' });
const version = /^version=(.+)$/m.exec(fs.readFileSync('plugin.conf', 'utf8'))[1].trim();
fs.mkdirSync(`dist/${version}`, { recursive: true });
const out = `dist/${version}/sslplugin.tar.gz`;
const EXEC = /^(user|reseller|admin)\/[^/]+\.(html|raw)$|^(hooks|scripts)\/[^/]+\.sh$/;
const MTIME = 1767225600; // 2026-01-01 00:00 UTC

const entries = []; // relative paths with forward slashes, directories end in "/"
(function walk(dir, rel) {
  for (const d of fs.readdirSync(dir, { withFileTypes: true })) {
    const r = rel ? `${rel}/${d.name}` : d.name;
    if (d.isDirectory()) { entries.push(r + '/'); walk(path.join(dir, d.name), r); }
    else entries.push(r);
  }
})('dist/build', '');
entries.sort((a, b) => { const x = a.replace(/\/$/, ''), y = b.replace(/\/$/, ''); return x < y ? -1 : x > y ? 1 : 0; });

// One 512-byte GNU tar header (the layout Python's tarfile writes in GNU format).
function header(name, mode, size, type) {
  if (Buffer.byteLength(name) > 100) throw new Error('path longer than 100 bytes: ' + name);
  const h = Buffer.alloc(512);
  const put = (off, len, s) => h.write(s, off, len, 'utf8');
  const oct = (n, len) => n.toString(8).padStart(len - 1, '0') + '\0';
  put(0, 100, name);
  put(100, 8, oct(mode, 8));
  put(108, 8, oct(0, 8));
  put(116, 8, oct(0, 8));
  put(124, 12, oct(size, 12));
  put(136, 12, oct(MTIME, 12));
  put(148, 8, '        ');
  put(156, 1, type);
  put(257, 8, 'ustar  \0');
  put(265, 32, 'root');
  put(297, 32, 'root');
  put(329, 8, oct(0, 8));
  put(337, 8, oct(0, 8));
  let sum = 0;
  for (const b of h) sum += b;
  put(148, 7, sum.toString(8).padStart(6, '0') + '\0');
  return h;
}

const parts = [];
for (const e of entries) {
  if (e.endsWith('/')) { parts.push(header(e, 0o755, 0, '5')); continue; }
  const data = Buffer.from(fs.readFileSync(path.join('dist/build', e)).toString('latin1').replace(/\r\n/g, '\n'), 'latin1');
  parts.push(header(e, EXEC.test(e) ? 0o755 : 0o644, data.length, '0'), data);
  if (data.length % 512) parts.push(Buffer.alloc(512 - (data.length % 512)));
}
parts.push(Buffer.alloc(1024));
let tar = Buffer.concat(parts);
if (tar.length % 10240) tar = Buffer.concat([tar, Buffer.alloc(10240 - (tar.length % 10240))]);

// gzip with no name, mtime 0, best compression: the same header bytes Python's GzipFile wrote.
const gzHead = Buffer.from([0x1f, 0x8b, 8, 0, 0, 0, 0, 0, 2, 255]);
const gzTail = Buffer.alloc(8);
gzTail.writeUInt32LE(zlib.crc32(tar), 0);
gzTail.writeUInt32LE(tar.length >>> 0, 4);
const gz = Buffer.concat([gzHead, zlib.deflateRawSync(tar, { level: 9 }), gzTail]);
fs.writeFileSync(out, gz);
console.log(`${out}  ${entries.length} entries  md5 ${crypto.createHash('md5').update(gz).digest('hex')}`);
