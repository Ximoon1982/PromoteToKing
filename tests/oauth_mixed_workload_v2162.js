const assert = require("node:assert/strict");
const {Bench,MIXED_PLAN,WORKLOADS,mixedSummary}=require("../assets/js/pages/oauth-performance-lab.js");
const wait=ms=>new Promise(r=>setTimeout(r,ms));
async function exercise({throttle=false,wrongDeferral=false}={}){
 const names=Array.from({length:20000},(_,i)=>"fixture-"+i);
 const plan=MIXED_PLAN.map(c=>({...c,admissionMs:100,minAdmissionMs:60,drainMs:100,sampleMs:1000}));
 let bench, active=0, peak=0,bg=0,peakBg=0,requests=0,foregroundDeferrals=0,actual429=0;
 const urls=new Set(),roles=new Set(),lanePeak={},phasePosts=new Map();
 const post=async(body,signal)=>{
  const phase=bench.phase.m.config;
  roles.add(phase.name);assert.equal(body.rate_cps,20);
  assert(body.requests.length<=8&&body.concurrency<=body.requests.length);
  assert(["foreground","background"].includes(body.traffic_class));
  if(phase.workloads.length===1)assert.equal(body.traffic_class,"background");
  if(phase.workloads.length===2)assert.equal(body.traffic_class,"foreground");
  const isBg=body.traffic_class==="background";
  active++;peak=Math.max(peak,active);if(isBg){bg++;peakBg=Math.max(peakBg,bg)}
  assert(active<=4&&bg<=2);requests+=body.requests.length;
  for(const r of body.requests){assert(!urls.has(r.url),"duplicate URL");urls.add(r.url);}
  const launch=Date.now();await wait(3);
  const protect=isBg&&phase.workloads.length===3;
  const limit=throttle&&phase.workloads.length===3&&!isBg&&!actual429;
  const wrong=wrongDeferral&&protect;
  if(limit)actual429+=body.requests.length;
  if(protect&&!wrong)foregroundDeferrals+=body.requests.length;
  const rows=body.requests.map(r=>protect?{id:r.id,status:503,deferred:true,deferred_reason:wrong?"rate-cooldown":"foreground-protection",headers:{"retry-after":"1"}}:{id:r.id,status:limit?429:200,elapsed_ms:3,json:{status:"basic"},headers:limit?{"retry-after":"1"}:{}});
  active--;if(isBg)bg--;
  return {ok:true,mode:"oauth-bearer",controller:{rate_target_cps:20,effective_ceiling_cps:30,observed_launch_cps:20,observed_clean_cps:20,cooldown_remaining_ms:limit?1000:0},elapsed_ms:3,gateway_timing:{curl_intervals_ms:protect?[]:body.requests.map((_,i)=>[launch+i*.001,launch+3+i*.001])},results:rows};
 };
 bench=new Bench({names,seed:1234,post,plan,maxMs:2500,postTimeout:500});
 const result=await bench.run();
 assert.equal(result.mode,"mixed-workload");assert.equal(result.benchmark_revision,11);
 assert(peak<=4&&peakBg<=2);assert(!JSON.stringify(result).includes("fixture-"));
 for(const p of result.scenarios)for(const w of Object.values(p.workloads)){assert(w.peak_posts<=2);assert.equal(w.missing,0);assert.equal(w.submitted,w.received+w.deferred);}
 if(throttle||wrongDeferral){
   assert(result.stop_reason.includes("cooldown"));assert.equal(result.scenarios[3].status,"not run");assert(!result.mixed.background_resumed);
 }else{
   assert.equal(result.stop_reason,null);assert.equal(roles.size,4);
   assert(foregroundDeferrals>0);assert.equal(result.throttle_episodes,0);assert(result.mixed.foreground_protection_observed);
   assert(result.mixed.background_resumed);
   assert(result.scenarios[2].workloads.recruitment.successful>0&&result.scenarios[2].workloads.analysis.successful>0);
   assert.equal(result.scenarios[2].workloads.refresh.foreground_protection,foregroundDeferrals);
   assert.equal(result.scenarios[2].workloads.refresh.cooldown_deferred,0);
   assert.equal(result.scenarios[2].workloads.refresh.successful,0);
 }
 return {requests,peak,peakBg,foregroundDeferrals,stop:result.stop_reason};
}
(async()=>{assert.equal(MIXED_PLAN.length,4);const clean=await exercise();const throttled=await exercise({throttle:true});const deferred=await exercise({wrongDeferral:true});console.log("PASS mixed workload scheduling, independent limits, background protection, recovery, actual 429 and cooldown stop, sanitized report",JSON.stringify({clean,throttled,deferred}));})().catch(error=>{console.error(error);process.exitCode=1;});
