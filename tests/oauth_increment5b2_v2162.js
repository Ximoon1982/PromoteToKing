const assert = require("node:assert/strict");
const fs = require("node:fs");
const c = fs.readFileSync("assets/js/pages/challenge-list-assistant.js","utf8");
const f = fs.readFileSync("assets/js/pages/find-match.js","utf8");
const part = (s,a,b) => {const i=s.indexOf(a), j=s.indexOf(b,i);assert(i>=0&&j>i);return s.slice(i,j);};
const history = part(c,"  async function loadHistoryBoardRows(","  async function activityBoardRows(");
const boards = part(c,"  function matchBoards(","  async function boardHistoryForClub(");
const recommend = part(c,"  async function evaluateRecommendationCandidate(","  function recommendationHistorySummary(");
const make = new Function("fixture",`
const window={P2K_API_CLIENT:{processPriority:fixture.batch}};
const PREFLIGHT_SLUG="p2k";
class StopError extends Error{}
const fetchJSON=async(url)=>{fixture.requests.push(url);return fixture.data[url]};
const matchStartTimestamp=m=>m.start_time??null;
const apiURL=(slug,suffix="")=>slug+suffix;
const candidateHasP2KMatch=(idx,status)=>idx[status]?.some(m=>m.p2k)||false;
const waitRecommendation=async()=>{};
const boardHistoryForClub=async()=>fixture.history;
${boards}
${history}
${recommend}
return {loadHistoryBoardRows,evaluateRecommendationCandidate,matchBoards};
`);
function fixture(){
 const x={requests:[],data:{},history:{averageBoards:8,boardCounts:[8],count:1,totalBoards:8,latestStart:10},pending:false,queued:0};
 x.batch=async(items,worker)=>{x.queued+=items.length;if(x.pending)return {succeeded:[],failures:[],pending:items,cancelled:false};
 return {succeeded:await Promise.all(items.map(async item=>({item,value:await worker(item)}))),failures:[],pending:[],cancelled:false};};
 return x;
}

const matchFunctions=part(f,"      async function searchMatches(","      window.addEventListener(\"p2k-auth-change\"");
const createAssistant=new Function("fixture",`
const window={P2K_API_CLIENT:{processPriority:fixture.batch},P2K_ANALYSIS_COORDINATOR:{complete:(...x)=>fixture.completed.push(x)}};
const console={error(){},warn(){}},performance={now:()=>fixture.paint++};
const usernameInput={value:"player",focus(){}},searchButton={},resultsBox={},ratingsBox={style:{}},cancelButton={dataset:{}};
let activeSearch=null,processedCache=null,dashboardRecommendationWarning="",dashboardRecommendationFromCache=false,dashboardRecommendationTerminal=false;
const dashboardRecommendationMode=false,CLUB_ID="p2k",CLUB_MATCHES_URL="index";
class CancellationError extends Error{}
const AbortController=class {signal={aborted:false};abort(){this.signal.aborted=true}};
const normalizeUsername=x=>x.toLowerCase(),normalizeClubReference=x=>x.split("/").pop();
const buildPlayerClubMembershipSet=r=>new Set(r.clubs);
const readDashboardCache=()=>null,showRatings=()=>{},showUserAvatar=()=>{},hideUserAvatar=()=>{},hideMatchSearchToolbar=()=>{},showMatchSearchToolbar=()=>{},showCancelButton=()=>{},hideCancelButton=()=>{};
const logValidUsernameSearch=()=>{},logCompletedAnalysis=()=>{fixture.logs++},postDashboardRecommendations=()=>{},applyFiltersFromCache=()=>processedCache.entries.length;
const setStatus=(...x)=>fixture.status.push(x);
const loadJSON=async(url,signal,options)=>{fixture.requests.push(url);if(url.endsWith("/clubs"))return {clubs:fixture.member?["p2k"]:[]};if(url==="index")return {registered:fixture.index};if(url.includes("/pub/player/"))return {username:"player"};if(fixture.deferred.has(url))throw {deferred:true};return {"@id":url,settings:{rules:"chess",time_class:"daily"}}};
const fetch=async(url)=>{fixture.requests.push("stats");return {ok:true,json:async()=>({chess_daily:{last:{rating:1500}}})}};
const getLastRating=(s,k)=>s[k]?.last?.rating??null;
const isSupportedDailyMatch=()=>true,findPromoteToKingTeam=()=>({}),findOpponentTeam=()=>({}),userBelongsToTeamClub=()=>false,isUserRegistered=()=>false,ratingForMatch=()=>1500,getRatingBounds=()=>({}),numericBound=x=>x,findRegisteredPlayer=()=>null,evaluateRecommendation=()=>({lineupSelected:true,recommended:true}),isTeamUnlocked=()=>true,isRatingEligible=()=>true;
${matchFunctions}
return {searchMatches,retryFailedMatches,get cache(){return processedCache}};
`);
function assistantFixture(member){
 const x={member,requests:[],completed:[],logs:0,status:[],paint:0,deferred:new Set(["b"]),index:["a","a","b","c"].map(id=>({"@id":id,time_class:"daily"}))};
 x.batch=async(items,worker,options)=>{const succeeded=[],failures=[],pending=[];for(const [i,item] of items.entries()){try{succeeded.push({item,index:i,value:await worker(item,i)})}catch(error){(error.deferred?pending:failures).push({item,index:i,error})}options.onProgress({settled:succeeded.length+failures.length,total:items.length});}return {succeeded,failures,pending,cancelled:false}};
 return x;
}

