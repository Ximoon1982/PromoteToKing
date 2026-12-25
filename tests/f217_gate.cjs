const assert=require("node:assert/strict"),fs=require("node:fs"),vm=require("node:vm"),path=require("node:path");
const root=process.argv[2]||path.resolve(__dirname,".."),origin="https://www.promotetoking.org";
const script=fs.readFileSync(path.join(root,"assets/js/pages/ui-version-gate.js"),"utf8");
function run(target,official=true){
 let redirect=null,history=null;const assets=[];
 const window={location:new URL(origin+target),history:{state:null,replaceState:(s,t,url)=>history=new URL(url)}};
 window.location.replace=url=>{assert.equal(redirect,null);redirect=new URL(url)};
 const document={documentElement:{dataset:official?{p2kAppEntry:"official"}:{}},currentScript:{src:origin+"/assets/js/pages/ui-version-gate.js?v=test"},head:{append:n=>assets.push(n)},createElement:tag=>({tag})};
 vm.runInNewContext(script,{window,document,URL,URLSearchParams,encodeURIComponent});
 return {redirect,history,assets,entry:window.P2K_APP_ENTRY};
}
for(const target of ["/","/?page=hall&hall=live","/?page=my-space&tab=guides&guide=dashboard","/?view=admin","/?assistant=1&memberView=1","/?page=hall#find"]){
 const r=run(target);assert.equal(r.redirect,null);assert.equal(r.entry.path,"/");assert.equal(r.entry.ui,"v3");assert.equal(r.entry.siteBase,origin+"/");assert.equal(r.assets.length,2);
}
for (const tab of ["find","upcoming","creation","open","recruit","challenges","teamPoints"]){
 const r=run("/?name=example#"+tab);assert.equal(r.redirect.href,origin+"/index.html?name=example#"+tab);assert.equal(r.assets.length,0);
}
assert.equal(run("/?adminTab=logs#find").redirect.href,origin+"/index.html?adminTab=logs#find");
for(const ui of ["v1","v2","v4"]){
 const r=run("/?ui="+ui+"&page=hall#anchor");assert.equal(r.redirect.pathname,ui==="v1"?"/index.html":"/ui-v2.html");assert.equal(r.redirect.searchParams.get("ui"),ui);assert.equal(r.redirect.searchParams.get("page"),"hall");assert.equal(r.redirect.hash,"#anchor");
}
let r=run("/?ui=v3&page=hall");assert.equal(r.redirect,null);assert.equal(r.history.href,origin+"/?page=hall");assert.equal(r.entry.path,"/");
r=run("/?ui=v3&adminDetail=widgets-v3");assert.equal(r.redirect.pathname,"/ui-v2.html");assert.equal(r.redirect.searchParams.get("ui"),"v4");
assert.equal(run("/app/#find").entry.path,"/app/");
assert.equal(run("/app?ui=v3").history.href,origin+"/app/");
assert.equal(run("/index.html#find",false).redirect,null);
assert.equal(run("/?ui=v3",false).redirect.pathname,"/ui-v2.html");
console.log("PASS F root entry, exact navigation context, explicit UI and classic fragment/query compatibility");
