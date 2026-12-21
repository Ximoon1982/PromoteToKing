const assert=require("node:assert/strict"),fs=require("node:fs"),vm=require("node:vm");
const read=p=>fs.readFileSync(p,"utf8");
const ctx=vm.createContext({});
vm.runInContext(read("assets/js/shared/match-lineup-model.js"),ctx);
vm.runInContext(read("assets/js/shared/registration-forecast.js"),ctx);
const model=ctx.P2K_REGISTRATION_FORECAST;
const make=r=>({players:r.map((rating,i)=>rating===undefined?{username:"p"+i}:{username:"p"+i,rating})});
const home=make([1241,1209,1389,1287,1273,1159,1325,undefined,1228,1092,997,1209,974,1250,1178,1034,1166,1221,1288,1361,undefined,1161,1375,1243,1094,undefined,1118,1121,1332,1231,1136,922,982,1323,1365,1156,1247,1383,1208,866,1391,1292,1307,1188,1262,1212,1184,768,1209]);
const away=make([1118,933,1088,1065,1084,1160,1294,1356,921,980,681,1158,1156,1121,930,1218,1176,991,1170,1146,1062,594,1109,1248,908,595,1037,978,1040,1252,542,1031,1179,1116,1269,752,1358,1277,1096,1101,1095,1015,630]);
const detail={boards:43,settings:{max_rating:1400,min_team_players:5}};
const repaired=model.analyze(detail,home,away);
assert.equal(home.players.length,49);assert.equal(repaired.knownMembers,46);assert.equal(repaired.ownUnknown,3);assert.equal(repaired.forecast.boards,43);
const fullyRated=model.analyze(detail,{players:home.players.filter(p=>p.rating!==undefined)},away);
assert.equal(repaired.forecast.projected,fullyRated.forecast.projected);assert.equal(repaired.forecast.win,fullyRated.forecast.win);
assert.equal(repaired.members,null); // exact eligible total remains unknown, forecast is known
assert.equal(model.analyze(detail,make([1200,undefined]),make([1200,1200])).forecast,null);
assert.equal(model.analyze({settings:{max_team_players:1,min_team_players:1}},make([1200,undefined]),make([1200,undefined])).forecast.boards,1);
assert.equal(model.analyze({settings:{min_team_players:2}},make([1200,undefined]),make([1200])).forecast,null);
assert.equal(model.analyze(detail,make([1200]),make([1300])).forecast.projected,0);
assert.equal(model.analyze({settings:{min_team_players:1}},make([]),make([])).forecast.boards,0);
assert.equal(model.analyze(detail,make([1200]),{}).forecast,null);
const summary=model.aggregate([{registrationForecast:repaired},{registrationForecast:{forecast:null}}]);assert.equal(summary.known,1);assert.equal(summary.unknown,1);
console.log("PASS MAF3 exact Team Italia lineup, missing paired ratings, caps, minimum uncertainty, zero and aggregate coverage");

async function transportTests(){
 const requests=[];let oauth=false;let next=()=>new Response('{"boards":43}',{status:200,headers:{"content-type":"application/json"}});
 const window={P2K_API_MODULES:{},setTimeout,clearTimeout};
 vm.runInNewContext(read("assets/js/shared/api-transport.js"),{window,Headers,Date,JSON,AbortController,document:{querySelector:()=>null}});
 const err=(m,o)=>Object.assign(Error(m),o);
 const t=window.P2K_API_MODULES.transport.create({nativeFetch:async(u,o)=>{requests.push(o);return next()},defaultTimeoutMs:1000,jsonpEnabled:false,counters:{fetches:0,conditionalFetches:0},integer:v=>v||1000,normalizeUrl:x=>x,apiError:err,abortError:err,timeoutError:err,normalizeError:e=>e,isCancelled:()=>false,categoryForStatus:()=>({}),oauthSessionActive:()=>oauth,executeOAuthGateway:async(u,o)=>{requests.push(o);return next()},waitForRealOAuthDecision:async()=>{},oauthBearerMode:()=>oauth,retryAfterDeadline:()=>0});
 const old={etag:"old",lastModified:"yesterday",body:'{"boards":40}',fetchedAt:1};
 const url="https://api.chess.com/pub/match/5012416";
 let s=await t.fetchSnapshot(url,old,{forcePayload:true});assert.equal(requests[0].cache,"no-store");assert.ok(!requests[0].headers.has("If-None-Match"));assert.equal(JSON.parse(s.body).boards,43);assert.equal(s.etag,"");assert.equal(s.lastModified,"");
 oauth=true;s=await t.fetchSnapshot(url,old,{forcePayload:true});assert.ok(!requests[1].headers.has("If-Modified-Since"));assert.equal(s.transport,"fetch");
 next=()=>new Response(null,{status:304});s=await t.fetchSnapshot(url,old,{});assert.equal(s.transport,"conditional-cache");assert.equal(s.body,old.body);assert.ok(requests[2].headers.has("If-None-Match"));await assert.rejects(t.fetchSnapshot(url,old,{forcePayload:true}));
 console.log("PASS MAF2 unconditional explicit refresh (direct and OAuth), ordinary 304, discarded obsolete validators");
}
transportTests().catch(e=>{console.error(e);process.exit(1)});
