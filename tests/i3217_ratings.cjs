const assert=require('node:assert/strict');
require('../assets/js/shared/ongoing-match-projection.js');
const M=globalThis.P2K_ONGOING_MATCH,fixture=require('./i2217_fairplay_fixture.json');
const elo=(a,b)=>1/(1+10**((b-a)/400));
const make=()=>M.build(fixture,'2017912');
function harness(d,policy){
 let t=Date.now(),reads=new Map(),greenReads=0,batches=[],sleepCalls=[];
 const clock=()=>t,sleep=async ms=>{sleepCalls.push(ms);t+=ms;};
 const api={
  jsonDetailed:async(url,opts)=>{
   const n=decodeURIComponent(url.split('/').at(-2));
   if(opts.cacheMode==='cache-only')throw Error('cache miss');
   assert.equal(opts.deferMode,'return');assert.equal(opts.trafficClass,'foreground');
   reads.set(n,(reads.get(n)||0)+1);
   return policy(n,reads.get(n),t);
  },
  processPriority:async(items,worker,opts)=>{
   batches.push([...items]);const pending=[],failures=[],succeeded=[];
   for(const item of items)try{succeeded.push({item,value:await worker(item)});}
   catch(error){if(error.deferred){pending.push({item});opts.onProgress({item,state:'deferred',error});}
                else failures.push({item,error});}
   return {pending,failures,succeeded};
  }};
 const hydrate=(opts={})=>M.hydrate(d,{api,fetchGreen:async names=>{greenReads+=names.length;return{}},now:t,clock,sleep,...opts});
 return {hydrate,reads,batches,sleepCalls,advance:ms=>{t+=ms},get greenReads(){return greenReads}};
}
const value=(n,t)=>({data:{chess_daily:{last:{rating:n.startsWith('t1')?1700:1500}}},fetchedAt:t});
const deferred=(t,delay)=>Object.assign(Error('controller deferred'),{deferred:true,notBeforeMs:t+delay});
(async()=>{
 const d=make(),names=[...d.needed],two=new Set(names.filter(n=>n.startsWith('t2')).slice(0,2));
 assert.equal(names.length,94);
 let h=harness(d,(n,k,t)=>{if(!two.has(n)&&k===1)throw deferred(t,1000+names.indexOf(n));return value(n,t);});
 await h.hydrate();
 assert.deepEqual(h.batches.map(x=>x.length),[94,92]);assert.equal(h.greenReads,94);
 assert.deepEqual(h.sleepCalls,[1000+Math.max(...names.filter(n=>!two.has(n)).map(n=>names.indexOf(n)))]);assert.equal(d.ratings.size,94);
 assert.deepEqual(M.project(d,'team1',elo).acquisition,{current:94,pending:0,failed:0,unavailable:0});
 assert.equal(M.project(d,'team1',elo).neutral,0);
 assert.equal(h.reads.get([...two][0]),1);
 assert.equal(M.project(d,'team1',elo).scores[0],113.5);
 const partial=make(),unknown=names.find(n=>n.startsWith('t1')),failed=names.find(n=>n.startsWith('t1')&&n!==unknown);
 h=harness(partial,(n,k,t)=>{
  if(two.has(n))return value(n,t);
  if(n===unknown)return {data:{},fetchedAt:t};
  if(n===failed&&k===1)throw Error('network failure');
  if(k===1)throw deferred(t,60000);
  return value(n,t);
 });
 await h.hydrate();
 const p=M.project(partial,'team1',elo);
 assert.deepEqual(p.acquisition,{current:2,pending:90,failed:1,unavailable:1});assert.equal(p.neutral,72);
 assert.deepEqual(p.expected,[149.5,132.5]);assert.deepEqual(h.sleepCalls,[]);
 // Retry before deadline: recover terminal failure only, not pending or successes.
 await h.hydrate();assert.deepEqual(h.batches.map(x=>x.length),[94,1]);
 assert.equal(h.greenReads,94);
 h.advance(60001);await h.hydrate();
 assert.deepEqual(h.batches.map(x=>x.length),[94,1,90]);
 for(const n of two)assert.equal(h.reads.get(n),1);
 assert.equal(h.reads.get(unknown),1);assert.equal(h.reads.get(failed),2);
 assert.deepEqual(M.project(partial,'team1',elo).acquisition,{current:93,pending:0,failed:0,unavailable:1});
 // A valid match-start fallback doesn't conceal acquisition status or block resume.
 const fallback=make();fallback.starts.set(names[0],1400);
 h=harness(fallback,(n,k,t)=>{throw deferred(t,60000)});
 await h.hydrate();
 assert.equal(fallback.ratings.get(names[0]).source,'Match start');
 assert.equal(M.project(fallback,'team1',elo).acquisition.pending,94);
 // Fresh match requests also honor the same bounded deadline.
 let time=100000,attempts=0;
 const options={clock:()=>time,sleep:async ms=>{time+=ms}};
 assert.equal(await M.retryDeferred(async()=>{if(++attempts===1)throw deferred(time,1000);return 123},options),123);
 assert.equal(time,101000);
 await assert.rejects(M.retryDeferred(async()=>{throw deferred(time,60000)},options),/controller deferred/);
 assert.equal(time,101000);
 console.log('PASS I3: 2/94 then 94/94; only deferred entries retried, deadline and retry preserved, failures/unavailable distinct, no false completion, neutral forecast and Fair Play unchanged, match-start fallback, fresh-match deferral.');
})().catch(err=>{console.error(err);process.exitCode=1});