(async()=>{
 const x=fixture(), app=make(x); x.data.b={boards:12};
 const rows=await app.loadHistoryBoardRows([{boards:0,start_time:1},{"@id":"b",boards:null,start_time:2},{boards:5,start_time:3}],{aborted:false});
 assert.deepEqual(rows,[{started:1,boards:0},{started:2,boards:12},{started:3,boards:5}]);
 assert.equal(x.queued,1);assert.deepEqual(x.requests,["b"]);
 x.pending=true;await assert.rejects(app.loadHistoryBoardRows([{"@id":"b",start_time:2}],{aborted:false}),e=>e.deferred===true);
 const entry={slug:"other",url:"url",fallbackName:"Other",sourceIndex:0};
 const data={settings:{exclusionDays:30,exclusionCutoffSeconds:1,historyCutoffSeconds:1,historyDays:30,criterionMode:"average",minimumBoards:10},relationships:{registered:new Set(),recentStarted:new Set()}};
 const run={controller:{signal:{aborted:false}}};
 x.requests=[];x.data["other/matches"]={registered:[{p2k:true}],in_progress:[],finished:[]};x.data.other={name:"Other"};
 assert.equal((await app.evaluateRecommendationCandidate(entry,data,run)).eligible,false);assert.deepEqual(x.requests,["other/matches"]);
 x.requests=[];x.data["other/matches"].registered=[];assert.equal((await app.evaluateRecommendationCandidate(entry,data,run)).eligible,false);assert.deepEqual(x.requests,["other/matches"]);
 x.requests=[];x.history.averageBoards=12;assert.equal((await app.evaluateRecommendationCandidate(entry,data,run)).eligible,true);assert.deepEqual(x.requests,["other/matches","other"]);
 x.requests=[];data.relationships.registered.add("other");assert.equal((await app.evaluateRecommendationCandidate(entry,data,run)).eligible,false);assert.equal(x.requests.length,0);
 assert(c.includes('settings.combine !== "any" && outcomes.some(item => !item.pass)'));
 assert(c.includes("classificationBatch.pending.forEach"));
 assert(c.includes("data.cursor = evaluationBatch.pending[0].item.currentIndex"));
 const search=part(f,"      async function searchMatches(","      async function retryFailedMatches(");
 assert(search.indexOf("const clubsResponse = await")<search.indexOf("const [ratings, profile, clubMatches] = await Promise.all"));
 assert(search.includes("const pendingItems = batch.pending.map"));
 assert(search.includes("!run.cancelled && !pendingItems.length"));
 const retry=part(f,"      async function retryFailedMatches(","      window.addEventListener");
 assert(retry.includes("processedCache.pendingItems = batch.pending.map"));
 assert(retry.includes("networkOnly: true"));
 assert(f.includes("processedCache.cancelled || processedCache.pendingItems?.length || processedCache.failedCount"));
 const n=assistantFixture(false),nonmember=createAssistant(n);await nonmember.searchMatches();assert.equal(n.requests.length,1);assert(n.requests[0].endsWith("/clubs"));
 const m=assistantFixture(true),assistant=createAssistant(m);await assistant.searchMatches();
 assert.equal(m.requests.filter(x=>x==="a").length,1);assert.equal(assistant.cache.pendingItems.length,1);assert.equal(assistant.cache.entries.length,2);assert.equal(m.completed.length,0);assert.equal(m.logs,0);
 m.deferred.clear();m.index=m.index.filter(x=>x["@id"]!=="c");await assistant.retryFailedMatches();
 assert.deepEqual(assistant.cache.entries.map(e=>e.match["@id"]),["a","b"]);assert.equal(assistant.cache.pendingItems.length,0);assert.equal(m.requests.filter(x=>x==="a").length,1);assert.equal(m.requests.filter(x=>x==="b").length,2);
 console.log("PASS actual history, recommendation, Match Assistant search and retry: exclusions, dedup, pending, retained results, current registration");
})().catch(error=>{console.error(error);process.exitCode=1;});
