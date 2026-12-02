import { sniff, parseJPEG, parsePNG, pngToPDF } from '/home/user/folio-studio/folio/src/render/images.js';
import { inflate } from '/home/user/folio-studio/folio/src/util/zlib.js';
import fs from 'node:fs';
const out = {};
const hex = (u8) => Buffer.from(u8).toString('hex');
for (const f of fs.readdirSync('/tmp/phptest/img').filter(f => /\.(png|jpg)$/.test(f))) {
  const b = new Uint8Array(fs.readFileSync('/tmp/phptest/img/' + f));
  const kind = sniff(b);
  const r = { kind };
  if (kind === 'jpeg') {
    const j = parseJPEG(b);
    r.jpeg = { w: j.width, h: j.height, comps: j.comps, adobe: j.adobe };
  } else {
    const p = parsePNG(b);
    r.png = { w: p.width, h: p.height, depth: p.depth, ctype: p.ctype, plte: p.plte ? hex(p.plte) : null, trns: p.trns ? hex(p.trns) : null, idatLen: p.idat.length };
    const c = pngToPDF(p);
    r.dict = JSON.parse(JSON.stringify(c.dict, (k, v) => v instanceof Uint8Array ? {u8: hex(v)} : v));
    r.dataInflated = hex(inflate(c.data));
    r.dataLen = c.data.length;
    if (c.smask) {
      r.smaskDict = c.smask.dict;
      r.smaskInflated = hex(inflate(c.smask.data));
    }
  }
  out[f] = r;
}
fs.writeFileSync('/tmp/phptest/img_expected.json', JSON.stringify(out));
console.log('wrote', Object.keys(out).length);
