import { Folio } from '/home/user/folio-studio/folio/src/index.js';
import { serialize } from '/home/user/folio-studio/folio/src/dom.js';
import { resolveTree } from '/home/user/folio-studio/folio/src/layout.js';
import { StyleSheet, rootStyle } from '/home/user/folio-studio/folio/src/style.js';
import fs from 'node:fs';

const pngB64 = fs.readFileSync('/tmp/phptest/img/rgba8.png').toString('base64');
const DATAURI = 'data:image/png;base64,' + pngB64;
const FILEPATH = '/tmp/phptest/sync/imgfile.png';

const doc = new Folio({ defaultFonts: true, margin: 36, title: 'Builder É2É', author: 'Tést' });
const p = doc.addPage();
p.background('#f5f0e6');
const box = p.box;
const probes = { box };
probes.sizesA4 = Folio.sizes.A4;
p.rect(box.x, box.y, 120.5, 60.25, { fill: '#ff0000', stroke: '#000', lineWidth: 2, radius: 8 });
p.circle(100, 700, 33.333, { fill: 'rgba(0,255,0,0.5)' });
p.ellipse(200, 700, 40, 22, { fill: '#00f' });
p.line(10, 10, 200, 50, { stroke: 'navy', dash: [6, 3], lineWidth: 1.5 });
p.polyline([[0, 800], [50, 820], [100, 800]], { stroke: 'teal' });
p.polygon([[300, 800], [350, 820], [300, 840]], { fill: 'pink' });
p.path('M10 10 L20 20', { stroke: 'black' });
const lg = p.linearGradient(['red', 'blue'], { angle: 45 });
p.rect(300, 100, 100, 50, { fill: lg });
p.linearGradient([[0, 'red', 1], [1, 'blue', 0.3]], { x1: 0, y1: 0, x2: 100, y2: 0, id: 'mygrad' });
const rg = p.radialGradient([{ offset: 0, color: '#fff' }, { offset: 1, color: '#000' }], { cx: '30%', r: 60, fx: 5 });
p.rect(300, 160, 100, 50, { fill: rg });
const pat = p.pattern(20, 20, (c) => { c.rect(0, 0, 20, 20, { fill: '#eee' }); c.circle(10, 10, 5, { fill: 'red' }); });
p.rect(300, 220, 100, 50, { fill: pat });
const cp = p.clipPath((c) => { c.circle(350, 400, 40, {}); });
p.rect(300, 350, 100, 100, { fill: 'orange', clipPath: cp });
const g = p.group({ fill: '#123456', opacity: 0.9, transform: 'translate(5,5)' });
g.rect(10, 400, 50, 50, {});
p.link('https://example.com', 10, 500, 100, 20);
p.svg('<svg viewBox="0 0 10 10"><circle cx="5" cy="5" r="4" fill="gold"/></svg>', { x: 10, y: 520, width: 60, height: 40 });
p.text('Hello World', 100, 100, { size: 24, bold: true, color: '#112233', align: 'center' });
p.text('base', 100, 130, { baseline: 'middle', italic: true, underline: true });
p.text('strike', 100, 150, { strike: true, font: 'Lora' });
p.text(2026, 100, 170, { size: 10 });
probes.measure = p.measureText('Measure this string', { width: 200, size: 12 });
probes.tb = (({ el, ...rest }) => rest)(p.textBlock('First line\nSecond line with wrapping words here', { x: 50, y: 600, width: 150, size: 11, align: 'justify' }));
probes.tb2 = (({ el, ...rest }) => rest)(p.textBlock(['plain ', { text: 'bold', bold: true }, ' tail'], { x: 250, y: 600, width: 150, height: 80, valign: 'middle', size: 12 }));
p.image(DATAURI, 400, 600, 80, 60, { fit: 'cover' });
p.image(FILEPATH, 400, 680, 80, undefined, { fit: 'contain' });
p.image(DATAURI, 400, 760, undefined, undefined, { clip: 'circle' });
p.image(DATAURI, 500, 760, 60, 60, { clip: 8, fit: 'fill' });
const L = p.layer('overlay', { order: 5, opacity: 0.5 });
L.rect(0, 0, 50, 50, { fill: 'purple' });
probes.table = p.table({
  x: box.x, y: 850, width: box.width,
  columns: [
    { title: 'Item', key: 'name', width: '2', align: 'left' },
    { title: 'Qty', key: 'qty', width: 60, align: 'right', format: (v) => v + ' pcs' },
    { title: 'Price', key: 'price', width: '1.5', align: 'right', format: (v) => '$' + v.toFixed(2) },
  ],
  rows: [
    { name: 'Apples', qty: 3, price: 1.5 },
    { name: 'Bananas with a very long description that wraps onto multiple lines', qty: 12, price: 0.75, _fill: '#fffbe6' },
    { _span: 'Tropical section', _style: { color: 'red' } },
    { name: { text: 'Kiwi', fill: '#e6ffe6', bold: true }, qty: 5, price: 2.25 },
    ...Array.from({ length: 12 }, (_, i) => ({ name: 'Fruit number ' + (i + 1) + ' with extra words to force wrapping', qty: i, price: 0.5 + i * 0.1 })),
  ],
  zebra: '#f2f2f2', bottom: 1050,
  onOverflow: (t) => { const np = doc.addPage(); return { page: np, y: np.box.y }; },
});
probes.table = { ...probes.table, page: undefined };
doc.addSVGPage('<svg width="200" height="100" viewBox="0 0 200 100"><text x="10" y="50" font-size="20">{{title}} ({{count}})</text></svg>', { title: 'Bound!', count: 42 });

const trees = doc.pages.map(pg => { const t = pg.tree(); return serialize(resolveTree(t, rootStyle(), new StyleSheet(t), doc.layout)); });
fs.writeFileSync('/tmp/phptest/builder_trees.json', JSON.stringify(trees));
fs.writeFileSync('/tmp/phptest/builder_probes.json', JSON.stringify(probes, (k, v) => v === undefined ? null : v));
const pdf = doc.toPDF({ date: new Date('2026-03-04T05:06:07Z'), id: 'x' });
fs.writeFileSync('/tmp/phptest/pdf_builder_ref.pdf', pdf);
console.log('pages:', doc.pages.length, 'pdf:', pdf.length);
