import { Folio } from '/home/user/folio-studio/folio/src/index.js';
import fs from 'node:fs';
const cases = [
  ['certificate', {}, {}],
  ['certificate', {}, { theme: 'emerald' }],
  ['certificate', { recipient: 'Jean-Baptiste L.', signatories: [{ name: 'Solo', role: 'Director' }] }, { theme: { accent: '#123456' } }],
  ['letter', {}, {}],
  ['letter', {}, { theme: 'plum' }],
  ['letter', { paragraphs: ['Short.'], enclosures: '' }, {}],
  ['report-card', {}, {}],
  ['report-card', {}, { theme: 'forest' }],
  ['transcript', {}, {}],
  ['transcript', {}, { theme: 'green' }],
  ['invoice', {}, {}],
  ['invoice', {}, { theme: 'slate' }],
  ['invoice', { status: 'PAID', taxRate: 0.1925, discount: 0 }, {}],
  ['id-card', {}, {}],
  ['id-card', {}, { theme: 'amber' }],
];
const info = { date: new Date('2026-05-06T07:08:09Z') };
for (const [name, data, options] of cases) {
  const doc = Folio.fromTemplate(name, data, options);
  const pdf = doc.toPDF(info);
  const tag = `${name}_${JSON.stringify(data).length}_${JSON.stringify(options).length}`;
  fs.writeFileSync(`/tmp/phptest/tpl_ref_${tag}.pdf`, pdf);
  console.log(tag, 'pages:', doc.pages.length, 'bytes:', pdf.length);
}
