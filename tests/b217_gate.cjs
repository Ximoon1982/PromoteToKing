const assert=require('node:assert/strict');
const fs=require('node:fs'),path=require('node:path'),vm=require('node:vm');
const root=process.argv[2]||path.resolve(__dirname,'..');
const gate=fs.readFileSync(path.join(root,'assets/js/pages/ui-version-gate.js'),'utf8');
const origin='https://www.promotetoking.org';
function run(target,official){
 let redirect=null,history=null;const assets=[];
 const window={location:new URL(origin+target),history:{state:null,replaceState:(s,t,url)=>{history=new URL(url)}}};
 window.location.replace=url=>{assert.equal(redirect,null);redirect=new URL(url)};
 const document={documentElement:{dataset:official?{p2kAppEntry:'official'}:{}},currentScript:{src:origin+'/assets/js/pages/ui-version-gate.js?v=test'},head:{append:n=>assets.push(n)},createElement:tag=>({tag})};
 vm.runInNewContext(gate,{window,document,URL,URLSearchParams,encodeURIComponent});
 return {redirect,history,assets,entry:window.P2K_APP_ENTRY};
}
for(const p of ['/app/','/app/?page=my-space&tab=preferences','/app/?assistant=1&memberView=1']){
 const r=run(p,true);assert.equal(r.redirect,null);assert.equal(r.history,null);assert.equal(r.entry.ui,'v3');assert.equal(r.entry.path,'/app/');assert.equal(r.entry.siteBase,origin+'/');
 assert.equal(r.assets.length,2);assert.ok(r.assets.some(a=>a.src?.includes('/assets/js/pages/dashboard-pdr.js')));
 assert.ok(!r.assets.some(a=>a.src?.includes('dashboard-v3.js')));
}
for(const p of ['/app','/app/index.html','/app/?ui=v3']){
 const r=run(p,true);assert.equal(r.history.href,origin+'/app/');assert.equal(r.redirect,null);
}
for(const ui of ['v1','v2','v4']){
 const r=run('/app/?ui='+ui+'&page=hall',true);assert.equal(r.redirect.pathname,ui==='v1'?'/index.html':'/ui-v2.html');assert.equal(r.redirect.searchParams.get('page'),'hall');assert.equal(r.redirect.searchParams.get('ui'),ui);
}
assert.equal(run('/app/?adminDetail=widgets-v3',true).redirect.searchParams.get('ui'),'v4');
assert.equal(run('/',false).redirect,null);
assert.equal(run('/?ui=v3',false).redirect.pathname,'/ui-v2.html');
// F will serve this same document, not add another runtime redirect.
assert.equal(run('/',true).entry.path,'/');
console.log('PASS B official entry selection without ui query, root asset base, canonical aliases, explicit old interfaces and F-ready root context');
