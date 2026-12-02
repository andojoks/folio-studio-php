import { TTFont } from '/home/user/folio-studio/folio/src/font/ttf.js';
import fs from 'node:fs';
const out = {};
for (const name of ['Lora-Regular.ttf','Lora-Bold.ttf','Poppins-Regular.ttf','Poppins-Bold.ttf','PlayfairDisplay-Italic.ttf','Cinzel-Bold.ttf','GreatVibes-Regular.ttf','PinyonScript-Regular.ttf']) {
  const bytes = new Uint8Array(fs.readFileSync('/home/user/folio-studio/folio/fonts/' + name));
  const f = new TTFont(bytes);
  const r = {};
  r.upm = f.unitsPerEm; r.bbox = f.bbox; r.macStyle = f.macStyle; r.locaFormat = f.locaFormat;
  r.family = f.familyName; r.full = f.fullName; r.ps = f.postscriptName;
  r.ascent = f.ascent; r.descent = f.descent; r.gap = f.lineGap; r.cap = f.capHeight; r.xh = f.xHeight;
  r.weight = f.weightClass; r.italicAngle = f.italicAngle; r.uPos = f.underlinePosition; r.uThick = f.underlineThickness;
  r.isItalic = f.isItalic; r.isBold = f.isBold; r.isCFF = f.isCFF; r.numGlyphs = f.numGlyphs; r.numH = f.numHMetrics;
  r.gids = {};
  for (const cp of [32, 65, 97, 48, 233, 8364, 0x4e2d, 0x1F600, 160, 8212]) r.gids[cp] = f.glyphIndex(cp);
  r.adv = {};
  for (const g of [0, 1, 2, 3, 36, 68, 100]) r.adv[g] = [f.advance(g), f.lsb(g)];
  r.kern = [];
  const pairs = [['A','V'],['T','o'],['f','f'],['W','a'],['L','T'],['y','.']];
  for (const [a,b] of pairs) r.kern.push(f.kerning(f.glyphIndex(a.codePointAt(0)), f.glyphIndex(b.codePointAt(0))));
  r.contoursA = f.contours(f.glyphIndex(65));
  r.pathA = f.glyphPath(f.glyphIndex(65), 100, 10, 50);
  r.pathQ = f.glyphPath(f.glyphIndex(81), 24, 0, 0);
  r.subsetLen = f.subset([0, 36, 68]).length;
  // hash of subset bytes (fnv)
  let h = 0x811c9dc5; const sub = f.subset([0, 36, 68, 100, 200]);
  for (let i = 0; i < sub.length; i++) { h ^= sub[i]; h = Math.imul(h, 0x01000193) >>> 0; }
  r.subsetHash = h.toString(16);
  out[name] = r;
}
fs.writeFileSync('/tmp/phptest/font_expected.json', JSON.stringify(out));
console.log('wrote', Object.keys(out).length, 'fonts');
