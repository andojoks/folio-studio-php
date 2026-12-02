// Generate PNG fixtures (all color types) + synthetic JPEGs using only Node stdlib.
import zlib from 'node:zlib';
import fs from 'node:fs';

function chunk(type, data) {
  const len = Buffer.alloc(4); len.writeUInt32BE(data.length);
  const t = Buffer.from(type, 'ascii');
  const crc = Buffer.alloc(4); crc.writeUInt32BE(zlib.crc32(Buffer.concat([t, data])) >>> 0);
  return Buffer.concat([len, t, data, crc]);
}
function png(w, h, ctype, depth, rows, { plte = null, trns = null } = {}) {
  const ihdr = Buffer.alloc(13);
  ihdr.writeUInt32BE(w, 0); ihdr.writeUInt32BE(h, 4);
  ihdr[8] = depth; ihdr[9] = ctype;
  const raw = Buffer.concat(rows.map(r => Buffer.concat([Buffer.from([0]), Buffer.from(r)])));
  const parts = [Buffer.from([137,80,78,71,13,10,26,10]), chunk('IHDR', ihdr)];
  if (plte) parts.push(chunk('PLTE', Buffer.from(plte)));
  if (trns) parts.push(chunk('tRNS', Buffer.from(trns)));
  parts.push(chunk('IDAT', zlib.deflateSync(raw)), chunk('IEND', Buffer.alloc(0)));
  return Buffer.concat(parts);
}
// 4x3 test pixels
const W = 4, H = 3;
const px = [];
for (let y = 0; y < H; y++) for (let x = 0; x < W; x++)
  px.push([(x*64)%256, (y*80)%256, ((x+y)*48)%256, [255, 128, 64, 0, 200, 32, 255, 90, 10, 250, 77, 33][y*W+x]]);
const gray = px.map(p => Math.round(0.3*p[0]+0.6*p[1]+0.1*p[2]));

function rowsFor(f) {
  const rows = [];
  for (let y = 0; y < H; y++) { const r = []; for (let x = 0; x < W; x++) r.push(...f(y*W+x)); rows.push(r); }
  return rows;
}
const fixtures = {};
fixtures['rgb8'] = png(W, H, 2, 8, rowsFor(i => [px[i][0], px[i][1], px[i][2]]));
fixtures['rgba8'] = png(W, H, 6, 8, rowsFor(i => px[i]));
fixtures['gray8'] = png(W, H, 0, 8, rowsFor(i => [gray[i]]));
fixtures['grayalpha8'] = png(W, H, 4, 8, rowsFor(i => [gray[i], px[i][3]]));
fixtures['rgb16'] = png(W, H, 2, 16, rowsFor(i => [px[i][0], 0, px[i][1], 0, px[i][2], 0])); // hmm 16-bit: hi,lo
fixtures['rgba16'] = png(W, H, 6, 16, rowsFor(i => [px[i][0], 1, px[i][1], 2, px[i][2], 3, px[i][3], 4]));
// palette 8/4/2/1-bit
const pal = [];
for (let i = 0; i < 16; i++) pal.push((i*16)%256, (i*32)%256, (i*48)%256);
fixtures['pal8'] = png(W, H, 3, 8, rowsFor(i => [i]), { plte: pal.slice(0, 12*3) });
fixtures['pal8trns'] = png(W, H, 3, 8, rowsFor(i => [i % 12]), { plte: pal.slice(0, 12*3), trns: [255, 200, 0, 128, 255, 255, 64, 32, 16, 8, 4, 2] });
fixtures['pal4'] = png(W, H, 3, 4, [[0x01, 0x23], [0x45, 0x67], [0x89, 0xAB].map(v => v & 0xff)], { plte: pal });
fixtures['pal1'] = png(W, H, 3, 1, [[0xA0], [0x50], [0xF0]], { plte: [0,0,0, 255,255,255] });
fixtures['gray1'] = png(W, H, 0, 1, [[0xA0], [0x50], [0xF0]]);
fixtures['gray2'] = png(W, H, 0, 2, [[0x1B], [0xE4], [0x39]]); // 00 01 10 11 etc
fixtures['gray4'] = png(W, H, 0, 4, [[0x01, 0x23], [0x45, 0x67], [0x89, 0xAB].map(v => v & 0xff)]);
fixtures['gray8trns'] = png(W, H, 0, 8, rowsFor(i => [gray[i]]), { trns: [0, gray[0]] });
fixtures['rgb8trns'] = png(W, H, 2, 8, rowsFor(i => [px[i][0], px[i][1], px[i][2]]), { trns: [0, px[0][0], 0, px[0][1], 0, px[0][2]] });
for (const [k, v] of Object.entries(fixtures)) fs.writeFileSync(`/tmp/phptest/img/${k}.png`, v);

// Synthetic JPEGs: SOI + APP0 + [Adobe APP14] + SOF0 + SOS + fake scan + EOI
function jpeg(w, h, comps, { adobe = false, prog = false } = {}) {
  const parts = [Buffer.from([0xFF, 0xD8])];
  const app0 = Buffer.from([0x4A,0x46,0x49,0x46,0x00,0x01,0x02,0x00,0x00,0x01,0x00,0x01,0x00,0x00]);
  parts.push(Buffer.from([0xFF, 0xE0, 0x00, 0x10]), app0);
  if (adobe) {
    const a = Buffer.alloc(12); Buffer.from('Adobe').copy(a);
    parts.push(Buffer.from([0xFF, 0xEE, 0x00, 0x0E]), a);
  }
  const sof = Buffer.alloc(8 + comps * 3);
  sof[0] = 0xFF; sof[1] = prog ? 0xC2 : 0xC1;
  sof.writeUInt16BE(8 + comps * 3, 2); sof[4] = 8;
  sof.writeUInt16BE(h, 5); sof.writeUInt16BE(w, 7); sof[9] = comps;
  for (let i = 0; i < comps; i++) { sof[10 + i*3] = i+1; sof[11+i*3] = 0x22; sof[12+i*3] = 0; }
  parts.push(sof);
  parts.push(Buffer.from([0xFF, 0xDA, 0x00, 0x08, 0x01, 0x01, 0x00, 0x00, 0x3F, 0x00]));
  parts.push(Buffer.from([0x11, 0x22, 0x33, 0x44, 0xFF, 0x00, 0x55]));
  parts.push(Buffer.from([0xFF, 0xD9]));
  return Buffer.concat(parts);
}
fs.writeFileSync('/tmp/phptest/img/rgb.jpg', jpeg(320, 200, 3));
fs.writeFileSync('/tmp/phptest/img/gray.jpg', jpeg(64, 48, 1));
fs.writeFileSync('/tmp/phptest/img/cmyk.jpg', jpeg(100, 100, 4, { adobe: true }));
fs.writeFileSync('/tmp/phptest/img/prog.jpg', jpeg(800, 600, 3, { prog: true }));
console.log('fixtures written:', fs.readdirSync('/tmp/phptest/img').length);
