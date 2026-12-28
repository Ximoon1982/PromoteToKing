const assert=require('node:assert/strict'), vm=require('node:vm'), fs=require('node:fs'), crypto=require('node:crypto').webcrypto;
const script=fs.readFileSync('assets/js/shared/traffic-analytics.js','utf8');
function test(path, {marker, parent, frame, dashboard, dnt, gpc, widget, referrer, feature}={}) {
 const calls=[], docEvents={}, winEvents={}, url=new URL(path,'https://p2k.test');
 const document={currentScript:{src:'https://p2k.test/assets/js/shared/traffic-analytics.js',hasAttribute:()=>!!widget},body:{dataset:{p2kTrafficPage:marker,widget}},readyState:'complete',referrer:referrer||'',visibilityState:'visible',addEventListener:(k,fn)=>docEvents[k]=fn};
 const window={crypto, P2K_TRAFFIC_DASHBOARD:dashboard, parent, frameElement:frame, P2K_SITE_CONFIG:{features:{trafficAnalytics:feature}}, addEventListener:(k,fn)=>winEvents[k]=fn};
 window.parent ||= window;
 const context={window,document,URL,location:url,navigator:{doNotTrack:dnt,globalPrivacyControl:gpc},crypto,Uint8Array,sessionStorage:{getItem:()=>null,setItem:()=>{}},fetch:(endpoint,opts)=>{calls.push({endpoint,...JSON.parse(opts.body)});return Promise.resolve({})}};
 vm.runInNewContext(script,context);
 return {calls,window,docEvents,winEvents,document};
}
for(const [url,marker] of [['/guides/?guide=dashboard','/guides/dashboard'],['/api/guides/?guide=concept&embed=1','/guides/concept'],['/emailalerts/?verify=SECRET','/emailalerts/'],['/recap2026/private-user','/recap2026/'],['/trophies/','/trophies/']]){
 const t=test(url,{marker,referrer:'https://p2k.test/recap2026/private-user?secret=1'});
 assert.equal(t.calls.length,1); assert.equal(t.calls[0].path,marker);assert.equal(t.calls[0].endpoint,'https://p2k.test/api/traffic/');assert.equal(t.calls[0].referrer,'https://p2k.test/');
 t.document.visibilityState='hidden';t.docEvents.visibilitychange();assert.equal(t.calls[1].path,marker);
}
const d=test('/?page=hall',{dashboard:true});
assert.equal(d.calls.length,0);
const nav=d.window.P2K_TRAFFIC_ANALYTICS.navigate;
nav('/app/dashboard/daily');nav('/app/dashboard/daily');nav('/guides/');nav(null);nav('/guides/concept');nav('/guides/concept');
assert.deepEqual(d.calls.map(c=>[c.event,c.path]),[['pageview','/app/dashboard/daily'],['pagehide','/app/dashboard/daily'],['pageview','/guides/'],['pagehide','/guides/'],['pageview','/guides/concept']]);
assert.notEqual(d.calls[0].view_id,d.calls[2].view_id);assert.equal(d.calls[0].view_id,d.calls[1].view_id);
d.winEvents.pagehide();assert.equal(d.calls.at(-1).path,'/guides/concept');
d.winEvents.pageshow({persisted:true});assert.equal(d.calls.at(-1).event,'pageview');
for(const [id,cls] of [['mySpaceGuidesFrame',''],['mySpaceAlertsFrame',''],['teamInsightsFrame','dashboard-integrated-frame']]){
 const t=test('/guides/?embed=1',{marker:'/guides/',parent:{P2K_TRAFFIC_DASHBOARD:true},frame:{id,classList:{contains:x=>x===cls}}});assert.equal(t.calls.length,0);
}
assert.equal(test('/guides/',{marker:'/guides/',parent:{},frame:null}).calls.length,1);
for(const options of [{gpc:true},{dnt:'1'},{feature:false}])assert.equal(test('/guides/',{marker:'/guides/',...options}).calls.length,0);
assert.equal(test('/assets/recap/?preview=1',{marker:'/recap2026/'}).calls.length,0);
assert.equal(test('/widget',{widget:'competition'}).calls[0].event,'widgetview');
console.log('PASS G collector endpoint, direct/embedded separation, keyed logical navigation, privacy, widget separation');
