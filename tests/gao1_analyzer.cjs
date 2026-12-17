const fs=require("node:fs"),vm=require("node:vm"),assert=require("node:assert/strict");
const analyzer=fs.readFileSync("assets/js/pages/match-creation-analyzer.js","utf8");
const begin=analyzer.indexOf("      const matchDetailProvenance=new Map();"),end=analyzer.indexOf("      function localToday()",begin);
assert(begin>=0&&end>begin);
const now=Math.floor(Date.now()/1000),url=id=>"https://api.chess.com/pub/match/"+id;
const record=id=>({summary:{"@id":url(id),opponent:"https://api.chess.com/pub/club/rivals"},status:"finished"});
let local=0,live=0,failLocal=false;
const fake=(id,status="finished")=>({detail:{id,status,teams:{a:{"@id":"https://api.chess.com/pub/club/promote-to-king"},b:{"@id":"https://api.chess.com/pub/club/rivals"}}},verified_at:now,prior_http_status:404});
const ctx=vm.createContext({P2K_CLUB_SLUG:"promote-to-king",REQUEST_ATTEMPTS:1,throwIfCancelled(){},CancelledError:class extends Error{},opponentSlug:u=>String(u||"").split("/").pop(),AbortController,document:{getElementById:()=>null},window:{setTimeout,clearTimeout,P2K_API_CLIENT:{jsonDetailed:async(u,o)=>{if(o.cacheProbe){if(u===url(1))return {data:{cached:true},cacheState:"HIT"};throw Object.assign(Error("miss"),{code:"CACHE_MISS"})}live++;o.acquisitionObserver({phase:"started",background:false});o.acquisitionObserver({phase:"unchanged",background:false});return {data:{network:true},cacheState:"REFRESH",transport:"conditional-cache"}}}},fetch:async u=>{local++;return {ok:!failLocal,json:async()=>({ok:true,source:"green_analyzer_projection",matches:{2:fake(2),3:fake(3,"registered")}})}}});
vm.runInContext(analyzer.slice(begin,end)+";globalThis.test={prefetchGreenDetails,loadJSON,source:u=>matchDetailProvenance.get(u),stats:()=>acquisitionStats};",ctx);
(async()=>{
 const t=ctx.test;
 assert.equal((await t.loadJSON(url(1),null,null,true)).cached,true);assert.equal(local,0);assert.equal(live,0);
 await assert.rejects(t.loadJSON(url(2),null,null,true),e=>e.code==="CACHE_MISS");
 await t.prefetchGreenDetails([record(2),record(3)]);
 assert.equal(local,1);assert.equal((await t.loadJSON(url(2))).id,2);assert.equal(t.source(url(2)),"GREEN_AFTER_404");assert.equal(live,0);
 assert.equal((await t.loadJSON(url(3))).network,true);assert.equal(t.source(url(3)),"REVALIDATED");assert.equal(t.stats().unchanged,1);
 failLocal=true;await t.prefetchGreenDetails([record(2)]);assert.equal((await t.loadJSON(url(2))).network,true);
 const client=fs.readFileSync("assets/js/shared/api-client.js","utf8");
 const start=client.indexOf("  async function processPriority("),finish=client.indexOf("\n  function ",start+10);
 assert(start>=0&&finish>start);
 let prepared=[],network=0;
 const scheduler=vm.createContext({window:{},oauthContext:{waitForRealDecision:async()=>{},isBearerMode:()=>false,logicalConcurrency:4},inferItemPriority:()=>0,normalizeUrl:x=>x,isCancelled:()=>false,normalizeError:e=>e,integer:v=>v||4,effectiveBatchConcurrency:()=>4,makeBatchResult:x=>x,abortError:()=>Error("abort"),console});
 vm.runInContext(client.slice(start,finish),scheduler);
 const r=await scheduler.processPriority([1,2],async(item,_i,_key,probe)=>{
   if(probe){if(item===1)return "browser";throw Object.assign(Error("miss"),{code:"CACHE_MISS"})}
   if(prepared.includes(item))return "green";network++;return "network";
 },{cacheFirst:true,getKey:String,beforeNetwork:async items=>{prepared=Array.from(items)}});
 assert.deepEqual(prepared,[2]);assert.equal(network,0);assert.equal(r.succeeded.length,2);
 console.log("PASS GAO1 browser cache first, batch Green fallback, status mismatch, failure fallback, conditional provenance and scoped acquisition counts");
})().catch(e=>{console.error(e);process.exit(1)});
