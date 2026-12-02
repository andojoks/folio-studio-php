// Build the e2e fixture SVG: data-URI images + template placeholder for file image.
import fs from 'node:fs';
const pngB64 = fs.readFileSync('/tmp/phptest/img/rgba8.png').toString('base64');
const jpgB64 = fs.readFileSync('/tmp/phptest/img/rgb.jpg').toString('base64');
fs.copyFileSync('/tmp/phptest/img/pal8trns.png', '/tmp/phptest/sync/imgfile.png');
const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="400" height="300" viewBox="0 0 400 300">
<style>
.title { font-family: Poppins, sans-serif; font-size: 22px; font-weight: 700; fill: #1a2b3c; }
.note { font-family: Lora, serif; font-size: 12px; fill: #333; }
#special { stroke: green; }
</style>
<defs>
<linearGradient id="lg1" x1="0%" y1="0%" x2="100%" y2="100%">
<stop offset="0%" stop-color="#ff0000"/><stop offset="50%" stop-color="#00ff00" stop-opacity="0.5"/><stop offset="100%" stop-color="#0000ff"/>
</linearGradient>
<linearGradient id="lg2" href="#lg1" x1="0" y1="0" x2="60" y2="0" gradientUnits="userSpaceOnUse" gradientTransform="translate(10,10) rotate(15)"/>
<radialGradient id="rg1" cx="50%" cy="50%" r="50%" fx="30%" fy="30%" fr="5%">
<stop offset="0" stop-color="white"/><stop offset="1" stop-color="currentColor"/>
</radialGradient>
<pattern id="pat1" x="2" y="3" width="20" height="14" patternUnits="userSpaceOnUse" patternTransform="rotate(10)">
<rect width="20" height="14" fill="#eee"/><circle cx="5" cy="5" r="3" fill="red"/>
</pattern>
<pattern id="pat2" width="25%" height="25%"><rect width="8" height="8" fill="blue"/></pattern>
<clipPath id="clip1"><rect x="150" y="10" width="120" height="80" rx="8"/></clipPath>
<clipPath id="clip2" clipPathUnits="objectBoundingBox"><rect x="0.1" y="0.1" width="0.8" height="0.8"/></clipPath>
<symbol id="sym1" viewBox="0 0 10 10"><rect width="10" height="10" fill="teal"/><circle cx="5" cy="5" r="4" fill="yellow"/></symbol>
<g id="reused"><rect width="30" height="12" fill="#888"/><circle cx="30" cy="6" r="6" fill="#444"/></g>
</defs>
<rect x="0" y="0" width="400" height="300" fill="#fafafa"/>
<rect x="10" y="10" width="100" height="60" rx="10" ry="5" fill="url(#lg1)" stroke="#111" stroke-width="2"/>
<rect x="120" y="10" width="100" height="60" fill="url(#lg2)"/>
<rect x="10" y="80" width="100" height="60" fill="url(#rg1)" style="color: purple" stroke="black" stroke-width="1" fill-rule="evenodd"/>
<rect x="120" y="80" width="100" height="60" fill="url(#pat1)" stroke="url(#pat2)" stroke-width="6"/>
<rect x="230" y="10" width="100" height="60" fill="#ff8800" fill-opacity="0.6" stroke="#004488" stroke-opacity="0.4" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" stroke-miterlimit="2"/>
<rect x="230" y="80" width="100" height="60" fill="none" stroke="black" stroke-width="2" stroke-dasharray="6 3 2" stroke-dashoffset="2.5"/>
<circle cx="50" cy="180" r="30" fill="crimson" id="special" stroke-width="4"/>
<ellipse cx="140" cy="180" rx="40" ry="22" fill="olive" opacity="0.7"/>
<line x1="200" y1="160" x2="280" y2="200" stroke="navy" stroke-width="5" stroke-linecap="square"/>
<polyline points="200,220 230,200 260,215 290,195" fill="none" stroke="teal" stroke-width="2"/>
<polygon points="320,160 360,160 360,200 320,200" fill="pink" stroke="maroon" stroke-width="2" stroke-linejoin="bevel"/>
<path d="M 10 240 C 40 220, 60 260, 90 240 S 140 220, 170 240 Q 200 260, 230 240 T 290 240 A 15 15 0 0 1 320 240 L 320 260 L 10 260 Z" fill="url(#lg1)" stroke="#222" stroke-width="1.5"/>
<path d="m 330 230 a 8 12 30 1 0 20 0 a 8 12 30 1 0 -20 0" fill="#0af"/>
<g clip-path="url(#clip1)" opacity="0.85">
<rect x="140" y="0" width="140" height="100" fill="#88ff88"/>
<circle cx="210" cy="50" r="40" fill="#ff8888"/>
</g>
<g clip-path="url(#clip2)" clip-rule="evenodd">
<rect x="230" y="150" width="100" height="60" fill="url(#rg1)" style="color: orange"/>
</g>
<text x="10" y="290" class="title">Hello <tspan fill="crimson">AVeryLongWordThatMustWrapOrOverflowTheLineBox</tspan> world</text>
<text x="10" y="130" class="note" text-anchor="middle" letter-spacing="1" word-spacing="3">Center <tspan font-weight="bold" font-style="italic">mixed</tspan> text</text>
<text x="390" y="130" text-anchor="end" font-family="Playfair Display" font-size="16" fill="url(#lg1)" transform="rotate(-8 390 130)">Gradient</text>
<text x="200" y="290" font-size="11" text-decoration="underline" font-family="Lora">Under <tspan text-decoration="line-through">struck</tspan></text>
<text x="300" y="290" font-size="11" fill="none" stroke="#333" stroke-width="0.6">Outlined</text>
<image href="data:image/png;base64,${pngB64}" x="340" y="150" width="50" height="40"/>
<image href="data:image/jpeg;base64,${jpgB64}" x="340" y="200" width="50" height="40" preserveAspectRatio="xMidYMid slice" opacity="0.9"/>
<image href="__IMGFILE__" x="300" y="150" width="30" height="30"/>
<g>
<use href="#sym1" x="10" y="150" width="40" height="40"/>
<use href="#reused" x="60" y="160"/>
</g>
<svg x="230" y="230" width="60" height="40" viewBox="0 0 30 20"><rect width="30" height="20" fill="gold"/><circle cx="15" cy="10" r="8" fill="red"/></svg>
<a href="https://example.com/?a=1&amp;b=(x)"><rect x="300" y="230" width="90" height="30" fill="#dde"/><text x="310" y="250" font-size="12">Link &amp; more</text></a>
<text x="10" y="200" font-size="10" visibility="hidden">hidden text</text>
<rect x="10" y="205" width="20" height="10" display="none"/>
</svg>`;
fs.writeFileSync('/tmp/phptest/pdf_fixture.svg', svg);
console.log('fixture bytes:', svg.length);
