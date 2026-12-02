import { bindTemplate } from '/home/user/folio-studio/folio/src/bind.js';
import fs from 'node:fs';
const cases = [
  ['{{v|number}}', {v:0}], ['{{v|number}}', {v:-0}], ['{{v|number}}', {v:1234567.891}],
  ['{{v|number}}', {v:-9876.54321}], ['{{v|number}}', {v:999.9999}], ['{{v|number}}', {v:-0.0001}],
  ['{{v|number}}', {v:1e21}], ['{{v|number}}', {v:123456789012345680}], ['{{v|number}}', {v:NaN}],
  ['{{v|number}}', {v:Infinity}], ['{{v|number}}', {v:-Infinity}],
  ['{{v|currency}}', {v:1234.5}], ['{{v|currency EUR}}', {v:1234.5}], ['{{v|currency JPY}}', {v:1234.5678}],
  ['{{v|currency}}', {v:-0.001}], ['{{v|currency}}', {v:-0}], ['{{v|currency}}', {v:NaN}], ['{{v|currency}}', {v:Infinity}],
  ['{{v|fixed}}', {v:2.675}], ['{{v|fixed 1}}', {v:2.15}], ['{{v|fixed 0}}', {v:2.5}], ['{{v|fixed 0}}', {v:-2.5}],
  ['{{v|upper}}|{{v|lower}}', {v:'Héllo Wörld'}], ['{{v|title}}', {v:'hello brave world'}],
  ['{{v|date}}', {v:'2026-10-31'}], ['{{v|date}}', {v:1698796800000}], ['{{v|date}}', {v:0}],
  ['{{v|date}}', {v:'2026'}], ['{{v|date}}', {v:'1698796800000'}], ['{{v|date}}', {v:'foo'}],
  ['{{v|date}}', {v:'31/10/2026'}], ['{{v|date}}', {v:'10/31/2026'}],
];
const out = cases.map(([t, d]) => { try { return bindTemplate(t, d); } catch (e) { return 'THROW:' + e.message; } });
fs.writeFileSync('/tmp/phptest/filter_expected.txt', out.join('\n'));
fs.writeFileSync('/tmp/phptest/filter_cases.json', JSON.stringify(cases.map(([t]) => t)));
console.log(out.join('\n'));
