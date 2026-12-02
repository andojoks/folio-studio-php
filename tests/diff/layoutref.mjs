import { TextLayout } from '/home/user/folio-studio/folio/src/layout.js';
import { FontRegistry } from '/home/user/folio-studio/folio/src/font/registry.js';
import { El, parseXML } from '/home/user/folio-studio/folio/src/dom.js';
import { computeStyle, rootStyle } from '/home/user/folio-studio/folio/src/style.js';
import fs from 'node:fs';

const reg = new FontRegistry();
reg.add('Lora', '/home/user/folio-studio/folio/fonts/Lora-Regular.ttf');
reg.add('Lora', '/home/user/folio-studio/folio/fonts/Lora-Bold.ttf', { weight: 700 });
reg.add('Lora', '/home/user/folio-studio/folio/fonts/Lora-Italic.ttf', { style: 'italic' });
reg.add('Poppins', '/home/user/folio-studio/folio/fonts/Poppins-Regular.ttf');
reg.add('Poppins', '/home/user/folio-studio/folio/fonts/Poppins-Bold.ttf', { weight: 700 });
reg.alias('sans-serif', 'Poppins');
reg.alias('serif', 'Lora');
const layout = new TextLayout(reg, { kerning: true });

const cases = [
  '<text x="10" y="20" font-family="Lora" font-size="16">Hello world</text>',
  '<text x="10" y="20" font-family="Lora" font-size="16" text-anchor="middle">Centered AV fi</text>',
  '<text x="10" y="20" font-family="Poppins" font-size="12" letter-spacing="2" word-spacing="3">Spaced out text here</text>',
  '<text x="0" y="0" font-family="Lora" font-size="14" inline-size="150">This is a longer paragraph that should wrap across several lines with justification possibilities.</text>',
  '<text x="0" y="0" font-family="Lora" font-size="14" inline-size="150" text-align="justify">This is a longer paragraph that should wrap across several lines with justification possibilities.</text>',
  '<text x="0" y="0" font-family="Lora" font-size="14" inline-size="150" text-align="center">Centered wrapped text over multiple lines here.</text>',
  '<text x="0" y="0" font-family="Lora" font-size="14" inline-size="150" text-align="right">Right aligned wrapped text over multiple lines here.</text>',
  '<text x="5" y="5" font-family="Lora" font-size="13" inline-size="200">Mixed <tspan font-weight="700">bold words</tspan> and <tspan font-style="italic">italic words</tspan> in one block with <tspan font-size="18">big</tspan> text.</text>',
  '<text x="0" y="0" font-family="Lora" font-size="12" inline-size="100">Supercalifragilisticexpialidocious antidisestablishmentarianism</text>',
  '<text x="0" y="0" font-family="Poppins" font-size="11" inline-size="120" line-height="2">Double spaced lines\nwith explicit break.</text>',
  '<text x="10" y="30" font-family="Lora" font-size="20" dominant-baseline="middle">Middle baseline</text>',
  '<text x="10" y="30" font-family="Lora" font-size="20" dominant-baseline="text-before-edge">Top baseline</text>',
  '<text font-family="Lora" font-size="14"><tspan x="10" y="20">chunk one</tspan><tspan x="10" y="40">chunk two AV</tspan></text>',
  '<text x="0" y="0" font-family="Lora" font-size="12" inline-size="80">CJK test: \u4e2d\u6587\u6d4b\u8bd5\u6587\u5b57\u6362\u884c.</text>',
  '<text x="0" y="0" font-family="Lora" font-size="12" inline-size="90">Hyphen-ation of long-ish words across lines works well.</text>',
  '<text x="0" y="0" font-family="Lora" font-size="12" inline-size="100" white-space="pre">Keep  spaces\n  and newlines.</text>',
  '<text x="0" y="0" font-family="Lora" font-size="12" inline-size="100" white-space="nowrap">No wrapping here even though the line is quite long indeed.</text>',
  '<text x="0" y="0" font-family="Lora" font-size="12" inline-size="100" text-transform="uppercase">upper and <tspan text-transform="none">MiXeD</tspan> case</text>',
  '<text x="10" y="20" font-family="Missing, Lora" font-size="16">fallback family AV</text>',
  '<text x="10" y="20" font-family="Lora" font-size="16">fi AV <tspan dx="5" dy="2">shifted</tspan> end</text>',
];
const out = cases.map(svg => {
  const el = parseXML(svg);
  const st = computeStyle(el, rootStyle(), null);
  const r = layout.layoutText(el, st, null);
  return {
    runs: r.runs.map(x => ({ t: x.text, x: x.x, y: x.y, w: x.width, ws: x.ws || 0 })),
    bbox: r.bbox, lines: r.lines, height: r.height, width: r.width, top: r.top ?? null,
  };
});
fs.writeFileSync('/tmp/phptest/layout_expected.json', JSON.stringify(out));
console.log('wrote', out.length);
