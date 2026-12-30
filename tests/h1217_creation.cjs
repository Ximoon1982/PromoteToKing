"use strict";
const assert=require("node:assert/strict"),fs=require("node:fs"),vm=require("node:vm");
const model=fs.readFileSync("assets/js/shared/match-lineup-model.js","utf8");
const forecast=fs.readFileSync("assets/js/shared/registration-forecast.js","utf8");
const source=fs.readFileSync("assets/js/pages/match-creation-analyzer.js","utf8");
const marker='      progressStageElements.forEach(stageElement => {';
assert.equal(source.split(marker).length,2);
// Keep the actual analyzer's data/queue/status methods and replace only DOM
// rendering and data transport with a deterministic test adapter.
const instrumented=source.replace(marker,`
      renderAnalysis = (records,state) => { globalThis.lastRender={records,state}; };
      globalThis.probe = {
        createRecord, forecastFailureItems, transportText,
        init(data,loader) {
          basicData=data; currentRecords=buildBasicRecords(data); loadJSON=loader;
        },
        run:runDetailedAnalysis,
        state:()=>({records:currentRecords,paused:isDetailedAnalysisPaused,completed:hasDetailedAnalysisCompleted,status:statusText.textContent,button:analyzeButton.textContent,boardSummary:sumBoards(currentRecords.registered)})
      };
      return;
`+marker);
const now=Math.floor(Date.now()/1000);
const ownUrl="https://api.chess.com/pub/club/promote-to-king",otherUrl="https://api.chess.com/pub/club/opponent";
const team=(url,ratings)=>({"@id":url,players:ratings.map((rating,i)=>({username:"p"+i,rating})),score:0});
const summaries=Array.from({length:77},(_,i)=>({"@id":"https://api.chess.com/pub/match/"+(100000+i),opponent:otherUrl,name:"Match "+i,start_time:now+86400,time_class:"daily"}));
const payload=summary=>({...summary,boards:3,settings:{min_team_players:1,max_rating:1800},teams:{team1:team(ownUrl,[1600,1400,null]),team2:team(otherUrl,[1500,1300,1200])}});
function context({old=false,workerFailure=false,deferred=false,unexpectedPending=false}={}){
 const nodes=new Map();
 const element=()=>({style:{},classList:{toggle(){}},textContent:"",disabled:false});
 const doc={getElementById(id){if(!nodes.has(id))nodes.set(id,element());return nodes.get(id)},querySelectorAll(){return[]}};
 const ctx=vm.createContext({document:doc,console:{error(){},warn(){},log(){}},URL,AbortController,performance,setTimeout,clearTimeout});
 ctx.window=ctx;
 vm.runInContext(model,ctx);
 if(old){ // Faithful old surface: H forecast expects an export not present in G.
   const {ratingValue,...oldExports}=ctx.P2K_MATCH_LINEUP_MODEL;
   ctx.P2K_MATCH_LINEUP_MODEL=Object.freeze(oldExports);
 }
 vm.runInContext(forecast,ctx);
 let attached=[],completed=null;
 ctx.CLUB_ANALYSIS_FAILURE_UI={attach(node,items){attached=items}};
 ctx.P2K_ANALYSIS_COORDINATOR={complete(_key,data){completed=data}};
 ctx.P2K_API_CLIENT={processPriority:async(items,worker,options)=>{
   const successes=[],failures=[],pending=[];
   for(let i=0;i<items.length;i++){
     const item=items[i],key=options.getKey(item,i);
     if(i===0&&deferred){pending.push({item,key});continue;}
     if(i===0&&unexpectedPending){successes.push({item,key});continue;}
     if(i===0&&workerFailure){failures.push({item,key,error:new Error("unexpected worker failure")});options.onProgress({settled:1,state:"failed",item});continue;}
     try{successes.push({item,key,value:await worker(item,i,key,false)});options.onProgress({settled:successes.length+failures.length,state:"succeeded",item});}
     catch(error){failures.push({item,key,error});options.onProgress({settled:successes.length+failures.length,state:"failed",item});}
   }
   return {succeeded:successes,failures,pending,cancelled:false};
 }};
 return {ctx,attached:()=>attached,completed:()=>completed};
}
async function run(opts={}){
 const x=context(opts);await vm.runInContext(instrumented,x.ctx);
 x.ctx.probe.init({registered:summaries,in_progress:[],finished:[]},async url=>payload(summaries.find(s=>s["@id"]===url)));
 await x.ctx.probe.run();
 return {...x,state:x.ctx.probe.state()};
}
(async()=>{
 // Reproduce the exact H failure surface before the fix: the calculation throws.
 const mixed=context({old:true});
 assert.throws(()=>mixed.ctx.P2K_REGISTRATION_FORECAST.analyze(payload(summaries[0]),payload(summaries[0]).teams.team1,payload(summaries[0]).teams.team2),/ratingValue is not a function/);
 const good=await run();assert.equal(good.state.records.registered.length,77);
 good.ctx.P2K_API_CLIENT.diagnostics=()=>({oauthBearerMode:false,transportMode:"serial",configuredConcurrency:1});
 assert.match(good.ctx.probe.transportText(),/serial · configured concurrency 1/);
 good.ctx.P2K_API_CLIENT.diagnostics=()=>({oauthBearerMode:true,oauthGatewayControllerObservedAtMs:1,oauthGatewayRateTarget:20,oauthGatewayObservedLaunchCps:1.2,oauthGatewayObservedCleanCps:1.1,oauthScheduler:{byEndpoint:{"match-detail":{posts:5,submitted:77,returned:77,deferred:0}}}});
 assert.match(good.ctx.probe.transportText(),/target 20.00 req\/s · observed launches 1.20 req\/s/);
 assert.match(good.ctx.probe.transportText(),/submitted 77 · returned 77/);
 assert.equal(good.state.boardSummary.total,231);assert.equal(good.state.boardSummary.unknown,0);
 assert.ok(good.state.records.registered.every(r=>r.detailState==="loaded"&&r.registrationForecast.members===2&&r.registrationForecast.forecast.boards===2));
 assert.equal(good.state.status,"Detailed analyzis complete.");assert.equal(good.completed().failedCount,0);
 const old=await run({old:true});
 assert.equal(old.state.boardSummary.total,231);assert.equal(old.state.boardSummary.unknown,0);
 assert.ok(old.state.records.registered.every(r=>r.detailState==="loaded"&&r.forecastError&&r.registrationForecast.forecast===null));
 assert.match(old.state.status,/77 registration forecast/);assert.equal(old.attached().length,77);assert.equal(old.completed().failedCount,77);
 const failed=await run({workerFailure:true});
 assert.equal(failed.state.records.registered[0].detailState,"failed");assert.equal(failed.state.records.failed,1);
 assert.equal(failed.state.boardSummary.unknown,1);assert.match(failed.state.status,/1 unavailable match detail/);
 assert.equal(failed.attached().length,1);assert.equal(failed.state.button,"Retry failed");
 for(const opts of [{deferred:true},{unexpectedPending:true}]){
   const paused=await run(opts);
   assert.equal(paused.state.records.registered[0].detailState,"pending");assert.equal(paused.state.paused,true);assert.match(paused.state.status,/paused/);
   assert.equal(paused.completed(),null);assert.equal(paused.state.button,"Resume analyzis");
 }
 console.log("PASS H1: 77 registrations, actual board/forecast record handling, mixed old cached model keeps board data and reports forecast failure, unexpected worker failure reconciled, deferred and residual pending never falsely complete");
})().catch(err=>{console.error(err);process.exit(1)});
