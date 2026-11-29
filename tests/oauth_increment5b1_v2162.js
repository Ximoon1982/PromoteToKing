const assert = require('node:assert/strict');
const fs = require('node:fs');
const u = fs.readFileSync('assets/js/shared/upcoming-analysis-core.js','utf8'), c = fs.readFileSync('assets/js/pages/match-creation-analyzer.js','utf8');
const slice=(s,a,b)=>s.slice(s.indexOf(a),s.indexOf(b,s.indexOf(a)));
const upcoming=slice(u,"  function uniqueRegistrationReferences","  window.P2K_MATCH_HISTORY_SUMMARIZER");
const run=new Function("fixture",`
const console={warn(){},error(){}};
const window={P2K_API_CLIENT:{processPriority:fixture.process},P2K_ANALYSIS_COORDINATOR:{complete:(...a)=>fixture.completed.push(a)}};
const performance={now:()=>fixture.paint++};
const state={processing:false,processed:false,matches:[],failedReferences:[],pendingReferences:[],failedDetails:[],expandedDetails:new Set()};
const analyzeButton={},resultsBox={},recruitmentRecap={},searchToolbar={},progressBar={style:{}},statusText={},PAGE_SIZE=10,MODE={},MATCH_LIST_URL="index";
let activeAnalysis=null;
class CancellationError extends Error{}
const AbortController=fixture.AbortController;
const setStatus=(...x)=>fixture.status.push(x),allowScreenUpdate=async()=>{fixture.frames++},renderResults=()=>{},showCancelButton=()=>{},showRetryFailedButton=()=>{},hideCancelButton=()=>{};
const analyzeMatch=x=>({raw:x,cacheKey:x["@id"]});
const loadJSON=async(url,signal,options)=>{fixture.requests.push(url);if(url==="index")return fixture.indices.shift();if(fixture.deferred.has(url))throw {deferred:true};if(fixture.fail.has(url))throw Error("fixture failed");return {"@id":url}};
${upcoming}
return {analyzeUpcomingMatches,retryFailedMatches,state};
`);
const fixture=()=>{const f={indices:[],requests:[],completed:[],status:[],deferred:new Set(["b"]),fail:new Set(["c"]),paint:0,frames:0,AbortController:class{signal={aborted:false};abort(){this.signal.aborted=true}}};f.process=async(items,worker,opts)=>{const succeeded=[],failures=[],pending=[];for(let i=0;i<items.length;i++){const item=items[i];try{succeeded.push({item,index:i,value:await worker(item,i)})}catch(error){(error.deferred?pending:failures).push({item,index:i,error})}opts.onProgress({settled:succeeded.length+failures.length,total:items.length,item,state:pending.some(e=>e.item===item)?"deferred":"succeeded"})}return {succeeded,failures,pending,cancelled:false}};return f};
const creation=slice(c,"      async function loadDetailedRecords","      function renderMetric");
const create=new Function("fixture",`
const console={error(){}};
const window={P2K_API_CLIENT:{processPriority:fixture.process}},activeController={signal:{aborted:false}},performance={now:()=>200};
const detailQueuePlan=records=>({all:records.registered,registration:records.registered,recent30:[],last30:[]}),renderAnalysis=()=>{},throwIfCancelled=()=>{},updateProgressStages=()=>{},setStatus=()=>{},progressStageForRecord=()=> "registration",progressStageLabel=()=> "stage";
class CancelledError extends Error{}
const loadJSON=async url=>{fixture.requests.push(url);if(fixture.deferred.has(url))throw {deferred:true};if(fixture.fail.has(url))throw Error("fixture failed");return {boards:1}};
const createRecord=(summary,status,detail,error)=>({summary,status,detail,error,detailState:detail?"loaded":error?"failed":"pending"});
${creation}
return loadDetailedRecords;
`);
(async()=>{
const f=fixture(),app=run(f);const refs=["a","b","a","c","d"].map(x=>({"@id":x}));f.indices.push({registered:refs},{registered:refs.filter(x=>x["@id"]!=="d")});await app.analyzeUpcomingMatches();assert.equal(f.requests.filter(x=>x==="a").length,1);assert.equal(f.frames,2);assert.equal(app.state.matches.length,1);assert.equal(app.state.pendingReferences.length,1);assert.equal(app.state.failedReferences.length,1);assert.equal(f.completed.length,0);f.deferred.clear();f.fail.clear();f.indices.push({registered:refs.filter(x=>x["@id"]!=="d")});await app.retryFailedMatches();assert.equal(app.state.matches.length,3);assert.equal(app.state.pendingReferences.length,0);assert.equal(app.state.failedReferences.length,0);assert.equal(f.requests.filter(x=>x==="a").length,1);
const f2=fixture(),app2=run(f2);f2.indices.push({registered:refs},{bad:true});await app2.analyzeUpcomingMatches();assert(app2.state.matches.some(x=>x.cacheKey==="d"));
const g=fixture(),load=create(g);const records={registered:["a","b","c","d"].map(x=>({summary:{"@id":x},status:"registered",detailState:x==="a"?"loaded":"pending"}))};await assert.rejects(load(records,1));assert.equal(records.registered[1].detailState,"pending");assert.equal(records.failed,1);assert(!g.requests.includes("a"));g.deferred.clear();g.fail.clear();records.registered[2].detailState="pending";await load(records,2,true);assert(records.registered.every(x=>x.detailState==="loaded"));
assert(c.includes("if (!resume && hasDetailedAnalysisCompleted)"));
assert(c.includes("finally { isTargetedAnalysisRunning = false; }"));
console.log("PASS actual 5B.1 functions: dedup, no per-item frames, deferred, failure, final refresh, resume, retained chart data");
})().catch(error=>{console.error(error);process.exitCode=1;});
