/* Match Recruitment Assistant v2 — DB-first eligibility workflow. */
(async()=>{"use strict";
const signalReady=()=>window.P2K_RECRUIT_MATCH_CONTROLLER_SIGNAL_READY?.();
const signalError=error=>window.P2K_RECRUIT_MATCH_CONTROLLER_SIGNAL_ERROR?.(error instanceof Error?error:new Error(String(error||"Recruitment controller failed to initialize.")));
if(window.P2K_ADMIN_ACCESS_READY&&!(await window.P2K_ADMIN_ACCESS_READY)){signalError("Administrator access was not granted.");return;}
const C=window.P2K_RECRUITMENT_V2,$=id=>document.getElementById(id),esc=v=>String(v??"").replace(/&/g,"&amp;").replace(/</g,"&lt;").replace(/>/g,"&gt;").replace(/"/g,"&quot;");if(!C){signalError("Recruitment core did not initialize.");return;}
const n={form:$("p2kMatchForm"),input:$("p2kMatchReference"),load:$("p2kLoadButton"),settings:$("p2kSettingsPanel"),recruit:$("p2kRecruitmentForm"),teams:$("p2kTeamChoices"),selector:$("p2kTeamSelector"),scan:$("p2kScanButton"),status:$("p2kStatus"),text:$("p2kStatusText"),track:$("p2kProgressTrack"),bar:$("p2kProgressBar"),details:$("p2kProgressDetails"),funnel:$("p2kFunnel"),cancel:$("p2kCancelButton"),actions:$("p2kProcessingActions"),results:$("p2kResults"),online:$("p2kOnlineDays"),timeout:$("p2kTimeoutRate"),historyStatus:$("p2kRecruitmentHistoryStatus"),historyWrap:$("p2kRecruitmentHistoryTableWrap"),historyBody:$("p2kRecruitmentHistoryBody"),historyPagination:$("p2kRecruitmentHistoryPagination"),historyPage:$("p2kRecruitmentHistoryPage"),historyPrev:$("p2kRecruitmentHistoryPrev"),historyNext:$("p2kRecruitmentHistoryNext"),historyRetry:$("p2kRetryRecruitmentArchive"),recoveryDownload:$("p2kDownloadPendingRecruitment")};if(!n.form||!n.recruit){signalError("Recruitment controls are unavailable.");return;}
const state={match:null,id:null,key:null,controller:null,enrichmentController:null,scanToken:0,result:null,resultCsv:"",draw:null,sort:"rating",direction:-1,preferred:"",locked:false,autorun:false,historyPage:1,resultPage:1,pendingArchive:null,archiving:false,metrics:null};
/* Retained as secondary context only; hard eligibility never depends on recommendation ranking. */
function significantTarget(boardCount){return Math.max(1,Math.ceil(Number(boardCount||0)*.2))}
function recruitmentConfidence(rows){const checked=rows.length,verified=rows.filter(row=>row.decision!=="unverified").length,availabilityScore=checked?Math.round(100*verified/checked):100;return{availabilityScore,label:availabilityScore>=90?"high":availabilityScore>=70?"medium":"limited"}}
function ratingSourceLabel(source){return source==="browser_observed"?"browser-observed · pending server audit":source==="green_verified"?"Green verified":source==="live_verified"?"Live verified":String(source||"server_verified")}
function opponentRatingFloor(team){const ratings=(team?.players||[]).map(player=>Number(player?.rating)).filter(Number.isFinite),lowestOpponentRating=ratings.length?Math.min(...ratings):null;return lowestOpponentRating}
const entries=()=>Object.entries(state.match?.teams||{}).filter(([,v])=>v&&typeof v==="object"),teamName=(t,k)=>String(t?.name||t?.club?.name||k||"Team");
function slug(t){const raw=String(t?.["@id"]||t?.url||""),m=raw.match(/\/club\/([^/?#]+)/i)||raw.match(/\/pub\/club\/([^/?#]+)/i);return(m?.[1]||teamName(t,"").normalize("NFD").replace(/[\u0300-\u036f]/g,"").toLowerCase().replace(/[^a-z0-9]+/g,"-").replace(/^-|-$/g,"")).toLowerCase()}
const chosen=()=>entries().find(([k])=>k===state.key),opponent=()=>entries().find(([k])=>k!==state.key),userSet=p=>new Set((p||[]).map(x=>String(x?.username||"").trim().toLowerCase()).filter(Boolean));
function busy(v){n.load.disabled=v;n.scan.disabled=v;n.online.disabled=v;n.timeout.disabled=v;n.actions.style.display=v?"flex":"none"}
function status(message,type="working",pct=null){n.status.style.display="block";n.status.classList.toggle("p2k-error",type==="error");n.status.classList.toggle("p2k-success",type==="success");n.text.textContent=message;n.track.style.display=pct==null?"none":"block";n.bar.style.width=`${Math.max(0,Math.min(100,pct||0))}%`}
function progress(done,total,eligible,completionTimes,startedAt){const remaining=Math.max(0,total-done),pct=total?Math.round(done*100/total):100,now=performance.now(),m=state.metrics;let eta=m?.etaValue??null;if(!m||m.etaPaintAt==null||now-m.etaPaintAt>=2000||remaining===0){eta=C.smoothedEta(completionTimes,remaining,now-startedAt,eta);if(m){m.etaValue=eta;m.etaPaintAt=now}}n.details.hidden=false;n.details.textContent=`${done.toLocaleString()} / ${total.toLocaleString()} verified · ${remaining.toLocaleString()} remaining · ${eligible.toLocaleString()} eligible · ${pct}% · ETA ${eta==null?"calculating…":eta?`${eta}s`:"complete"}`;status("Checking eligibility from Green and live data…","working",55+pct*.4)}
function funnel(items){n.funnel.hidden=false;n.funnel.innerHTML=items.map((x,i)=>`${i?'<span aria-hidden="true">→</span> ':""}<strong>${Number(x[0]).toLocaleString()}</strong> ${esc(x[1])}`).join(" ")}
async function countedAcquisition(signal,mode,fn){
 const m=state.metrics,active=m&&signal&&(m.signal===signal||m.enrichmentSignal===signal)&&mode!=="cache-only";
 if(active)m.requested++;
 try{const result=await fn();if(active)m.succeeded++;return result}
 catch(e){if(active){if(e?.deferred===true||signal?.aborted)m.interrupted++;else m.failed++;}throw e}
}
function paintScanMetrics(m){
 if(!m||m!==state.metrics)return;
 n.details.hidden=false;
 n.details.textContent="Eligibility and optional game-load acquisition: "+m.requested+" live logical checks · "+m.succeeded+" successful · "+m.failed+" failed · "+m.interrupted+" deferred/cancelled. Does not count gateway-internal retries.";const e=m.enrichment;if(e)n.details.textContent+=" · Optional game-load enrichment: "+e.done+"/"+e.total+" settled · "+e.remaining+" remaining · "+e.cached+" browser cached · "+e.live+" acquired · "+e.failed+" failed"+(e.finished?(e.remaining?" · incomplete":" · complete"):"");
}
async function api(url,signal,cacheMode="network-only"){if(!window.P2K_API_CLIENT?.json)throw Error("The shared P2K API client is unavailable.");return countedAcquisition(signal,cacheMode,()=>window.P2K_API_CLIENT.json(url,{signal,attempts:window.P2K_SITE_CONFIG?.api?.defaultAttempts||3,cacheMode,trafficClass:"foreground"}))}
async function local(url,signal){const r=await fetch(url,{credentials:"same-origin",cache:"no-store",signal}),d=await r.json();if(!r.ok||d?.ok===false)throw Error(d?.error?.message||`HTTP ${r.status}`);return d}
async function localPost(url,body,signal){if(!window.P2K_TEAM_POINTS_CLIENT?.endpointRequest)throw Error("The secured Team Points client is unavailable.");if(signal?.aborted)throw new DOMException("The operation was cancelled.","AbortError");if(window.P2K_TEAM_POINTS_CLIENT.connect)await window.P2K_TEAM_POINTS_CLIENT.connect();return window.P2K_TEAM_POINTS_CLIENT.endpointRequest(url,{method:"POST",body,signal,requestKind:"recruitment-history",timeoutMs:30000})}
const historyDate=value=>{const d=new Date(value);return Number.isNaN(d.getTime())?"—":d.toLocaleString(undefined,{dateStyle:"medium",timeStyle:"short"})};
async function loadHistory(page=1){if(!n.historyStatus)return;try{const data=await local(`server/team-points/public/recruitment-history.php?action=list&page=${Math.max(1,page)}&per_page=10`),h=data.history||{},items=Array.isArray(h.items)?h.items:[];state.historyPage=Number(h.page)||1;n.historyStatus.textContent=items.length?`${Number(h.total||0).toLocaleString()} finished recruitment${Number(h.total||0)===1?"":"s"} stored.`:"No finished recruitment has been stored yet.";n.historyWrap.hidden=!items.length;n.historyPagination.hidden=Number(h.pages||1)<=1;n.historyPage.textContent=`Page ${state.historyPage} of ${Number(h.pages||1)}`;n.historyPrev.disabled=state.historyPage<=1;n.historyNext.disabled=state.historyPage>=Number(h.pages||1);n.historyBody.innerHTML=items.map(item=>`<tr><td>${esc(historyDate(item.created_at))}</td><td><strong>${esc(item.match_name||`Match ${item.match_id||""}`)}</strong><br><small>Match ${esc(item.match_id||"")}</small></td><td><a class="p2k-history-download" href="server/team-points/public/recruitment-history.php?action=download&id=${encodeURIComponent(item.id||"")}">Download CSV</a></td><td><button class="p2k-history-delete" type="button" data-history-delete="${esc(item.id||"")}" data-history-name="${esc(item.match_name||`Match ${item.match_id||""}`)}">Delete</button></td></tr>`).join("")}catch(e){n.historyStatus.textContent=`Unable to load recruitment history: ${e.message||e}`;n.historyWrap.hidden=true;n.historyPagination.hidden=true}}
async function archiveRecruitment(match,csv){return localPost("server/team-points/public/recruitment-history.php?action=archive",{match_id:Number(match.id)||0,match_name:String(match.name||`Match ${match.id||""}`),csv})}
const UI=window.P2K_RECRUIT_UI_HELPERS;
if(!UI)throw new Error("Recruitment pagination/recovery helpers did not load.");
function pendingArchive(value){state.pendingArchive=value;if(n.historyRetry)n.historyRetry.hidden=!value;if(n.recoveryDownload)n.recoveryDownload.hidden=!value}
function downloadCsv(csv,matchId){const blob=new Blob([csv],{type:"text/csv;charset=utf-8"}),url=URL.createObjectURL(blob),a=document.createElement("a");a.href=url;a.download="p2k-match-"+matchId+"-eligible.csv";a.click();setTimeout(()=>URL.revokeObjectURL(url),1000)}
async function restorePendingArchive(){
  try{const saved=await UI.pending.load();if(saved){pendingArchive(saved);if(n.historyStatus)n.historyStatus.textContent="An unarchived recruitment CSV was recovered. Retry archiving or download a local copy.";}}
  catch(error){console.warn("Recruitment browser recovery unavailable",error)}
}

async function retryPendingArchive(){
  const record=state.pendingArchive;
  if(!record||state.archiving||state.controller)return;
  state.archiving=true;
  if(n.historyRetry)n.historyRetry.disabled=true;
  try{
    await archiveRecruitment(record.match,record.csv);
    pendingArchive(null);
    try{await UI.pending.clear(record.id)}catch(e){console.warn("Could not clear archived CSV from browser recovery storage",e)}
    await loadHistory(1);
    status("Recruitment CSV successfully archived. The completed scan did not need to be rerun.","success",100);
  }catch(error){
    status(`The completed scan is still available, but its CSV could not be archived: ${error?.message||error}. You can retry without scanning again.`,"error",100);
  }finally{state.archiving=false;if(n.historyRetry)n.historyRetry.disabled=false}
}
function criteria(){const raw=state.match?.settings||{},cat=C.ratingCategory(raw.rules),max=Number(raw.max_rating),s={ratingCategory:cat,apiRules:cat==="daily_chess960"?"chess960":"chess",min:Number(raw.min_rating)||0,max:Number.isFinite(max)&&max>0?max:Infinity,onlineDays:Number(n.online.value),maxTimeout:Number(n.timeout.value)};if(!Number.isFinite(s.onlineDays)||s.onlineDays<=0||s.onlineDays>365)throw Error("Online within must be between 0.04 and 365 days.");if(!Number.isFinite(s.maxTimeout)||s.maxTimeout<0||s.maxTimeout>100)throw Error("Maximum timeout rate must be between 0 and 100%.");return s}
function renderTeams(){n.teams.innerHTML=entries().map(([k,t])=>`<label class="p2k-choice"><input name="p2kTeam" type="radio" value="${esc(k)}" ${k===state.key?"checked":""}><span><strong>${esc(teamName(t,k))}</strong><small>${(t.players||[]).length} registered</small></span></label>`).join("");n.teams.querySelectorAll("input").forEach(x=>x.onchange=()=>state.key=x.value);n.selector.hidden=state.locked}
function summary(){const s=criteria(),a=chosen(),b=opponent();n.results.innerHTML=`<div class="p2k-recruit-intro"><strong>${esc(state.match?.name||`Match ${state.id}`)}</strong><br>${esc(teamName(a?.[1],a?.[0]))} vs ${esc(teamName(b?.[1],b?.[0]))} · ${s.ratingCategory==="daily_chess960"?"Daily Chess960":"Standard Daily"} · rating ${s.min||"open"}–${Number.isFinite(s.max)?s.max:"open"} · ${esc(state.match?.status||"status unknown")}</div>`}
async function load(reference){if(state.controller)return;state.enrichmentController?.abort();state.enrichmentController=null;++state.scanToken;const ctl=new AbortController();state.controller=ctl;busy(true);status("Resolving match…","working",5);try{const id=C.parseMatchReference(reference,location.href),match=await api(`https://api.chess.com/pub/match/${encodeURIComponent(id)}`,ctl.signal);if(Object.keys(match?.teams||{}).length!==2)throw Error("The Chess.com response does not contain exactly two teams.");state.match=match;state.id=String(match.id||id);const configured=String(window.P2K_SITE_CONFIG?.clubSlug||"promote-to-king").toLowerCase();state.key=entries().find(([,t])=>slug(t)===(state.preferred||configured))?.[0]||entries()[0][0];if(state.locked&&slug(chosen()?.[1])!==state.preferred)throw Error("The requested P2K side is not in this match.");n.input.value=state.id;n.settings.hidden=false;renderTeams();summary();status("Match resolved. Configure the filters and start the scan.","success");if(state.autorun){state.autorun=false;await scan()}}catch(e){if(!ctl.signal.aborted){status(e.message||String(e),"error");n.results.innerHTML='<div class="p2k-warning">The match could not be resolved.</div>'}}finally{if(state.controller===ctl)state.controller=null;busy(false)}}
function flatten(data){const out=new Set;["weekly","monthly","all_time"].forEach(g=>(data?.[g]||[]).forEach(r=>{const k=String(r?.username||"").trim().toLowerCase();if(k)out.add(k)}));return out}
function rosterUnavailable(error){return ["not-found","forbidden"].includes(String(error?.category||""))||[403,404,410].includes(Number(error?.status))}
function playerOpponentMembership(data,opponentSlug){if(!Array.isArray(data?.clubs))return null;const target=String(opponentSlug||"").trim().toLowerCase();if(!target)return null;return data.clubs.some(club=>{const raw=typeof club==="string"?club:String(club?.["@id"]||club?.url||""),match=raw.match(/\/pub\/club\/([^/?#]+)/i)||raw.match(/\/club\/([^/?#]+)/i);if(!match?.[1])return false;let value=match[1];try{value=decodeURIComponent(value)}catch(_){}return value.toLowerCase()===target})}
async function fallbackOpponentMembership(pre,opponentSlug,signal){if(!window.P2K_API_CLIENT?.processPriority)throw Error("The shared parallel scheduler is unavailable.");const batch=await window.P2K_API_CLIENT.processPriority(pre.candidates,async row=>{const base=`https://api.chess.com/pub/player/${encodeURIComponent(row.username)}`;try{const clubs=await api(`${base}/clubs`,signal,"no-store"),membership=playerOpponentMembership(clubs,opponentSlug);return membership===null?{row,error:"Player club membership data was incomplete."}:{row,isOpponent:membership}}catch(error){if(signal.aborted||error?.deferred===true)throw error;return{row,error:window.P2K_API_CLIENT?.userMessage?.(error)||error.message||"Player club membership could not be verified."}}},{signal,getKey:r=>r.username_key,getPriority:r=>Number(r.rating)||0});if(signal.aborted)throw batch.failures?.[0]?.error||Error("The operation was cancelled.");if(batch.pending?.length)throw Error("Opponent membership verification is pending. No completed scan was archived; retry when acquisition is available.");const candidates=[],unverified=[];let excluded=0;for(const item of batch.partialValues||[]){if(item.error)unverified.push({...item.row,decision:"unverified",reason:`Opponent membership could not be verified: ${item.error}`,live:{error:item.error}});else if(item.isOpponent)excluded++;else candidates.push(item.row)}for(const failure of batch.failures||[]){const row=failure.item||{},message=window.P2K_API_CLIENT?.userMessage?.(failure.error)||failure.error?.message||"Player club membership could not be verified.";unverified.push({...row,decision:"unverified",reason:`Opponent membership could not be verified: ${message}`,live:{error:message}})}return{pre:{candidates,counts:{...pre.counts,opponent:Number(pre.counts?.opponent||0)+excluded}},unverified}}

// Use a cheap, definitive activity rejection before requesting expensive stats.
async function live(row,signal,criteria){const base=`https://api.chess.com/pub/player/${encodeURIComponent(row.username)}`;try{
 let profile,stats;
 if(criteria.onlineDays<=7){
  profile=await api(base,signal,"no-store");
  const last=Number(profile?.last_online),now=Date.now()/1000;
  if(Number.isFinite(last)&&last>0&&last<=now&&now-last>criteria.onlineDays*86400)return{last_online:last,activity_excluded:true,timeout_percent:null,current_match_load:null,current_match_load_error:"Not requested"};
  stats=await api(`${base}/stats`,signal,"no-store");
 }else [profile,stats]=await Promise.all([api(base,signal,"no-store"),api(`${base}/stats`,signal,"no-store")]);
 const record=stats?.chess_daily?.record||{};return{last_online:Number(profile?.last_online)||null,/* Canonical P2K recruitment timeout metric: Chess.com Daily record timeout_percent. */timeout_percent:Number.isFinite(Number(record.timeout_percent))?Number(record.timeout_percent):null,current_match_load:null,current_match_load_error:"Current match load is loading."}
 }catch(e){if(signal.aborted||e?.deferred===true)throw e;return{error:window.P2K_API_CLIENT?.userMessage?.(e)||e.message||"Current profile/statistics could not be verified; stale data was not accepted."}}}
function verifyLive(row,details,criteria){if(details.activity_excluded===true)return{...row,decision:"excluded",reason:"Last online is outside the configured window.",last_online_age_hours:Math.max(0,(Date.now()/1000-details.last_online)/3600),live:details};return C.verify(row,details,criteria)}
async function enrichLoads(rows,signal,token){
 if(!rows.length||!window.P2K_API_CLIENT?.processPriority)return;
 const metric=state.metrics,e=metric.enrichment={total:rows.length,done:0,cached:0,live:0,failed:0,remaining:rows.length,finished:false};
 let lastPaint=0;
 const active=()=>!signal.aborted&&token===state.scanToken&&metric===state.metrics;
 const paint=(force=false)=>{if(!active())return;if(force||performance.now()-lastPaint>=1000){lastPaint=performance.now();$("p2kResultSearch")?.dispatchEvent(new Event("input"));paintScanMetrics(metric)}};
 const settle=(row,games,source,error=null)=>{
   if(!active())return;
   const load=Array.isArray(games?.games)?games.games.length:null;
   row.live.current_match_load=load;
   row.live.current_match_load_error=load==null?(error?window.P2K_API_CLIENT?.userMessage?.(error)||error.message||"Current match load unavailable.":"Current match load unavailable."):source==="browser"?"Browser observation (within one hour)":"Live observation";
   if(load===null)e.failed++;else if(source==="browser")e.cached++;else e.live++;
   row.live.load_source=source;e.done++;e.remaining=Math.max(0,e.total-e.done);paint();
 };
 paint(true);
 try{
 const batch=await window.P2K_API_CLIENT.processPriority(rows,async row=>{
   const url=`https://api.chess.com/pub/player/${encodeURIComponent(row.username)}/games`;
   try{
     const cached=await window.P2K_API_CACHE?.get?.(url);
     if(cached&&C.freshStamp(Number(cached.fetchedAt)/1000,Date.now()/1000,3600)){
       try{const data=await api(url,signal,"cache-only");settle(row,data,"browser");return row}catch(error){if(signal.aborted||error?.deferred===true)throw error;}
     }
     if(window.P2K_API_CLIENT.jsonDetailed){
       const r=await countedAcquisition(signal,"network-only",async()=>{
         const result=await window.P2K_API_CLIENT.jsonDetailed(url,{signal,cacheMode:"network-only",trafficClass:"foreground"});
         if(result.cacheState==="STALE_IF_ERROR")throw Error("Current game load could not be refreshed.");
         return result;
       });
       settle(row,r.data,"live");
     }else settle(row,await api(url,signal,"no-store"),"live");
   }catch(error){if(signal.aborted||error?.deferred===true)throw error;settle(row,null,"live",error)}
   return row;
 },{signal,getKey:r=>r.username_key,getPriority:r=>Number(r.rating)||0});
 if(active())for(const item of batch.failures||[])settle(item.item,null,"live",item.error);
 }finally{if(active()){e.finished=true;paint(true)}}
}

const date=u=>u?new Date(u*1000).toLocaleString(undefined,{dateStyle:"medium",timeStyle:"short"}):"—";
function render(result){
  state.result=result;
  const eligible=result.rows.filter(r=>r.decision==="eligible");
  const unverified=result.rows.filter(r=>r.decision==="unverified");
  const confidence=recruitmentConfidence(result.rows),csvText=C.csv(eligible,result.match);
  state.resultCsv=csvText;state.resultPage=1;
  n.results.innerHTML=`<div class="p2k-result-cards"><div class="p2k-result-card"><div class="p2k-result-card-value">${result.pre.counts.total}</div><div class="p2k-result-card-label">Current members</div></div><div class="p2k-result-card"><div class="p2k-result-card-value">${result.pre.candidates.length}</div><div class="p2k-result-card-label">Live checked</div></div><div class="p2k-result-card p2k-good"><div class="p2k-result-card-value">${eligible.length}</div><div class="p2k-result-card-label">Eligible</div></div><div class="p2k-result-card ${unverified.length?"p2k-bad":""}"><div class="p2k-result-card-value">${unverified.length}</div><div class="p2k-result-card-label">Unverified</div></div></div>
  <div class="p2k-results-tools"><label>Search <input id="p2kResultSearch" type="search" placeholder="Username"></label><button class="p2k-main-button" id="p2kCsv" type="button">Export eligible CSV</button></div>
  <div class="p2k-partial-note">${unverified.length?`${unverified.length} candidate(s) could not be verified and were not classified as eligible.`:"Every pre-selected candidate was verified."} recommendation confidence: ${confidence.label} (${confidence.availabilityScore}%).</div>
  <div class="p2k-recruit-table-wrap"><table class="p2k-recruit-table"><thead><tr><th data-sort="username">Username</th><th data-sort="rating">Rating</th><th>Category</th><th data-sort="last_online_age_hours">Last online</th><th data-sort="timeout">Timeout</th><th data-sort="load" title="Number of current games from the player games endpoint, not only P2K team matches">Match load</th><th>Rating source</th></tr></thead><tbody id="p2kResultBody"></tbody></table></div>
  <nav class="p2k-history-pagination" id="p2kResultPagination" aria-label="Recruitment results pages"><button class="p2k-cancel-button" id="p2kResultFirst" type="button">First</button><button class="p2k-cancel-button" id="p2kResultPrev" type="button">Previous</button><span id="p2kResultPageStatus" aria-live="polite"></span><button class="p2k-cancel-button" id="p2kResultNext" type="button">Next</button><button class="p2k-cancel-button" id="p2kResultLast" type="button">Last</button></nav>`;
  const search=$("p2kResultSearch"),body=$("p2kResultBody"),pager=$("p2kResultPagination");
  const buttons={first:$("p2kResultFirst"),prev:$("p2kResultPrev"),next:$("p2kResultNext"),last:$("p2kResultLast")};
  const draw=()=>{
    const filtered=UI.filterSort(eligible,search.value,state.sort,state.direction);
    const view=UI.page(filtered,state.resultPage,UI.PAGE_SIZE);state.resultPage=view.page;
    body.innerHTML=view.items.map(r=>`<tr><td><a class="p2k-player-link" href="https://www.chess.com/member/${encodeURIComponent(r.username)}" target="_blank" rel="noopener">${esc(r.username)}</a> <button class="p2k-profile-inline" data-profile="${esc(r.username)}" type="button">Profile</button></td><td>${Math.round(r.rating)}</td><td>${result.match.ratingCategory==="daily_chess960"?"Daily Chess960":"Daily standard"}</td><td>${date(r.live.last_online)}<br><small>${r.last_online_age_hours.toFixed(1)} h ago</small></td><td>${r.live.timeout_percent.toFixed(1)}%</td><td title="${esc(r.live.current_match_load_error||"")}">${r.live.current_match_load??"—"}</td><td>${esc(ratingSourceLabel(r.rating_source))}<br><small>${esc(r.rating_updated_at||"unknown")}</small></td></tr>`).join("")||'<tr><td colspan="7">No eligible player matches this search.</td></tr>';
    $("p2kResultPageStatus").textContent=`Showing ${view.from}–${view.to} of ${view.total.toLocaleString()} · Page ${view.page} of ${view.pages} · Max 50 per page`;
    pager.hidden=view.pages<=1;
    buttons.first.disabled=buttons.prev.disabled=view.page<=1;
    buttons.next.disabled=buttons.last.disabled=view.page>=view.pages;
  };
  search.oninput=()=>{state.resultPage=1;draw()};
  n.results.querySelectorAll("th[data-sort]").forEach(th=>th.onclick=()=>{state.direction=state.sort===th.dataset.sort?-state.direction:-1;state.sort=th.dataset.sort;state.resultPage=1;draw()});
  buttons.first.onclick=()=>{state.resultPage=1;draw()};
  buttons.prev.onclick=()=>{state.resultPage--;draw()};
  buttons.next.onclick=()=>{state.resultPage++;draw()};
  buttons.last.onclick=()=>{state.resultPage=Number.MAX_SAFE_INTEGER;draw()};
  $("p2kCsv").onclick=()=>downloadCsv(C.csv(eligible,result.match),result.match.id);
  draw();
}
async function scan(){if(state.controller)return;state.enrichmentController?.abort();state.enrichmentController=null;const token=++state.scanToken,a=chosen(),b=opponent();if(!a||!b)return;const configured=String(window.P2K_SITE_CONFIG?.clubSlug||"promote-to-king").toLowerCase();if(slug(a[1])!==configured){status("The DB-first pool is available only for Promote to King.","error");return}let s;try{s=criteria()}catch(e){status(e.message,"error");return}const ctl=new AbortController();state.controller=ctl;state.metrics={signal:ctl.signal,enrichmentSignal:null,requested:0,succeeded:0,failed:0,interrupted:0};busy(true);n.details.hidden=true;n.funnel.hidden=true;try{status("Reading P2K candidate ratings…","working",15);const opponentSlug=slug(b[1]);if(!opponentSlug)throw Error("Opponent club identity is unavailable.");const pool=await local(`server/team-points/public/recruitment-pool.php?rules=${encodeURIComponent(s.apiRules)}&opponent=${encodeURIComponent(opponentSlug)}`,ctl.signal),registered=new Set([...userSet(a[1].players),...userSet(b[1].players)]),localPre=C.preselect(pool.rows,{min:s.min,max:s.max,registered,opponent:new Set,greenReuse:pool.green_reuse===true});funnel([[localPre.counts.total,"P2K members"],[pool.summary?.rated||0,"stored-rated"],[localPre.candidates.length,"locally eligible"]]);let pre=localPre,membershipUnverified=[];if(localPre.candidates.length){
const cachedExcluded=localPre.candidates.filter(r=>r.opponent_membership===true).length;
const cachedEligible=localPre.candidates.filter(r=>r.opponent_membership===false);
const unresolved=localPre.candidates.filter(r=>r.opponent_membership!==true&&r.opponent_membership!==false);
pre={candidates:cachedEligible,counts:{...localPre.counts,opponent:cachedExcluded}};
if(unresolved.length){
const remaining={candidates:unresolved,counts:{...localPre.counts,opponent:0}};
status("Checking unresolved opposing-club memberships…","working",30);
let verified;
try{
const members=await api(`https://api.chess.com/pub/club/${encodeURIComponent(opponentSlug)}/members`,ctl.signal,"no-store");
if(!members||!["weekly","monthly","all_time"].every(k=>Array.isArray(members[k]))){const incomplete=Error("Opponent roster incomplete.");incomplete.category="not-found";throw incomplete;}
verified=C.excludeOpponent(remaining,flatten(members));
}catch(e){
if(ctl.signal.aborted||e?.deferred===true)throw e;
if(!rosterUnavailable(e))throw Error("Opponent membership could not be verified from a current roster; no candidates were classified: "+(window.P2K_API_CLIENT?.userMessage?.(e)||e.message||e));
status("Opponent roster is private or unavailable; checking only uncached candidate memberships…","working",35);
const fallback=await fallbackOpponentMembership(remaining,opponentSlug,ctl.signal);verified=fallback.pre;membershipUnverified=fallback.unverified;
}
pre={candidates:[...cachedEligible,...verified.candidates],counts:{...localPre.counts,opponent:cachedExcluded+verified.counts.opponent}};
}
}funnel([[pre.counts.total,"P2K members"],[pool.summary?.rated||0,"stored-rated"],[localPre.candidates.length,"locally eligible"],[pre.candidates.length,"requiring eligibility assessment"]]);if(!window.P2K_API_CLIENT?.processPriority)throw Error("The shared parallel scheduler is unavailable.");const completionTimes=[],startedAt=performance.now();let done=0,found=0;progress(0,pre.candidates.length,0,completionTimes,startedAt);const batch=await window.P2K_API_CLIENT.processPriority(pre.candidates,async row=>{let v;
if(row.green_check){
 const base=`https://api.chess.com/pub/player/${encodeURIComponent(row.username)}`;
 try{v=await C.prepareGreenCandidate(row,s,()=>api(base,ctl.signal,"no-store"),()=>api(`${base}/stats`,ctl.signal,"no-store"))}
 catch(error){if(ctl.signal.aborted||error?.deferred===true)throw error;v=C.verify(row,{error:window.P2K_API_CLIENT?.userMessage?.(error)||error.message||"Live verification failed."},s)}
}else v=verifyLive(row,await live(row,ctl.signal,s),s);
done++;completionTimes.push(performance.now()-startedAt);if(v.decision==="eligible")found++;progress(done,pre.candidates.length,found,completionTimes,startedAt);return v},{signal:ctl.signal,getKey:r=>r.username_key,getPriority:r=>Number(r.rating)||0}),rows=[...membershipUnverified,...(batch.partialValues||[])];(batch.failures||[]).forEach(x=>rows.push(C.verify(x.item||{},{error:x.error?.message||"Live verification failed."},{onlineDays:s.onlineDays,maxTimeout:s.maxTimeout})));const match={id:state.id,name:String(state.match?.name||`Match ${state.id}`),ratingCategory:s.ratingCategory,min:s.min,max:s.max};render({pre,rows,match});funnel([[pre.counts.total,"P2K members"],[pool.summary?.rated||0,"stored-rated"],[pre.candidates.length,"hard-verified"],[rows.filter(r=>r.decision==="eligible").length,"eligible"],[rows.filter(r=>r.live?.activity_source==="green").length,"Green activity hits"],[rows.filter(r=>r.live?.stats_source==="green").length,"Green stats hits"],[rows.filter(r=>r.live?.load_source==="green").length,"Green game-load hits"]]);if(ctl.signal.aborted||batch.cancelled||batch.pending?.length){status("Recruitment incomplete: "+(batch.pending?.length||0)+" pending candidates. No completed CSV was archived. Restart the scan to verify remaining candidates.","working");return}let archiveError="";
const pending={id:String(Date.now())+"-"+Math.random().toString(16).slice(2),match,csv:state.resultCsv};
let staged=false,stageError="";
try{await UI.pending.save(pending);staged=true}catch(e){stageError=e.message||String(e);console.warn("Recruitment CSV could not be staged in browser storage",e)}
try{
  await archiveRecruitment(match,state.resultCsv);
  pendingArchive(null);
  if(staged)try{await UI.pending.clear(pending.id)}catch(e){console.warn("Failed to remove archived CSV from recovery storage",e)}
}catch(e){
  archiveError=e.message||String(e);
  pendingArchive(pending);
  if(stageError)archiveError+=". Browser recovery storage is unavailable ("+stageError+"); download the eligible CSV before leaving this page";
}if(!archiveError)await loadHistory(1);status(archiveError?`Scan complete, but the recruitment CSV could not be archived: ${archiveError}. Use “Retry archiving last completed CSV” below; no rescan is needed.`:`Scan complete: ${rows.filter(r=>r.decision==="eligible").length} eligible, ${rows.filter(r=>r.decision==="unverified").length} unverified. Recruitment CSV archived.`,archiveError?"error":"success",100);paintScanMetrics(state.metrics);const enrichmentRows=rows.filter(r=>r.decision==="eligible"&&r.live.current_match_load==null);if(enrichmentRows.length){const enrichmentCtl=new AbortController();state.enrichmentController=enrichmentCtl;state.metrics.enrichmentSignal=enrichmentCtl.signal;void enrichLoads(enrichmentRows,enrichmentCtl.signal,token).catch(error=>{if(!enrichmentCtl.signal.aborted)console.warn("P2K optional match-load enrichment failed",error)}).finally(()=>{if(state.enrichmentController===enrichmentCtl)state.enrichmentController=null})}}catch(e){status(ctl.signal.aborted?"Recruitment scan cancelled.":e.message||String(e),ctl.signal.aborted?"working":"error")}finally{if(state.controller===ctl)state.controller=null;busy(false)}}
n.results.addEventListener("click",event=>{const button=event.target.closest?.("[data-profile]");if(!button||!n.results.contains(button))return;const username=button.dataset.profile||"";if(window.parent!==window)window.parent.postMessage({type:"p2k-open-player-profile",username},location.origin);else window.open(`https://www.chess.com/member/${encodeURIComponent(username)}`,"_blank","noopener")});n.historyBody?.addEventListener("click",event=>{const button=event.target.closest?.("[data-history-delete]");if(!button||!n.historyBody.contains(button))return;const id=button.dataset.historyDelete||"",name=button.dataset.historyName||"this recruitment";if(!id||!window.confirm(`Delete the stored CSV for “${name}”? This cannot be undone.`))return;button.disabled=true;void localPost("server/team-points/public/recruitment-history.php?action=delete",{id}).then(()=>loadHistory(state.historyPage)).catch(e=>{n.historyStatus.textContent=`Unable to delete recruitment archive: ${e.message||e}`;button.disabled=false})});if(n.historyRetry)n.historyRetry.onclick=()=>void retryPendingArchive();if(n.recoveryDownload)n.recoveryDownload.onclick=()=>{if(state.pendingArchive)downloadCsv(state.pendingArchive.csv,state.pendingArchive.match.id)};if(n.historyPrev)n.historyPrev.onclick=()=>void loadHistory(Math.max(1,state.historyPage-1));if(n.historyNext)n.historyNext.onclick=()=>void loadHistory(state.historyPage+1);void loadHistory(1);void restorePendingArchive();n.form.onsubmit=e=>{e.preventDefault();void load(n.input.value)};n.recruit.onsubmit=e=>{e.preventDefault();void scan()};n.cancel.onclick=()=>state.controller?.abort();signalReady();const p=new URLSearchParams(location.search);state.preferred=String(p.get("team")||window.P2K_SITE_CONFIG?.clubSlug||"promote-to-king").toLowerCase();state.locked=/^(1|true|yes)$/i.test(p.get("lockTeam")||"");state.autorun=/^(1|true|yes)$/i.test(p.get("autorun")||"");const initial=p.get("match")||p.get("id");if(p.get("embedded")){document.body.classList.add("p2k-recruit-embedded");if(initial)document.body.classList.add("p2k-recruit-parameterized")}if(initial){n.input.value=initial;void load(initial)}
})();