const assert = require("node:assert/strict");
const fs = require("node:fs");
const historyPaths=["assets/js/shared/match-history-ui.js","TeamFrance/MatchAnalyzer/assets/match-history-ui.js","TGP/MatchAnalyzer/assets/match-history-ui.js"];
const analyzerPaths=["assets/js/pages/analyze-match.js","TeamFrance/MatchAnalyzer/assets/analyze-match.js","TGP/MatchAnalyzer/assets/analyze-match.js"];
const read=p=>fs.readFileSync(p,"utf8");
const part=(s,a,b)=>{const i=s.indexOf(a), j=s.indexOf(b,i);assert(i>=0&&j>i);return s.slice(i,j)};
function historyFixture(source,fixture){
 const code=part(source,"  function createContext(","  document.addEventListener(\"keydown\"");
 const hydrate=part(source,"  function hydrate(root","  window.P2K_MATCH_HISTORY_UI =");
 return new Function("fixture",`
 const hostsInFlight=new WeakSet(),rootContexts=new WeakMap(),pendingRefreshes=new WeakMap();
 const matchId=v=>String(v).match(/(\\d+)$/)?.[1]||"";
 const window={location:{href:"https://site.test/"},P2K_MATCH_HISTORY_SUMMARIZER:()=>({p2kWinProbability:.5,p2kCount:1,opponentCount:1}),P2K_API_CLIENT:{jsonDetailed:async()=>{fixture.live++;return fixture.result}}};
 const HOME_NAME="Home",URL=class {constructor(e,b){this.href=e;this.searchParams={set(){}}}};
 const fetch=async()=>{fixture.archives++;return {ok:true,json:async()=>({snapshots:fixture.snapshots})}};
 const buildTeamDefinitions=()=>[],resolveTeams=()=>[],clamp=v=>v,pointTimestamp=p=>Date.parse(p.trackedAt)||0,omitUnchangedLineups=p=>p;
 const renderHistoryHost=(host,points)=>{host.points=points};
 ${code}
 ${hydrate}
 return {createContext,hydrateHost,hydrate};
 `)(fixture);
}
const makeHost=()=>({dataset:{p2kMatchHistory:"123"},isConnected:true,hidden:true});
const match={"@id":"https://api.chess.com/pub/match/123"};
const old={match,trackedAt:"2020-01-01T00:00:00Z"};
function logoFixture(source,fixture){
 const code=part(source,"  async function updateSelectedTeamLogo()","  function teamKeyForClub");
 return new Function("fixture",`
 const state={logoRequestToken:0,selectedTeamKey:"a",rawMatch:{},clubProfiles:new Map(),clubProfileRequests:new Map()};
 const selectedTeamLogo={hidden:true},console={warn(){}};
 const hideSelectedTeamLogo=()=>{selectedTeamLogo.hidden=true};
 const teamEntries=()=>[["a",{name:"Home"}],["b",{name:"Other"}]],teamName=t=>t.name,teamClubSlug=t=>t.name;
 const loadJSON=async()=>{fixture.calls++;return fixture.promise};
 ${code}
 return {updateSelectedTeamLogo,state,selectedTeamLogo};
 `)(fixture);
}
(async()=>{
 for(const path of historyPaths){
  const source=read(path);
  const x={archives:0,live:0,snapshots:[old],result:{data:match,cacheState:"MISS"}},app=historyFixture(source,x);
  const ctx=app.createContext("123",x.result),h=makeHost();
  await app.hydrateHost(h,ctx);assert.equal(x.live,0);assert.equal(x.archives,1);assert.equal(h.points.length,2);assert.equal(h.points[1].isLive,true);
  const h2=makeHost();await app.hydrateHost(h2,ctx);assert.equal(x.archives,1);assert.equal(h2.points[1].trackedAt,h.points[1].trackedAt);
  const stale=app.createContext("123",{data:match,cacheState:"STALE_IF_ERROR"}),h3=makeHost();await app.hydrateHost(h3,stale);assert.equal(h3.points.length,1);assert.equal(x.live,0);
  x.snapshots=[];await app.hydrateHost(makeHost());assert.equal(x.live,0);
  x.snapshots=[old];const h4=makeHost();await app.hydrateHost(h4);assert.equal(x.live,1);assert.equal(h4.points.length,2);
  const future={match,trackedAt:"2099-01-01T00:00:00Z"};x.snapshots=[future];ctx.archivePromise=null;const h5=makeHost();await app.hydrateHost(h5,ctx);assert.equal(h5.points.length,1);assert.equal(x.live,1);
  // A genuinely new analysis reloads archives and uses its own primary response.
  x.snapshots=[old];const newer=app.createContext("123",{data:match,cacheState:"REFRESH"});const h6=makeHost();await app.hydrateHost(h6,newer);assert.equal(h6.points.length,2);
 }
 for(const path of analyzerPaths){
  const source=read(path);assert(source.includes("const acquired = await window.P2K_API_CLIENT.jsonDetailed"));assert(source.includes("hydrate?.(resultsBox, state.historyContext)"));
  let finish;const x={calls:0,promise:new Promise(resolve=>{finish=resolve})},app=logoFixture(source,x);
  const a=app.updateSelectedTeamLogo(),b=app.updateSelectedTeamLogo();assert.equal(x.calls,1);finish({icon:"https://example.test/logo"});await Promise.all([a,b]);assert.equal(app.selectedTeamLogo.hidden,false);
  await app.updateSelectedTeamLogo();assert.equal(x.calls,1);
  // Failures are not cached for the rest of the page.
  app.state.selectedTeamKey="b";x.promise=Promise.reject(Error("temporary"));await app.updateSelectedTeamLogo();x.promise=Promise.resolve({icon:"https://example.test/other"});await app.updateSelectedTeamLogo();assert.equal(x.calls,3);
 }
 const protectedSource=read("assets/js/shared/upcoming-analysis-core.js"),embedded=part(protectedSource,"  async function analyzeEmbeddedSingleMatch(","  analyzeButton.addEventListener");
 assert(embedded.includes('cacheMode: "network-only"'));assert(!embedded.includes("await allowScreenUpdate()"));assert(embedded.includes("state.historyContext"));
 console.log("PASS P2K, Team France and TGP actual history and logo functions: no duplicate live requests, no empty-history acquisition, unchanged observation time, stale exclusion, newer archive, retryable logo failure; protected iframe invariants");
})().catch(error=>{console.error(error);process.exitCode=1;});
