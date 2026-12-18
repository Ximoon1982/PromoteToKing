const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
function slider(value, unit) {
  const output = {}, events = {}, attributes = {};
  return {value, dataset:{praUnit:unit},output,events,attributes,
    setAttribute(k,v){attributes[k]=v},closest(){return {querySelector(){return output}}},
    addEventListener(k,v){events[k]=v}};
}
const m=slider('10','matches'),d=slider('7','days'),summary={};
const section={querySelectorAll(){return [m,d]},querySelector(){return summary}};
vm.runInNewContext(fs.readFileSync('assets/js/pages/emailalerts-delivery-options.js','utf8'),{document:{querySelectorAll(){return [section]}}});
assert.equal(summary.textContent,'Up to 10 matches · 7 days');
m.value='5';m.events.input();d.value='10';d.events.input();
assert.equal(summary.textContent,'Up to 5 matches · 10 days');assert.equal(m.output.textContent,'5 matches');assert.equal(d.attributes['aria-valuetext'],'10 days');
const html=fs.readFileSync('api/emailalerts/index.php','utf8');assert.match(html,/<details class="pra-delivery-options" data-pra-delivery-options>/);assert.match(html,/type="range"[^\n]+min="5" max="10" step="1"/);
console.log('PASS PRA-DO gauge initial values, live feedback, accessible unit labels and closed-by-default native controls');
