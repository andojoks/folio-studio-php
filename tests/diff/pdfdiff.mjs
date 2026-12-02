// Structural PDF comparator: parse xref, compare objects (inflate Flate streams).
import zlib from 'node:zlib';
import fs from 'node:fs';

export function parsePdf(buf) {
  const b = Buffer.from(buf);
  const sx = b.lastIndexOf('startxref');
  const xoff = parseInt(b.slice(sx + 9).toString('latin1'), 10);
  const xr = b.slice(xoff).toString('latin1');
  const lines = xr.split('\n');
  const [_, count] = lines[1].trim().split(/\s+/).map(Number);
  const offs = [];
  for (let i = 0; i < count; i++) offs.push(parseInt(lines[2 + i].slice(0, 10), 10));
  const objs = [];
  for (let i = 1; i < offs.length; i++) {
    let p = offs[i];
    const headEnd = b.indexOf('\n', p);
    p = headEnd + 1;
    const dictEnd = b.indexOf('endobj', p);
    let chunk = b.slice(p, dictEnd).toString('latin1');
    let stream = null, dict = chunk.trim();
    const si = chunk.indexOf('stream\n');
    if (si >= 0) {
      dict = chunk.slice(0, si).trim();
      const m = /\/Length\s+(\d+)/.exec(dict);
      const len = parseInt(m[1], 10);
      stream = b.slice(p + si + 7, p + si + 7 + len);
      dict = dict.replace(/\/Length\s+\d+/, '/Length N');
    }
    if (/\/FlateDecode/.test(dict) && stream) {
      dict = dict.replace('/FlateDecode', '/FlateDecode*');
      stream = zlib.inflateSync(stream);
    }
    objs.push({ dict, stream: stream ? stream.toString('latin1') : null });
  }
  return { objs, trailer: b.slice(b.lastIndexOf('trailer')).toString('latin1').replace(/\s+/g, ' ') };
}

const norm = (s) => s.replace(/\/Filter \/FlateDecode\*/g, '').replace(/\s+/g, ' ').trim();
const normTrailer = (s) => norm(s).replace(/<[0-9a-f]+> <[0-9a-f]+>/, '<ID> <ID>').replace(/startxref \d+/, 'startxref N');
const [a, b] = process.argv.slice(2);
const A = parsePdf(fs.readFileSync(a)), B = parsePdf(fs.readFileSync(b));
let bad = 0;
if (A.objs.length !== B.objs.length) { console.log(`OBJCOUNT ${A.objs.length} vs ${B.objs.length}`); bad++; }
const n = Math.min(A.objs.length, B.objs.length);
for (let i = 0; i < n; i++) {
  const d1 = norm(A.objs[i].dict), d2 = norm(B.objs[i].dict);
  if (d1 !== d2) { console.log(`--- obj ${i + 1} DICT`); console.log('  A:', d1.slice(0, 400)); console.log('  B:', d2.slice(0, 400)); bad++; }
  const s1 = A.objs[i].stream, s2 = B.objs[i].stream;
  if ((s1 === null) !== (s2 === null)) { console.log(`--- obj ${i + 1} stream presence differs`); bad++; continue; }
  if (s1 !== null && s1 !== s2) {
    // find first differing offset
    let k = 0;
    while (k < Math.min(s1.length, s2.length) && s1[k] === s2[k]) k++;
    console.log(`--- obj ${i + 1} STREAM differs at byte ${k} (len ${s1.length} vs ${s2.length})`);
    console.log('  A:', JSON.stringify(s1.slice(Math.max(0, k - 60), k + 120)));
    console.log('  B:', JSON.stringify(s2.slice(Math.max(0, k - 60), k + 120)));
    bad++;
  }
}
if (normTrailer(A.trailer) !== normTrailer(B.trailer)) { console.log('TRAILER differs'); console.log('  A:', normTrailer(A.trailer).slice(0, 300)); console.log('  B:', normTrailer(B.trailer).slice(0, 300)); bad++; }
console.log(bad ? `DIFFS: ${bad}` : `IDENTICAL (${n} objects)`);
