const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const code=fs.readFileSync(require('node:path').join(__dirname,'../assets/js/shared/traffic-analytics.js'),'utf8');
function run({path,frame=false,engine=false,gpc=false,widget=false}){
 const requests=[],handlers={};
 const location={href:'https://www.promotetoking.org'+path};
 const window={location,crypto:{getRandomValues:a=>a.fill(2)},frameElement:frame?{classList:{contains:()=>engine}}:null,addEventListener:(k,fn)=>handlers[k]=fn};
 window.parent=frame?{}:window;
 const document={currentScript:{hasAttribute:()=>widget,src:'https://www.promotetoking.org/assets/js/shared/traffic-analytics.js'},body:{dataset:{widget:'competition'}},readyState:'complete',referrer:'',addEventListener:()=>{}};
 const sessionStorage={getItem:()=>null,setItem:()=>{}};
 vm.runInNewContext(code,{URL,window,document,location,navigator:{globalPrivacyControl:gpc},crypto:window.crypto,sessionStorage,fetch:(url,o)=>{requests.push([url,JSON.parse(o.body)]);return Promise.resolve({})}});
 handlers.pagehide?.();
 return requests;
}
assert.equal(run({path:'/FindMatch.htm?dashboardRecommendations=1',frame:true,engine:true}).length,0);
for(const [path,opts] of [['/app/',{}],['/matchassistant/?dashboardRecommendations=1',{}],['/FindMatch.htm?dashboardAssistant=1',{frame:true}],['/FindMatch.htm?dashboardRecommendations=1',{frame:true,engine:false}]]){
 const rs=run({path,...opts});
 assert.equal(rs.length,2);
 assert.equal(rs[0][1].event,'pageview');
 assert.equal(rs[0][1].path,path.split('?')[0]);
}
assert.equal(run({path:'/app/',gpc:true}).length,0);
assert.equal(run({path:'/server/widgets/public/embed.php',widget:true})[0][1].event,'widgetview');
console.log('PASS D traffic: raw path, visible assistant, widget, GPC and hidden recommendation-engine isolation');
