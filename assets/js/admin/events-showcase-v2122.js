/* P2K v2.12.2 native Events Showcase administration. */
(() => {
"use strict";
if(window.__P2K_EVENTS_SHOWCASE_V2122__)return;
window.__P2K_EVENTS_SHOWCASE_V2122__=true;
const ROOT=new URL("../../../",document.currentScript?.src||location.href);
const v3 = new URLSearchParams(location.search).get("ui") === "v3";
const scope = v3 ? "&ui=v3" : "";
const previewScope = v3 ? "?ui=v3" : "";
const API=new URL("server/events-showcase/public/api.php",ROOT).href;
const ADMIN_API=new URL("server/events-showcase/public/admin-api.php",ROOT).href;
const EMBED=new URL("server/events-showcase/public/embed.php",ROOT).href+previewScope;
const CARD_EMBED=new URL("server/events-showcase/public/embed-card.php",ROOT).href+previewScope;
const CORE_SCRIPTS=["assets/js/shared/recruitment-lineup-core.js","assets/js/shared/events-showcase-core.js?v=p2k-2.15.10-timezones-1"];
const SEARCH_PAGE_SIZE=10;
// Arena storage remains compatible with legacy Luxembourg wall fields; the browser edits an instant.
const ARENA_STORAGE_TIMEZONE="Europe/Luxembourg";
const ARENA_VIEWER_TIMEZONE=Intl.DateTimeFormat().resolvedOptions().timeZone||"browser local time";
let arenaEditorOriginalInstant="";
function arenaLocalFields(instant){
 const d=instant instanceof Date?instant:new Date(instant),pad=n=>String(n).padStart(2,"0");
 if(!Number.isFinite(d.getTime()))return null;
 return {date:`${d.getFullYear()}-${pad(d.getMonth()+1)}-${pad(d.getDate())}`,time:`${pad(d.getHours())}:${pad(d.getMinutes())}`};
}
function arenaStorageFields(instant){
 const d=instant instanceof Date?instant:new Date(instant);
 if(!Number.isFinite(d.getTime()))return null;
 const p=Object.fromEntries(new Intl.DateTimeFormat("en-GB",{timeZone:ARENA_STORAGE_TIMEZONE,year:"numeric",month:"2-digit",day:"2-digit",hour:"2-digit",minute:"2-digit",hourCycle:"h23"}).formatToParts(d).map(x=>[x.type,x.value]));
 return {date:`${p.year}-${p.month}-${p.day}`,time:`${p.hour}:${p.minute}`};
}
// Match candidate offsets around the EVENT, rather than applying today's DST offset.
// This also finds both instants when an autumn clock change repeats a wall time.
function arenaLocalCandidates(date,time){
 if(!/^\d{4}-\d{2}-\d{2}$/.test(date)||!/^\d{2}:\d{2}$/.test(time))return [];
 const [y,m,d]=date.split("-").map(Number),[hh,mm]=time.split(":").map(Number);
 if(y<100||m<1||m>12||d<1||d>31||hh>23||mm>59)return [];
 const probe=new Date(y,m-1,d,hh,mm,0,0),fields=arenaLocalFields(probe);
 if(!fields||fields.date!==date||fields.time!==time)return [];
 const offsets=new Set([-86400000,0,86400000].map(delta=>new Date(probe.getTime()+delta).getTimezoneOffset()));
 const nominal=Date.UTC(y,m-1,d,hh,mm),found=[];
 for(const offset of offsets){const ms=nominal+offset*60000,actual=arenaLocalFields(new Date(ms));if(actual?.date===date&&actual.time===time&&!found.includes(ms))found.push(ms);}
 return found.sort((a,b)=>a-b);
}
// The offset is taken at the actual event instant, including DST transitions.
function arenaUtcOffset(instant){
 const mins=-new Date(instant).getTimezoneOffset();
 if(!Number.isFinite(mins))return "UTC";
 const abs=Math.abs(mins),pad=n=>String(n).padStart(2,"0");
 return "UTC"+(mins>=0?"+":"-")+pad(Math.floor(abs/60))+":"+pad(abs%60);
}
function arenaLocalCaption(instant){
 const stamp=new Date(instant);
 if(!Number.isFinite(stamp.getTime()))return ARENA_VIEWER_TIMEZONE;
 const abbrev=new Intl.DateTimeFormat("en-GB",{timeZoneName:"short"}).formatToParts(stamp).find(p=>p.type==="timeZoneName")?.value||"";
 return `${ARENA_VIEWER_TIMEZONE}${abbrev?` (${abbrev})`:""}`;
}

const EMPTY_ARENA=()=>({active:false,name:"",link:"",date:"",time:"",timeControl:"",duration:"",durationMinutes:null,startAt:""});
let priorityDetails=new Map(),sortMode="priority",discovery={revision:0,organizers:[],scan:null},scanBusy=false,scanCancelRequested=false;
let catalog=[],config={revision:0,items:[],arenas:[]},saving=false,queuedConfig=null,catalogLoadedAt=0,searchPage=0,arenaModalIndex=null,initialized=false,initializePromise=null,previewRefreshTimer=0,catalogPromise=null;
const $=(s,r=document)=>r?.querySelector(s), $$=(s,r=document)=>[...(r?.querySelectorAll(s)||[])];
const esc=v=>String(v??"").replace(/[&<>"']/g,c=>({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#039;"}[c]));
function loadScript(path){return new Promise((resolve,reject)=>{const abs=new URL(path,ROOT).href;const found=[...document.scripts].find(s=>s.src===abs);if(found){if(found.dataset.p2kLoaded==="1"||found.readyState==="complete")resolve();else{found.addEventListener("load",resolve,{once:true});found.addEventListener("error",reject,{once:true});}return;}const s=document.createElement("script");s.src=abs;s.defer=true;s.onload=()=>{s.dataset.p2kLoaded="1";resolve();};s.onerror=reject;document.head.appendChild(s);});}
async function ensureCore(){for(const path of CORE_SCRIPTS)await loadScript(path);if(!window.P2K_EVENTS_SHOWCASE_CORE)throw new Error("Events Showcase browser core did not initialize.");return window.P2K_EVENTS_SHOWCASE_CORE;}
function installStyle(){if($("#p2kEventsShowcaseStyle"))return;const n=document.createElement("style");n.id="p2kEventsShowcaseStyle";n.textContent=`
#p2kEventsShowcaseEditor{width:100%;max-width:none;padding:0;border:1px solid rgba(246,183,60,.28);border-radius:14px;background:#171513;color:#eee;box-shadow:none}.es-shell{display:grid;grid-template-rows:auto minmax(0,1fr)}.es-head{display:flex;align-items:flex-start;justify-content:space-between;gap:16px;padding:15px 18px;border-bottom:1px solid rgba(255,255,255,.09);background:#1d1a17}.es-head h2{margin:0;color:#f6b73c;font-size:22px}.es-head p{margin:4px 0 0;color:#aaa198;font-size:12px}.es-body{padding:16px}.es-feedback{min-height:20px;margin:0 0 10px;color:#aaa198;font-size:12px}.es-feedback.success{color:#a9e7c5}.es-feedback.warning{color:#f2d49b}.es-feedback.error{color:#f2abab}.es-card{margin:0 0 14px;padding:14px;border:1px solid rgba(255,255,255,.09);border-radius:11px;background:rgba(255,255,255,.025)}.es-card-head{display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:10px}.es-card-head h3,.es-layout-block h4{margin:0;color:#f0e4cf}.es-tools{display:flex;gap:8px;align-items:center}.es-search{width:100%;min-height:38px;padding:8px 10px;border:1px solid rgba(255,255,255,.12);border-radius:8px;background:#111;color:#eee}.es-row{display:grid;align-items:center;gap:9px;padding:9px 0;border-top:1px solid rgba(255,255,255,.07)}.es-row:first-child{border-top:0}.es-arena-row{grid-template-columns:minmax(0,1fr) auto auto}.es-match-row{grid-template-columns:24px 26px minmax(0,1fr) auto auto auto}.es-search-row{grid-template-columns:minmax(0,1fr) auto}.es-title{display:flex;gap:7px;align-items:center;min-width:0}.es-title strong,.es-title a{color:#f0e4cf;font-weight:800}.es-title a{color:#ffd078;text-decoration:none}.es-meta{margin-top:3px;color:#8f9aa4;font-size:11px}.es-badge{display:inline-flex;padding:3px 7px;border:1px solid rgba(79,168,91,.35);border-radius:999px;color:#91e09a;font-size:9px;font-weight:900;text-transform:uppercase}.es-badge.league{border-color:rgba(246,183,60,.35);color:#ffd078}.es-badge.unavailable{border-color:rgba(225,104,104,.4);color:#f2abab}.es-enabled,.es-priority{display:flex;gap:5px;align-items:center;white-space:nowrap;font-size:12px}.es-priority{color:#f2abab}.es-priority input{accent-color:#dc5e5e}.es-actions{display:flex;gap:5px}.es-small{min-height:30px;padding:5px 8px;border:1px solid rgba(255,255,255,.16);border-radius:7px;background:rgba(255,255,255,.05);color:#eee;font-weight:800;cursor:pointer}.es-remove{border-color:rgba(225,104,104,.4);color:#f2abab}.es-drag{cursor:grab;color:#8f9aa4;letter-spacing:-3px}.es-order{color:#8f9aa4;font-weight:800}.es-empty{padding:15px;border:1px dashed rgba(255,255,255,.11);border-radius:8px;color:#aaa198;text-align:center;font-size:11px}.es-pager{display:flex;justify-content:flex-end;align-items:center;gap:8px;margin-top:8px;color:#aaa198;font-size:11px}.es-layouts{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}.es-layout-block{min-width:0;padding:12px;border:1px solid rgba(255,255,255,.08);border-radius:9px;background:rgba(0,0,0,.08)}.es-layout-block h4{font-size:14px}.es-integration-grid{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:8px;margin:8px 0}.es-integration-grid input,.es-integration-grid textarea,.es-arena-fields input,.es-arena-fields select{width:100%;padding:8px 10px;border:1px solid rgba(255,255,255,.12);border-radius:8px;background:#111;color:#eee}.es-integration-grid textarea{min-height:62px;resize:vertical}.es-preview-actions{display:flex;align-items:center;justify-content:space-between;gap:8px;margin:8px 0}.es-preview-note{color:#8f9aa4;font-size:11px}.es-preview{width:100%;border:1px solid rgba(255,255,255,.1);border-radius:9px;background:transparent}.es-preview[hidden]{display:none}.es-arena-editor{width:min(720px,calc(100vw - 28px));max-width:none;padding:0;border:1px solid rgba(246,183,60,.28);border-radius:12px;background:#211e1b;color:#eee}.es-arena-editor::backdrop{background:rgba(0,0,0,.68)}.es-arena-form{padding:16px}.es-arena-modal-head{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:13px}.es-arena-modal-head h3{margin:0}.es-arena-fields{display:grid;grid-template-columns:1fr 1fr;gap:10px}.es-arena-field{display:grid;gap:4px}.es-arena-field.wide{grid-column:1/-1}.es-arena-field label{color:#aaa198;font-size:10px;font-weight:900;text-transform:uppercase}.es-arena-error{min-height:20px;margin-top:8px;color:#f2abab;font-size:12px}.es-arena-modal-actions{display:flex;justify-content:flex-end;gap:8px;margin-top:8px}@media(max-width:900px){.es-layouts{grid-template-columns:1fr}}@media(max-width:700px){.es-match-row{grid-template-columns:20px 24px minmax(0,1fr)}.es-match-row>.es-enabled,.es-match-row>.es-priority,.es-match-row>.es-actions{grid-column:3}.es-arena-row{grid-template-columns:minmax(0,1fr) auto}.es-arena-row>.es-actions{grid-column:1/-1;justify-content:flex-end}.es-integration-grid{grid-template-columns:1fr}}@media(max-width:480px){.es-arena-fields{grid-template-columns:1fr}.es-arena-field.wide{grid-column:auto}.es-body{padding:10px}}

.es-discovery-fields{display:grid;grid-template-columns:130px minmax(0,1fr) auto;gap:8px;align-items:center;margin:10px 0}.es-discovery-fields input{width:100%;min-width:0;background:#111;border:1px solid rgba(255,255,255,.15);border-radius:8px;color:#eee;padding:8px}.es-discovery-tools{display:flex;gap:8px;align-items:center;flex-wrap:wrap}.es-discovery-row{display:grid;grid-template-columns:minmax(0,1fr) auto auto;align-items:center;gap:8px;padding:8px 0;border-top:1px solid rgba(255,255,255,.08)}.es-discovery-row small{color:#a8a099}.es-discovery-result{display:grid;grid-template-columns:minmax(0,1fr) auto;align-items:center;gap:10px;padding:9px 0;border-top:1px solid rgba(255,255,255,.08)}.es-discovery-result strong{display:block}.es-discovery-result small{color:#aaa198}.es-meta.needs-critical{color:#ffb6ac}.es-meta.needs-positive{color:#ffd078}.es-meta.needs-unknown{color:#aaa198}.es-scan-status{font-size:12px;color:#aaa198;padding:8px 0}.es-sort{min-height:35px;padding:6px 9px;border:1px solid rgba(255,255,255,.13);border-radius:8px;background:#111;color:#eee}@media(max-width:650px){.es-discovery-fields{grid-template-columns:1fr 1fr}.es-discovery-fields button{grid-column:1/-1}.es-discovery-row{grid-template-columns:minmax(0,1fr) auto}.es-discovery-row .es-small{grid-column:2}}
`;document.head.appendChild(n);}
function cardMarkup(){return`<header class="dashboard-admin-shell-card-head"><div><span class="dashboard-admin-shell-eyebrow">Competition display</span><h3>Events showcase</h3></div><span class="dashboard-admin-shell-status is-loading" data-es-card-status>Loading</span></header><p>Configure the arenas and priority daily matches displayed on the club page.</p><div class="dashboard-admin-shell-metrics"><div class="dashboard-admin-shell-metric"><span>Arenas</span><strong data-es-arena-metric>—</strong><small>configured · enabled</small></div><div class="dashboard-admin-shell-metric"><span>Daily matches</span><strong data-es-match-metric>—</strong><small>curated · enabled</small></div></div><div class="dashboard-admin-shell-meta"><span><b>Public view</b><em>2 arenas · 4 daily matches max</em></span><span><b>Source</b><em>P2K match data + 4 live registrations</em></span></div><footer class="dashboard-admin-shell-actions"><button class="dashboard-button" type="button" data-es-open>Manage showcase</button></footer>`;}
function installCard(){const grid=$("[data-admin-shell-panel=\"competitions\"] .dashboard-admin-shell-grid");if(!grid)return false;let card=$("[data-v2122-events-showcase]",grid);if(!card){card=document.createElement("article");card.className="dashboard-admin-shell-card";card.dataset.v2122EventsShowcase="1";card.innerHTML=cardMarkup();const daily=$("[data-admin-shell-card=\"daily\"]",grid);daily?.after(card);if(!daily)grid.prepend(card);card.addEventListener("click",e=>{if(e.target.closest("a,button")&&!e.target.closest("[data-es-open]"))return;openEditor();});card.querySelector("[data-es-open]").addEventListener("click",openEditor);}void refreshCard();return true;}
async function publicState(){const r=await fetch(`${API}?action=state${scope}`,{credentials:"same-origin",cache:"no-store"});const p=await r.json().catch(()=>({}));if(!r.ok||p?.ok===false)throw new Error(p?.error?.message||`HTTP ${r.status}`);return p;}
async function refreshCard(){const card=$("[data-v2122-events-showcase]");if(!card)return;try{const s=await publicState(),arenas=Array.isArray(s.arenas)?s.arenas:[],items=Array.isArray(s.items)?s.items:[];card.querySelector("[data-es-arena-metric]").textContent=`${arenas.length} · ${arenas.filter(a=>a.active===true).length} enabled`;card.querySelector("[data-es-match-metric]").textContent=`${items.length} · ${items.filter(i=>i.enabled!==false).length} enabled`;const st=card.querySelector("[data-es-card-status]");st.textContent="Ready";st.className="dashboard-admin-shell-status is-good";}catch(e){const st=card.querySelector("[data-es-card-status]");if(st){st.textContent="Unavailable";st.className="dashboard-admin-shell-status is-bad";}}}
function ensureEditor(){let d=$("#p2kEventsShowcaseEditor");if(d)return d;d=document.createElement("div");d.id="p2kEventsShowcaseEditor";d.hidden=true;d.innerHTML=`<div class="es-shell"><header class="es-head"><div><h2>Events showcase</h2><p>Multi-club arenas and curated Daily matches shown on the club page.</p></div><button type="button" class="es-small" data-es-close aria-label="Close">×</button></header><div class="es-body"><div class="es-feedback" data-es-feedback></div><section class="es-card"><div class="es-card-head"><h3>Upcoming arena discovery</h3><span class="es-meta">Admin-only · manually triggered · 7-day horizon</span></div><h4>Monitored organizing clubs</h4><div data-es-organizer-list></div><div class="es-discovery-fields"><input data-es-club-id inputmode="numeric" placeholder="Chess.com club ID"><input data-es-club-name placeholder="Organizer name"><button type="button" class="es-small" data-es-club-add>Add organizer</button></div><div class="es-discovery-tools"><button type="button" class="dashboard-button" data-es-scan>Scan upcoming arenas</button><button type="button" class="es-small" data-es-scan-cancel hidden>Cancel scan</button><span class="es-meta">Max 20 pages · 1 page/second</span></div><div class="es-scan-status" data-es-scan-status>No scan yet.</div><div data-es-scan-results></div></section><section class="es-card"><div class="es-card-head"><h3>Multi-club arenas</h3><button class="dashboard-button" type="button" data-es-add-arena>Add arena</button></div><div data-es-arena-list></div></section><section class="es-card"><div class="es-card-head"><h3>Configured priority matches</h3><span class="es-meta" data-es-selected-count>0 configured</span></div><div data-es-selected></div></section><section class="es-card"><div class="es-card-head"><h3>Find a current registered match</h3><div class="es-tools"><label class="es-meta" for="esMatchSort">Sort:</label><select id="esMatchSort" class="es-sort" data-es-sort><option value="priority">Recruitment priority</option><option value="date">Start date</option></select><span class="es-meta" data-es-catalog-age>Not loaded</span><button class="dashboard-button" type="button" data-es-refresh>Refresh matches</button></div></div><input class="es-search" type="search" data-es-search placeholder="Search match name, opponent, ID or league…"><div class="es-meta" data-es-search-count></div><div data-es-search-results></div><div class="es-pager" data-es-search-pager hidden></div></section><section class="es-card"><div class="es-card-head"><h3>Widget integration</h3></div><div class="es-layouts"><div class="es-layout-block"><h4>Line layout</h4><p class="es-meta">Compact line presentation · default iframe height 280px.</p><label class="es-meta">Widget URL</label><div class="es-integration-grid"><input data-es-widget-url readonly><button class="dashboard-button" type="button" data-es-copy-url>Copy URL</button></div><label class="es-meta">Iframe HTML</label><div class="es-integration-grid"><textarea data-es-iframe-html readonly></textarea><button class="dashboard-button" type="button" data-es-copy-iframe>Copy iframe</button></div><div class="es-preview-actions"><span class="es-preview-note">Preview loads on demand to keep the admin page responsive.</span><button class="dashboard-button" type="button" data-es-load-preview>Load preview</button></div><iframe class="es-preview" data-es-preview title="Events showcase line preview" loading="lazy" hidden></iframe></div><div class="es-layout-block"><h4>Card layout</h4><p class="es-meta">POC v18 r4 card presentation · default iframe height 480px.</p><label class="es-meta">Widget URL</label><div class="es-integration-grid"><input data-es-card-widget-url readonly><button class="dashboard-button" type="button" data-es-copy-card-url>Copy URL</button></div><label class="es-meta">Iframe HTML</label><div class="es-integration-grid"><textarea data-es-card-iframe-html readonly></textarea><button class="dashboard-button" type="button" data-es-copy-card-iframe>Copy iframe</button></div><div class="es-preview-actions"><span class="es-preview-note">Preview loads on demand to keep the admin page responsive.</span><button class="dashboard-button" type="button" data-es-load-card-preview>Load preview</button></div><iframe class="es-preview" data-es-card-preview title="Events showcase card preview" loading="lazy" hidden></iframe></div></div></section></div></div><dialog class="es-arena-editor" data-es-arena-modal><form class="es-arena-form" data-es-arena-form><div class="es-arena-modal-head"><h3 data-es-arena-title>Add arena</h3><button class="es-small" type="button" data-es-arena-close>×</button></div><div class="es-arena-fields"><div class="es-arena-field wide"><label>Name</label><input data-es-arena-name autocomplete="off"></div><div class="es-arena-field wide"><label>Link</label><input data-es-arena-link type="url" autocomplete="off"></div><div class="es-arena-field"><label>Date (your local time)</label><input data-es-arena-date type="date"></div><div class="es-arena-field"><label>Start time (your local time)</label><input data-es-arena-time type="time"></div><div class="es-arena-field wide es-meta" data-es-arena-zone></div><div class="es-arena-field wide" data-es-arena-dst-group hidden><label>Time occurs twice due to daylight saving: choose the intended occurrence</label><select data-es-arena-dst><option value="">Choose timezone offset…</option></select></div><div class="es-arena-field"><label>Time control</label><input data-es-arena-tc autocomplete="off" placeholder="3+2"></div><div class="es-arena-field"><label>Duration</label><input data-es-arena-duration autocomplete="off" placeholder="2h or 90m"></div></div><div class="es-arena-error" data-es-arena-error></div><div class="es-arena-modal-actions"><button class="es-small" type="button" data-es-arena-cancel>Cancel</button><button class="dashboard-button" type="submit">Save arena</button></div></form></dialog>`;document.body.appendChild(d);bindEditor(d);return d;}
function editor(){return ensureEditor();}
function q(s){return $(s,editor());}
function feedback(message,type=""){const n=q("[data-es-feedback]");if(n){n.textContent=message||"";n.className=`es-feedback${type?` ${type}`:""}`;}}
function normalizedArenas(arenas){return(Array.isArray(arenas)?arenas:[]).map(raw=>{const a=raw&&typeof raw==="object"?raw:{};return{active:a.active===true,name:String(a.name||""),link:String(a.link||""),date:String(a.date||""),time:String(a.time||""),timeControl:String(a.timeControl||""),duration:String(a.duration||""),durationMinutes:Number.isFinite(Number(a.durationMinutes))?Number(a.durationMinutes):null,startAt:String(a.startAt||"")};}).sort((a,b)=>{const at=Date.parse(a.startAt||""),bt=Date.parse(b.startAt||"");if(Number.isFinite(at)&&Number.isFinite(bt))return at-bt;if(Number.isFinite(at))return-1;if(Number.isFinite(bt))return 1;return 0;});}
const matchById=id=>catalog.find(m=>String(m.matchId)===String(id))||null;
function badge(match){const api=window.P2K_EVENTS_SHOWCASE_CORE;return match?.category==="league"?`<span class="es-badge league">${api.escapeHTML((match.leagueAcronyms||[]).join(", ")||"League")}</span>`:`<span class="es-badge">Friendly</span>`;}
function formatArenaStart(a){const stamp=Date.parse(a?.startAt||"");if(!Number.isFinite(stamp))return "Start unavailable";return new Intl.DateTimeFormat("en-GB",{year:"numeric",month:"short",day:"numeric",hour:"2-digit",minute:"2-digit",hourCycle:"h23",timeZoneName:"short"}).format(new Date(stamp));}
function renderArenas(){const api=window.P2K_EVENTS_SHOWCASE_CORE,arenas=normalizedArenas(config.arenas),host=q("[data-es-arena-list]");host.innerHTML=arenas.map((a,i)=>`<article class="es-row es-arena-row${a.active?"":" is-disabled"}"><div><div class="es-title"><a href="${api.escapeHTML(a.link)}" target="_blank" rel="noopener">${api.escapeHTML(a.name||"Unnamed arena")}</a></div><div class="es-meta">${api.escapeHTML(formatArenaStart(a))}${a.duration?` · ${api.escapeHTML(a.duration)}`:""}${a.timeControl?` · ${api.escapeHTML(a.timeControl)}`:""}</div></div><label class="es-enabled"><input type="checkbox" data-es-arena-enabled="${i}" ${a.active?"checked":""}> Enabled</label><div class="es-actions"><button class="es-small" type="button" data-es-arena-edit="${i}">Edit</button><button class="es-small es-remove" type="button" data-es-arena-remove="${i}">Remove</button></div></article>`).join("")||'<div class="es-empty">No arena configured.</div>';$$('[data-es-arena-enabled]',host).forEach(n=>n.onchange=()=>setArenaEnabled(Number(n.dataset.esArenaEnabled),n.checked));$$('[data-es-arena-edit]',host).forEach(n=>n.onclick=()=>openArenaModal(Number(n.dataset.esArenaEdit)));$$('[data-es-arena-remove]',host).forEach(n=>n.onclick=()=>removeArena(Number(n.dataset.esArenaRemove)));}
function renderSelected(){const api=window.P2K_EVENTS_SHOWCASE_CORE,host=q("[data-es-selected]");q("[data-es-selected-count]").textContent=`${config.items.length} configured`;host.innerHTML=config.items.map((item,index)=>{const match=matchById(item.matchId),unavailable=!match||match.joinable===false,status=!match?'<span class="es-badge unavailable">Unavailable</span>':match.joinable===false?`${badge(match)} <span class="es-badge unavailable">Not joinable</span>`:badge(match),display=match?.name||`Match #${item.matchId}`;return`<article class="es-row es-match-row${unavailable?" is-unavailable":""}" draggable="true" data-es-match-index="${index}"><div class="es-drag">⋮⋮</div><div class="es-order">${index+1}</div><div><div class="es-title">${status}<strong>${api.escapeHTML(display)}</strong></div><div class="es-meta">#${api.escapeHTML(item.matchId)}${match?` · ${api.escapeHTML(api.formatStart(match.startTime))}`:""}</div></div><label class="es-enabled"><input type="checkbox" data-es-enabled="${api.escapeHTML(item.matchId)}" ${item.enabled!==false?"checked":""}> Enabled</label><label class="es-priority"><input type="checkbox" data-es-priority="${api.escapeHTML(item.matchId)}" ${item.urgent===true?"checked":""}> Priority</label><div class="es-actions"><button class="es-small" type="button" data-es-up="${item.matchId}" ${index===0?"disabled":""}>↑</button><button class="es-small" type="button" data-es-down="${item.matchId}" ${index===config.items.length-1?"disabled":""}>↓</button><button class="es-small es-remove" type="button" data-es-remove="${item.matchId}">Remove</button></div></article>`;}).join("")||'<div class="es-empty">No priority match configured.</div>';$$('[data-es-enabled]',host).forEach(n=>n.onchange=()=>mutate(items=>{const r=items.find(i=>i.matchId===n.dataset.esEnabled);if(r)r.enabled=n.checked;}));$$('[data-es-priority]',host).forEach(n=>n.onchange=()=>mutate(items=>{const r=items.find(i=>i.matchId===n.dataset.esPriority);if(r)r.urgent=n.checked;}));$$('[data-es-up]',host).forEach(n=>n.onclick=()=>move(n.dataset.esUp,-1));$$('[data-es-down]',host).forEach(n=>n.onclick=()=>move(n.dataset.esDown,1));$$('[data-es-remove]',host).forEach(n=>n.onclick=()=>mutate(items=>{const i=items.findIndex(x=>x.matchId===n.dataset.esRemove);if(i>=0)items.splice(i,1);}));bindDrag(host);}
function recruitmentPriority(match){
  const d=priorityDetails.get(String(match.matchId));
  if(!d?.verified)return {verified:false,priority:false,score:-1,label:"Recruitment unverified",detail:"Green recruitment data unavailable"};
  const min=Math.max(0,Number(d.minRating)||0),max=Number(d.maxRating)||0;
  const filter=list=>(Array.isArray(list)?list:[]).map(Number).filter(n=>Number.isFinite(n)&&n>=min&&(!max||n<=max)).sort((a,b)=>b-a);
  const ours=filter(d.oursRatings),other=filter(d.opponentRatings);
  const minimum=Math.max(0,Number(d.minimumPlayers)||0),maximum=Number(d.maximumPlayers)>0?Number(d.maximumPlayers):Infinity;
  const target=Math.min(maximum,Math.max(minimum,other.length));
  const deficit=Math.max(0,target-ours.length),below=ours.length<minimum;
  const league=match.category==="league"||match.isLeague===true;
  let strengthen=false;
  const lineup=window.P2K_RECRUITMENT_LINEUP_CORE;
  if(deficit===0&&ours.length<maximum&&other.length>0&&lineup?.compareRecruitmentLineupsCheap){
    try{
      const current=lineup.compareRecruitmentLineupsCheap(ours,other,maximum);
      const candidate=Math.max(min,Math.min(max||Infinity,2000));
      const improved=lineup.compareRecruitmentLineupsCheap([...ours,candidate].sort((a,b)=>b-a),other,maximum);
      const targetShare=league?0.55:0.50;
      strengthen=Number.isFinite(current.expectedScoreShare)&&Number.isFinite(improved.expectedScoreShare)
        &&current.expectedScoreShare<targetShare-.002&&improved.expectedScoreShare-current.expectedScoreShare>.005;
    }catch(error){console.warn("Showcase admin priority comparison unavailable",error);}
  }
  const hours=Math.max(0,(Number(match.startTime)*1000-Date.now())/3600000);
  const priority=d.locked!==true&&(deficit>0||strengthen);
  const score=deficit*15+(league?70:0)+(hours<48?80:0)+(below?100:0)+(strengthen?20:0);
  return {verified:true,priority,score,deficit,below,strengthen,
    label:d.locked===true?"Registration locked":below?`Below minimum · need ${deficit}`:deficit>0?`Needs ${deficit} players`:strengthen?"Strengthen lineup":"No verified recruitment shortage",
    detail:below?"Below required minimum":strengthen?"Expected-score strengthening":league?"League match":"Registered match"};
}
function renderSearch(){
 const api=window.P2K_EVENTS_SHOWCASE_CORE,selected=new Set(config.items.map(i=>String(i.matchId)));
 const list=api.search(catalog,q("[data-es-search]").value).filter(m=>!selected.has(String(m.matchId))&&(!Number.isFinite(Number(m.startTime))||Number(m.startTime)<=0||Number(m.startTime)*1000>Date.now()))
 .map(m=>({...m,_need:recruitmentPriority(m)}));
 const byDate=(a,b)=>(Number(a.startTime)||Infinity)-(Number(b.startTime)||Infinity)||Number(a.matchId)-Number(b.matchId);
 if(sortMode==="priority")list.sort((a,b)=>Number(b._need.priority)-Number(a._need.priority)||
  (b._need.priority?b._need.score-a._need.score:0)||Number(b._need.verified)-Number(a._need.verified)||byDate(a,b));
 else list.sort(byDate);
 const pages=Math.max(1,Math.ceil(list.length/SEARCH_PAGE_SIZE));searchPage=Math.max(0,Math.min(searchPage,pages-1));
 const start=searchPage*SEARCH_PAGE_SIZE,page=list.slice(start,start+SEARCH_PAGE_SIZE),host=q("[data-es-search-results]");
 q("[data-es-search-count]").textContent=`${list.length} available current match${list.length===1?"":"es"}${list.length?` · page ${searchPage+1}/${pages}`:""}${catalog.length?` · ${catalog.length} total`:""}`;
 host.innerHTML=page.map(m=>`<article class="es-row es-search-row"><div><div class="es-title">${badge(m)}<a href="${api.escapeHTML(m.url)}" target="_blank" rel="noopener">${api.escapeHTML(m.name||`Match #${m.matchId}`)}</a></div><div class="es-meta">#${api.escapeHTML(m.matchId)} · ${api.escapeHTML(api.formatStart(m.startTime))}${m.opponentName?` · vs ${api.escapeHTML(m.opponentName)}`:""}${m.timePerMove?` · ${api.escapeHTML(api.timePerMoveLabel(m.timePerMove))}`:""}</div><div class="es-meta ${m._need.verified?(m._need.priority?"needs-critical":"needs-positive"):"needs-unknown"}" title="${api.escapeHTML(m._need.detail)}">${api.escapeHTML(m._need.label)}</div></div><button class="dashboard-button" type="button" data-es-add="${api.escapeHTML(m.matchId)}">Add</button></article>`).join("")||'<div class="es-empty">No unselected current match matches this search.</div>';
 $$('[data-es-add]',host).forEach(n=>n.onclick=()=>add(n.dataset.esAdd));
 const pager=q("[data-es-search-pager]");pager.hidden=list.length<=SEARCH_PAGE_SIZE;
 pager.innerHTML=pager.hidden?"":`<button class="es-small" type="button" data-es-prev ${searchPage===0?"disabled":""}>Previous</button><span>${start+1}–${Math.min(start+SEARCH_PAGE_SIZE,list.length)} of ${list.length}</span><button class="es-small" type="button" data-es-next ${searchPage>=pages-1?"disabled":""}>Next</button>`;
 $("[data-es-prev]",pager)?.addEventListener("click",()=>{searchPage--;renderSearch();});
 $("[data-es-next]",pager)?.addEventListener("click",()=>{searchPage++;renderSearch();});
}

// Admin-only endpoints: no changes to the public Showcase API or embed scripts.
async function adminRead(action){const response=await fetch(`${ADMIN_API}?action=${action}${scope}`,{credentials:"same-origin",cache:"no-store"});const result=await response.json().catch(()=>({}));if(!response.ok||result?.ok===false)throw new Error(result?.error?.message||`HTTP ${response.status}`);return result;}
async function adminWrite(action,body={}){const client=await writeClient();return client.endpointRequest(`${ADMIN_API}?action=${action}${scope}`,{method:"POST",body,requestKind:"events-showcase",timeoutMs:30000});}
async function refreshPriorities(){try{const result=await adminRead("priorities");priorityDetails=new Map((result.details||[]).map(d=>[String(d.matchId),d]));}catch(error){priorityDetails=new Map();console.warn("Showcase recruitment priorities unavailable",error);}renderSearch();}
function knownArenaIds(){const out=new Set();for(const a of config.arenas){const match=String(a.link||"").match(/\/(?:play\/arena|tournament\/live\/arena)\/(\d+)(?:[/?#]|$)/i);if(match)out.add(match[1]);}return out;}
function renderOrganizers(){const host=q("[data-es-organizer-list]"),orgs=discovery.organizers||[];
 host.innerHTML=orgs.length?orgs.map((org,i)=>`<div class="es-discovery-row"><div><strong>${esc(org.name)}</strong> <small>#${esc(org.clubId)}</small></div><label class="es-enabled"><input type="checkbox" data-es-org-toggle="${i}" ${org.enabled!==false?"checked":""}> Monitor</label><button type="button" class="es-small es-remove" data-es-org-remove="${i}">Remove</button></div>`).join(""):'<p class="es-meta">No organizing clubs configured. Add their Chess.com numeric club IDs.</p>';
 $$('[data-es-org-toggle]',host).forEach(n=>n.onchange=()=>updateOrganizer(Number(n.dataset.esOrgToggle),{enabled:n.checked}));
 $$('[data-es-org-remove]',host).forEach(n=>n.onclick=()=>updateOrganizer(Number(n.dataset.esOrgRemove),null));
}
async function saveOrganizers(next){if(scanBusy){feedback("Cancel the active scan before editing organizers.","warning");return;}
 try{const r=await adminWrite("config",{revision:discovery.revision,organizers:next});discovery={revision:Number(r.revision)||0,organizers:r.organizers||[],scan:r.scan||null};renderOrganizers();renderArenaSuggestions();feedback("Organizers saved.","success");}
 catch(e){feedback(e.message||"Organizer save failed.","error");try{discovery=await adminRead("config");renderOrganizers();renderArenaSuggestions();}catch{}}
}
async function addOrganizer(){const id=q("[data-es-club-id]").value.trim(),name=q("[data-es-club-name]").value.trim();if(!/^\d+$/.test(id)||!name){feedback("Enter a numeric club ID and organizer name.","warning");return;}
 if((discovery.organizers||[]).some(c=>String(c.clubId)===id)){feedback("That organizer is already monitored.","warning");return;}
 await saveOrganizers([...(discovery.organizers||[]),{clubId:id,name,enabled:true}]);q("[data-es-club-id]").value="";q("[data-es-club-name]").value="";
}
function updateOrganizer(index,change){const next=(discovery.organizers||[]).map(x=>({...x}));if(index<0||index>=next.length)return;if(change===null)next.splice(index,1);else Object.assign(next[index],change);void saveOrganizers(next);}
function renderArenaSuggestions(){
 const scan=discovery.scan,scanButton=q("[data-es-scan]"),cancel=q("[data-es-scan-cancel]"),status=q("[data-es-scan-status]");
 scanButton.disabled=scanBusy;scanButton.textContent=scan?.status==="running"?"Resume scan":"Scan upcoming arenas";
 cancel.hidden=!scanBusy&&scan?.status!=="running";if(!scanCancelRequested){cancel.disabled=false;cancel.textContent="Cancel scan";}
 status.textContent=scan?`${scan.status||"Unknown"} · ${scan.pages||0} pages · ${scan.seen||0} arenas examined · ${(scan.results||[]).length} candidates${scan.message?` · ${scan.message}`:""}`:"No scan yet. Add organizers and click Scan.";
 const known=knownArenaIds(),seen=new Set();
 const list=(scan?.results||[]).filter(a=>{if(known.has(String(a.arenaId))||seen.has(String(a.arenaId)))return false;seen.add(String(a.arenaId));return Number(a.startEpoch)*1000>Date.now();}).sort((a,b)=>Number(a.startEpoch)-Number(b.startEpoch));
 const host=q("[data-es-scan-results]");
 host.innerHTML=list.map(a=>`<div class="es-discovery-result"><div><a href="${esc(a.url)}" target="_blank" rel="noopener"><strong>${esc(a.name)}</strong></a><small>${esc(a.organizer)} · #${esc(a.arenaId)} · ${esc(formatArenaStart({startAt:a.startUtc||new Date(Number(a.startEpoch)*1000).toISOString()}))} · ${esc(a.rawSource)} LA source (assumed)</small></div><button type="button" class="dashboard-button" data-es-candidate="${esc(a.arenaId)}">Add</button></div>`).join("")||(scan?.status==="complete"?'<p class="es-empty">No new arenas found for your monitored organizers.</p>':"");
 $$('[data-es-candidate]',host).forEach(n=>n.onclick=()=>{const a=list.find(x=>String(x.arenaId)===n.dataset.esCandidate);if(!a)return;openArenaModal(null);q("[data-es-arena-name]").value=a.name;q("[data-es-arena-link]").value=a.url;setArenaEditorInstant(a.startUtc||new Date(Number(a.startEpoch)*1000).toISOString());});
}
async function loadArenaDiscovery(){try{discovery=await adminRead("config");renderOrganizers();renderArenaSuggestions();}catch(e){feedback(e.message||"Arena discovery configuration unavailable.","warning");}}
async function scanArenas(){if(scanBusy)return;scanBusy=true;scanCancelRequested=false;renderArenaSuggestions();
 try{
  if(discovery.scan?.status!=="running")discovery=await adminWrite("arena-scan-begin");
  renderArenaSuggestions();
  while(!scanCancelRequested&&discovery.scan?.status==="running"){
   const nextPage=Number(discovery.scan.pages||0)+1;
   const result=await adminWrite("arena-scan-page",{scanId:discovery.scan.id,page:nextPage});
   discovery.scan=result.scan;renderArenaSuggestions();
  }
  if(scanCancelRequested&&discovery.scan?.status==="running")discovery=await adminWrite("arena-scan-cancel",{scanId:discovery.scan.id});
  feedback("Arena discovery "+(discovery.scan?.status||"finished")+".","success");
 }catch(error){feedback(error.message||"Arena discovery failed; results can be resumed.","error");try{discovery=await adminRead("config");}catch{}}
 finally{scanBusy=false;renderOrganizers();renderArenaSuggestions();}
}
function cancelArenaScan(){scanCancelRequested=true;const button=q("[data-es-scan-cancel]");button.disabled=true;button.textContent="Cancelling…";
 if(!scanBusy&&discovery.scan?.status==="running")void adminWrite("arena-scan-cancel",{scanId:discovery.scan.id}).then(r=>{discovery=r;renderArenaSuggestions();}).catch(e=>feedback(e.message,"error"));
}
async function cleanupStartedSelections(){if(saving)return;try{
 const state=await adminWrite("cleanup-started");const removed=Array.isArray(state.removed)?state.removed:[];
 config={revision:Number(state.revision||0),items:Array.isArray(state.items)?state.items:[],arenas:normalizedArenas(state.arenas)};
 if(removed.length){renderArenas();renderSelected();renderSearch();feedback(`Removed ${removed.length} started match${removed.length===1?"":"es"} from the Showcase configuration.`,"success");}
 }catch(e){console.warn("Showcase admin cleanup unavailable",e);}
}
function snapshot(source=config){return{items:(source.items||[]).map(i=>({matchId:String(i.matchId),enabled:i.enabled!==false,urgent:i.urgent===true})),arenas:normalizedArenas(source.arenas)};}
async function writeClient(){const client=window.P2K_TEAM_POINTS_CLIENT;if(!client?.endpointRequest)throw new Error("P2K administrator client is unavailable.");if(client.connect)await client.connect();return client;}
async function saveConfiguration(revision,payload){const client=await writeClient();return client.endpointRequest(`${API}?action=save${scope}`,{method:"PUT",body:{revision,items:payload.items,arenas:payload.arenas},requestKind:"events-showcase",timeoutMs:30000});}
async function persist(next){queuedConfig=snapshot(next);if(saving)return;saving=true;let saved=false;try{while(queuedConfig){const batch=queuedConfig;queuedConfig=null;feedback("Saving…");const response=await saveConfiguration(config.revision,batch);config={revision:Number(response.revision||0),items:Array.isArray(response.items)?response.items:[],arenas:normalizedArenas(response.arenas)};renderArenas();renderSelected();renderSearch();saved=true;}if(saved){scheduleLoadedPreviewRefresh();void refreshCard();}feedback("Saved.","success");}catch(error){queuedConfig=null;if(error.status===409&&error.payload?.current){const c=error.payload.current;config={revision:Number(c.revision||0),items:Array.isArray(c.items)?c.items:[],arenas:normalizedArenas(c.arenas)};renderArenas();renderSelected();renderSearch();feedback("Configuration changed in another session. Current server state was reloaded.","warning");}else feedback(error.message||"Save failed.","error");}finally{saving=false;}}
function mutate(change){const next=snapshot(queuedConfig||config);change(next.items);config={...config,...next};renderSelected();renderSearch();void persist(next);}
function add(id){if(config.items.some(i=>String(i.matchId)===String(id)))return;mutate(items=>items.push({matchId:String(id),enabled:true,urgent:false}));}
function move(id,direction){mutate(items=>{const from=items.findIndex(i=>i.matchId===id),to=from+direction;if(from<0||to<0||to>=items.length)return;const[item]=items.splice(from,1);items.splice(to,0,item);});}
function bindDrag(host){let source=null;$$('[data-es-match-index]',host).forEach(row=>{row.ondragstart=e=>{source=Number(row.dataset.esMatchIndex);e.dataTransfer.effectAllowed="move";};row.ondragover=e=>{e.preventDefault();};row.ondrop=e=>{e.preventDefault();const target=Number(row.dataset.esMatchIndex);if(!Number.isInteger(source)||source===target)return;mutate(items=>{const[item]=items.splice(source,1);items.splice(target,0,item);});source=null;};});}
function arenaUrlKey(value){const raw=String(value||"").trim();if(!raw)return"";try{const u=new URL(raw);u.hash="";u.protocol=u.protocol.toLowerCase();u.hostname=u.hostname.toLowerCase()==="www.chess.com"?"chess.com":u.hostname.toLowerCase();if(u.pathname!=="/")u.pathname=u.pathname.replace(/\/+$/g,"");return u.href;}catch{return raw;}}
function setArenaEditorInstant(startAt){
 const instant=new Date(startAt),local=arenaLocalFields(instant);
 arenaEditorOriginalInstant=local?instant.toISOString():"";
 q("[data-es-arena-date]").value=local?.date||"";
 q("[data-es-arena-time]").value=local?.time||"";
 updateArenaDstChoices();
}
function updateArenaDstChoices(){
 const date=q("[data-es-arena-date]").value,time=q("[data-es-arena-time]").value;
 const choices=arenaLocalCandidates(date,time),group=q("[data-es-arena-dst-group]"),select=q("[data-es-arena-dst]");
 const prior=select.value,original=Date.parse(arenaEditorOriginalInstant);
 const matched=choices.find(ms=>ms===original),chosen=choices.some(ms=>String(ms)===prior)?prior:Number.isFinite(matched)?String(matched):"";
 group.hidden=choices.length<2;
 select.innerHTML='<option value="">Choose timezone offset…</option>'+choices.map(ms=>`<option value="${ms}">${esc(new Intl.DateTimeFormat("en-GB",{year:"numeric",month:"short",day:"numeric",hour:"2-digit",minute:"2-digit",hourCycle:"h23",timeZoneName:"short"}).format(new Date(ms))+" ("+arenaUtcOffset(ms)+")")}</option>`).join("");
 select.value=chosen;
 q("[data-es-arena-zone]").textContent=`Your timezone: ${arenaLocalCaption(choices.length===1?choices[0]:(Number(chosen)||choices[0]||Date.now()))}`;
}
function openArenaModal(index=null){const d=q("[data-es-arena-modal]"),editing=Number.isInteger(index)&&index>=0&&index<config.arenas.length,a=editing?config.arenas[index]:EMPTY_ARENA();arenaModalIndex=editing?index:null;q("[data-es-arena-title]").textContent=editing?"Edit arena":"Add arena";q("[data-es-arena-name]").value=a.name||"";q("[data-es-arena-link]").value=a.link||"";setArenaEditorInstant(a.startAt);q("[data-es-arena-tc]").value=a.timeControl||"";q("[data-es-arena-duration]").value=a.duration||"";q("[data-es-arena-error]").textContent="";d.showModal?.();}
function closeArenaModal(){arenaModalIndex=null;arenaEditorOriginalInstant="";q("[data-es-arena-error]").textContent="";q("[data-es-arena-modal]").close?.();}
function readArena(){
 const previous=arenaModalIndex===null?EMPTY_ARENA():(config.arenas[arenaModalIndex]||EMPTY_ARENA());
 const date=q("[data-es-arena-date]").value.trim(),time=q("[data-es-arena-time]").value.trim(),candidates=arenaLocalCandidates(date,time);
 const selected=q("[data-es-arena-dst]").value,ms=candidates.length===1?candidates[0]:candidates.find(x=>String(x)===selected);
 const storage=Number.isFinite(ms)?arenaStorageFields(new Date(ms)):null;
 const error=(!date||!time)?"":!candidates.length?"This local date/time does not exist (possibly due to a DST clock change).":!Number.isFinite(ms)?"This local time occurs twice. Choose the correct timezone offset.":"";
 return {...previous,active:arenaModalIndex===null?false:previous.active===true,name:q("[data-es-arena-name]").value.trim(),link:q("[data-es-arena-link]").value.trim(),date:storage?.date||"",time:storage?.time||"",startAt:storage?new Date(ms).toISOString():"",timeControl:q("[data-es-arena-tc]").value.trim(),duration:q("[data-es-arena-duration]").value.trim(),_localTimeError:error};
}
function validateArena(a){if(!a.name)return"Arena name is required.";if(!a.link)return"Arena link is required.";try{const u=new URL(a.link);if(u.protocol!=="https:"||!["chess.com","www.chess.com"].includes(u.hostname.toLowerCase()))return"Arena link must be an HTTPS chess.com URL.";}catch{return"Arena link is invalid.";}if(a._localTimeError)return a._localTimeError;if(!a.date)return"Arena date is required.";if(!a.time)return"Arena start time is required.";if(!a.duration)return"Arena duration is required.";const key=arenaUrlKey(a.link),duplicate=config.arenas.findIndex((x,i)=>i!==arenaModalIndex&&arenaUrlKey(x.link)===key);return duplicate>=0?"This arena is already configured (same URL).":"";}
async function saveArena(e){e.preventDefault();if(saving)return;const draft=readArena(),error=validateArena(draft);if(error){q("[data-es-arena-error]").textContent=error;return;}const next=snapshot(config),clean=normalizedArenas([draft])[0]||EMPTY_ARENA();if(arenaModalIndex===null)next.arenas.push(clean);else next.arenas[arenaModalIndex]=clean;saving=true;try{const s=await saveConfiguration(config.revision,next);config={revision:Number(s.revision||0),items:Array.isArray(s.items)?s.items:[],arenas:normalizedArenas(s.arenas)};closeArenaModal();renderArenas();renderArenaSuggestions();renderSelected();renderSearch();scheduleLoadedPreviewRefresh();void refreshCard();feedback("Arena saved.","success");}catch(err){q("[data-es-arena-error]").textContent=err.message||"Arena save failed.";}finally{saving=false;}}
async function setArenaEnabled(index,enabled){if(saving||index<0||index>=config.arenas.length){renderArenas();return;}const next=snapshot(config);next.arenas[index].active=enabled;saving=true;try{const s=await saveConfiguration(config.revision,next);config={revision:Number(s.revision||0),items:Array.isArray(s.items)?s.items:[],arenas:normalizedArenas(s.arenas)};renderArenas();scheduleLoadedPreviewRefresh();void refreshCard();feedback(enabled?"Arena enabled.":"Arena disabled.","success");}catch(e){feedback(e.message||"Arena toggle failed.","error");renderArenas();}finally{saving=false;}}
async function removeArena(index){if(saving||index<0||index>=config.arenas.length)return;const next=snapshot(config);next.arenas.splice(index,1);saving=true;try{const s=await saveConfiguration(config.revision,next);config={revision:Number(s.revision||0),items:Array.isArray(s.items)?s.items:[],arenas:normalizedArenas(s.arenas)};renderArenas();renderArenaSuggestions();scheduleLoadedPreviewRefresh();void refreshCard();feedback("Arena removed.","success");}catch(e){feedback(e.message||"Arena removal failed.","error");}finally{saving=false;}}
function iframeHtml(src=EMBED,height=280,title="Promote to King events showcase"){return`<iframe src="${src}" width="100%" height="${height}" frameborder="0" scrolling="no" title="${title}"></iframe>`;}
function updatePreviewMetadata(){const url=q("[data-es-widget-url]"),html=q("[data-es-iframe-html]"),cardUrl=q("[data-es-card-widget-url]"),cardHtml=q("[data-es-card-iframe-html]");if(url)url.value=EMBED;if(html)html.value=iframeHtml();if(cardUrl)cardUrl.value=CARD_EMBED;if(cardHtml)cardHtml.value=iframeHtml(CARD_EMBED,480,"Promote to King events showcase cards");}
function previewFrame(kind){return kind==="card"?q("[data-es-card-preview]"):q("[data-es-preview]");}
function previewButton(kind){return kind==="card"?q("[data-es-load-card-preview]"):q("[data-es-load-preview]");}
function loadPreview(kind,refresh=false){const frame=previewFrame(kind),button=previewButton(kind),src=kind==="card"?CARD_EMBED:EMBED,height=kind==="card"?480:280;if(!frame)return;frame.style.height=`${height}px`;frame.hidden=false;if(frame.dataset.loaded!=="1"){frame.src=src;frame.dataset.loaded="1";}else if(refresh){frame.contentWindow?.postMessage({type:"p2k-events-showcase-refresh"},"*");}if(button)button.textContent="Refresh preview";}
function refreshLoadedPreviews(){for(const kind of ["line","card"]){const frame=previewFrame(kind);if(frame?.dataset.loaded==="1")frame.contentWindow?.postMessage({type:"p2k-events-showcase-refresh"},"*");}}
function scheduleLoadedPreviewRefresh(){if(previewRefreshTimer)window.clearTimeout(previewRefreshTimer);previewRefreshTimer=window.setTimeout(()=>{previewRefreshTimer=0;refreshLoadedPreviews();},500);}
function suspendPreviews(){if(previewRefreshTimer){window.clearTimeout(previewRefreshTimer);previewRefreshTimer=0;}for(const kind of ["line","card"]){const frame=previewFrame(kind),button=previewButton(kind);if(!frame)continue;frame.src="about:blank";frame.hidden=true;delete frame.dataset.loaded;if(button)button.textContent="Load preview";}}
async function copy(value,button){try{await navigator.clipboard.writeText(value);}catch{const t=document.createElement("textarea");t.value=value;document.body.append(t);t.select();document.execCommand("copy");t.remove();}const old=button.textContent;button.textContent="Copied";setTimeout(()=>button.textContent=old,1000);}
async function refreshCatalog(force=false){const api=window.P2K_EVENTS_SHOWCASE_CORE;feedback(force?"Refreshing registered matches…":"Loading registered matches…");const out=await api.loadCatalog(force);catalog=Array.isArray(out.matches)?out.matches:[];catalogLoadedAt=Number(out.loadedAt)||Date.now();renderSelected();renderSearch();refreshCatalogAge();void refreshPriorities();feedback(`Loaded ${catalog.length} current registered match${catalog.length===1?"":"es"}.`,"success");}
function refreshCatalogAge(){const n=q("[data-es-catalog-age]");if(!n)return;if(!catalogLoadedAt){n.textContent="Not loaded";return;}const s=Math.max(0,Math.floor((Date.now()-catalogLoadedAt)/1000));n.textContent=s<10?"Refreshed just now":s<60?`Refreshed ${s}s ago`:s<3600?`Refreshed ${Math.floor(s/60)}m ago`:`Refreshed ${Math.floor(s/3600)}h ago`;}
function mountEditorInline(d){
  const host=$("#adminShellNativeDetailHost[data-native-detail='match-showcase']");
  if(!host)return false;
  if(d.parentElement!==host)host.replaceChildren(d);
  d.hidden=false;
  return true;
}
function closeEditor(){
  suspendPreviews();
  const d=$("#p2kEventsShowcaseEditor");if(d)d.hidden=true;
  $("#adminShellDetailBack")?.click();
}
async function initialize(){if(initialized)return;if(initializePromise)return initializePromise;initializePromise=(async()=>{await ensureCore();const state=await publicState();config={revision:Number(state.revision||0),items:Array.isArray(state.items)?state.items:[],arenas:normalizedArenas(state.arenas)};renderArenas();renderSelected();renderSearch();updatePreviewMetadata();initialized=true;void loadArenaDiscovery();setInterval(refreshCatalogAge,30000);catalogPromise=refreshCatalog(false).catch(e=>feedback(e.message||"Unable to load registered matches.","error")).finally(()=>{catalogPromise=null;});})();try{await initializePromise;}finally{if(!initialized)initializePromise=null;}}
async function openEditor(){
  const host=$("#adminShellNativeDetailHost[data-native-detail='match-showcase']");
  if(!host)return;
  installStyle();const d=ensureEditor();
  if(!mountEditorInline(d))return;
  updatePreviewMetadata();
  try{await initialize();await cleanupStartedSelections();renderArenas();renderSelected();renderSearch();renderArenaSuggestions();updatePreviewMetadata();}
  catch(e){feedback(e.message||"Unable to initialize Events Showcase.","error");}
}
function bindEditor(d){$("[data-es-close]",d).onclick=closeEditor;$("[data-es-load-preview]",d).onclick=()=>loadPreview("line",true);$("[data-es-load-card-preview]",d).onclick=()=>loadPreview("card",true);$("[data-es-add-arena]",d).onclick=()=>openArenaModal(null);$("[data-es-arena-close]",d).onclick=closeArenaModal;$("[data-es-arena-cancel]",d).onclick=closeArenaModal;$("[data-es-arena-form]",d).onsubmit=saveArena;for(const field of ["[data-es-arena-date]","[data-es-arena-time]"])$(field,d).addEventListener("input",updateArenaDstChoices);$("[data-es-arena-dst]",d).addEventListener("change",updateArenaDstChoices);$("[data-es-sort]",d).onchange=e=>{sortMode=e.target.value==="date"?"date":"priority";searchPage=0;renderSearch();};$("[data-es-club-add]",d).onclick=addOrganizer;$("[data-es-scan]",d).onclick=scanArenas;$("[data-es-scan-cancel]",d).onclick=cancelArenaScan;$("[data-es-search]",d).oninput=()=>{searchPage=0;renderSearch();};$("[data-es-refresh]",d).onclick=()=>cleanupStartedSelections().then(()=>refreshCatalog(true)).catch(e=>feedback(e.message||"Refresh failed.","error"));$("[data-es-copy-url]",d).onclick=e=>copy(EMBED,e.currentTarget);$("[data-es-copy-iframe]",d).onclick=e=>copy(iframeHtml(),e.currentTarget);$("[data-es-copy-card-url]",d).onclick=e=>copy(CARD_EMBED,e.currentTarget);$("[data-es-copy-card-iframe]",d).onclick=e=>copy(iframeHtml(CARD_EMBED,480,"Promote to King events showcase cards"),e.currentTarget);}
installStyle();
window.P2K_EVENTS_SHOWCASE_ADMIN=Object.freeze({open:openEditor,mount:openEditor,refreshCard});
window.addEventListener("p2k-admin-shell-route",e=>{
  const key=String(e?.detail?.nativeKey||"");
  if(key==="match-showcase")void openEditor();
  else suspendPreviews();
});
queueMicrotask(()=>{if($("#adminShellNativeDetailHost[data-native-detail='match-showcase']"))void openEditor();});
})();
