// Execute the actual browser gate against the current main-shell URL contract.
const assert=require('node:assert/strict');
const fs=require('node:fs'),path=require('node:path'),vm=require('node:vm');
const root=process.argv[2]||path.resolve(__dirname,'..');
const gate=fs.readFileSync(path.join(root,'assets/js/pages/ui-version-gate.js'),'utf8');
const origin='https://www.promotetoking.org';
function run(target){
 let redirect=null; const assets=[];
 const window={location:new URL(origin+target)};
 window.location.replace=url=>{assert.equal(redirect,null);redirect=new URL(url)};
 const document={currentScript:{src:origin+'/assets/js/pages/ui-version-gate.js?v=test'},head:{append:n=>assets.push(n)},createElement:tag=>({tag})};
 vm.runInNewContext(gate,{window,document,URL,URLSearchParams,encodeURIComponent});
 return {redirect,assets};
}
for(const p of ['/','/index.html','/?ui=v1','/?name=sample']){
 let r=run(p);assert.equal(r.redirect,null,p);assert.equal(r.assets.length,0);
}
for(const variant of ['v2','v3','v4']){
 const r=run('/?ui='+variant+'&page=my-space&tab=preferences&memberView=1');
 assert.equal(r.redirect.pathname,'/ui-v2.html');
 assert.deepEqual(Object.fromEntries(r.redirect.searchParams),{ui:variant,page:'my-space',tab:'preferences',memberView:'1'});
 const d=run(r.redirect.pathname+r.redirect.search);
 assert.equal(d.redirect,null);assert.equal(d.assets.length,variant==='v4'?4:2);
 for(const a of d.assets)assert.equal(new URL(a.href||a.src).origin,origin);
}
assert.equal(run('/?ui=v3&adminDetail=widgets-v3').redirect.searchParams.get('ui'),'v4');
assert.equal(run('/ui-v2.html?ui=v3&adminDetail=widgets-v3').redirect.searchParams.get('ui'),'v4');
assert.equal(run('/ui-v2.html?foo=bar').redirect.href,origin+'/index.html?foo=bar');
assert.equal(run('/ui-v2.html?ui=v1&foo=bar').redirect.href,origin+'/index.html?foo=bar');
const html=fs.readFileSync(path.join(root,'index.html'),'utf8');
assert.match(html,/<button[^>]*aria-selected="true"[^>]*data-key="find"[^>]*data-route="FindMatch\.htm"/);
assert.match(html,/Loading Match Assistant/);
assert.match(html,/assets\/js\/pages\/site-tabs\.js/);
console.log('PASS real UI gate: root remains Match Assistant, explicit v2/v3/v4, query preservation, legacy widget bookmark and no-ui fallback');
