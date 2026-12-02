import { parseXML } from '/home/user/folio-studio/folio/src/dom.js';
import { FontRegistry } from '/home/user/folio-studio/folio/src/font/registry.js';
import { TextLayout, resolveTree } from '/home/user/folio-studio/folio/src/layout.js';
import { StyleSheet, rootStyle } from '/home/user/folio-studio/folio/src/style.js';
import { exportSVG } from '/home/user/folio-studio/folio/src/render/svg.js';
import fs from 'node:fs';
const fonts = new FontRegistry();
const D = '/home/user/folio-studio/folio/fonts/';
fonts.add('Poppins', D + 'Poppins-Regular.ttf', { weight: 400 });
fonts.add('Poppins', D + 'Poppins-Bold.ttf', { weight: 700 });
fonts.add('Poppins', D + 'Poppins-Italic.ttf', { weight: 400, style: 'italic' });
fonts.add('Lora', D + 'Lora-Regular.ttf', { weight: 400 });
fonts.add('Playfair Display', D + 'PlayfairDisplay-Italic.ttf', { weight: 400, style: 'italic' });
fonts.alias('sans-serif', 'Poppins');
fonts.alias('serif', 'Lora');
const layout = new TextLayout(fonts, { kerning: true });
const src = fs.readFileSync('/tmp/phptest/pdf_fixture.svg', 'utf8').replace('__IMGFILE__', '/tmp/phptest/sync/imgfile.png');
const resolved = resolveTree(parseXML(src), rootStyle(), new StyleSheet(parseXML(src)), layout);
for (const [name, o] of [['path', {}], ['text', { textMode: 'text' }], ['text-noembed', { textMode: 'text', embedFonts: false }], ['pretty', { pretty: true }]]) {
  const s = exportSVG(resolved, { fonts, layout, ...o });
  fs.writeFileSync(`/tmp/phptest/svg_ref_${name}.svg`, s);
  console.log(name, s.length);
}
