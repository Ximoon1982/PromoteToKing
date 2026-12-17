const assert=require('node:assert/strict');
const fs=require('node:fs');
const vm=require('node:vm');
const source=fs.readFileSync(require('node:path').join(__dirname,'../server/release-control/public/release-control-upload.js'),'utf8');
function setup(){
  const nodes=new Map();
  function node(id){
    if(!nodes.has(id)) nodes.set(id,{style:{}, attrs:{}, listeners:{}, setAttribute(k,v){this.attrs[k]=v;},addEventListener(k,v){this.listeners[k]=v;}});
    return nodes.get(id);
  }
  const form=node('packageUploadForm');
  form.reportValidity=()=>true;
  form.getAttribute=()=>'/ReleaseControl.php';
  const requests=[],timers=[];
  class XHR{
    constructor(){this.listeners={};this.upload={listeners:{},addEventListener(k,v){this.listeners[k]=v;}};requests.push(this);}
    addEventListener(k,v){this.listeners[k]=v;}
    open(method,url){this.method=method;this.url=url;}
    send(data){this.data=data;}
    abort(){this.aborted=true;}
    fire(key){this.listeners[key]?.();}
  }
  class FormData {constructor(){this.entries={};}set(k,v){this.entries[k]=v;}}
  const location={href:'https://example.test/ReleaseControl.php'};
  const context={window:{XMLHttpRequest:XHR,crypto:{getRandomValues(a){return a.fill(9);}},location},document:{getElementById:node,baseURI:location.href},URL,FormData,XMLHttpRequest:XHR,Uint8Array,setTimeout:(f)=>{timers.push(f);return timers.length;},clearTimeout:()=>{}};
  vm.runInNewContext(source,context);
  form.listeners.submit({preventDefault(){}});
  return {node,form,requests,timers,location};
}
let t=setup(), upload=t.requests[0];
assert.equal(upload.method,'POST');
assert.equal(upload.url,'https://example.test/ReleaseControl.php');
assert.equal(upload.data.entries.progress_id,'09'.repeat(16));
upload.upload.listeners.progress({lengthComputable:true,loaded:40,total:100});
assert.equal(t.node('packageUploadPercent').textContent,'40%');
assert.equal(t.requests.length,1);
upload.upload.listeners.load();
assert.equal(t.node('packageUploadPercent').textContent,'100%');
assert.equal(t.node('packageInstallProgress').hidden,false);
assert.equal(t.node('packageInstallCount').textContent,'0 of 8 stages complete');
let poll=t.requests[1];
assert.equal(poll.method,'GET');
assert.equal(new URL(poll.url).searchParams.get('package_progress'),'09'.repeat(16));
function response(req,info){req.status=200;req.responseText=JSON.stringify(info);req.fire('load');}
response(poll,{total:8,completed:3,stage:'candidate',state:'running'});
assert.equal(t.node('packageInstallCount').textContent,'3 of 8 stages complete');
assert.equal(t.node('packageInstallProgressFill').style.width,'37.5%');
assert.match(t.node('packageInstallStatus').textContent,/Materializing/);
t.timers.shift()();
poll=t.requests[2];
response(poll,{total:8,completed:5,stage:'backup',state:'running'});
assert.match(t.node('packageInstallStatus').textContent,/Backing up/);
t.timers.shift()();
poll=t.requests[3];
response(poll,{total:8,completed:6,stage:'activation',state:'failed'});
assert.equal(t.node('packageInstallCount').textContent,'6 of 8 stages complete');
assert.match(t.node('packageInstallStatus').textContent,/Installation failed/);
assert.equal(t.timers.length,0);
upload.status=200;upload.responseURL='https://example.test/ReleaseControl.php?package_result=error#package-upload';upload.fire('load');
assert.match(t.location.href,/package_result=error/);
assert.equal(t.node('packageInstallCount').textContent,'6 of 8 stages complete');
t=setup();upload=t.requests[0];upload.upload.listeners.load();
response(t.requests[1],{total:8,completed:8,stage:'complete',state:'complete'});
assert.match(t.node('packageInstallStatus').textContent,/Waiting for result/);
assert.equal(t.timers.length,0);
upload.status=200;upload.responseURL='https://example.test/ReleaseControl.php?package_result=installed#package-upload';upload.fire('load');
assert.equal(t.node('packageInstallCount').textContent,'8 of 8 stages complete');
assert.match(t.location.href,/package_result=installed/);
t=setup();upload=t.requests[0];upload.upload.listeners.load();upload.fire('error');
assert.match(t.node('packageInstallStatus').textContent,/result unknown/);
assert.equal(t.requests[1].aborted,true);
assert.equal(t.node('packageUploadSubmit').disabled,true);
console.log('PASS upload byte progress, real server steps, failed stage, final result and connection loss');
