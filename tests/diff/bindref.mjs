import { bindTemplate } from '/home/user/folio-studio/folio/src/bind.js';
console.log(bindTemplate("{{#if ok}}YES{{else}}NO{{/if}}|{{#if missing}}Y{{else}}N{{/if}}", {ok:'0'}));
console.log(bindTemplate("{{#if a}}A{{#if b}}B{{else}}b{{/if}}C{{else}}a{{/if}}", {a:1,b:0}));
console.log(bindTemplate("{{#each rows}}{{#if show}}{{name}};{{/if}}{{/each}}", {rows:[{name:'x',show:1},{name:'y',show:0}]}));
console.log(bindTemplate("{{v}}", {v:'<a href="x">&amp;</a>'}));
console.log(bindTemplate("{{#each m}}{{@index}}={{this}}|{{/each}}", {m:{a:1,b:2}}));
console.log(bindTemplate('{{n | number}}|{{v | currency EUR}}|{{d | date}}', {n:1234567.891, v:1234.5, d:'2026-10-31'}));
console.log(bindTemplate('{{x|fixed 1}}|{{s|title}}', {x:2.15, s:'hello brave world'}));
