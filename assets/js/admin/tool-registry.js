/* Existing Administration tool catalogue and links. */
(() => {
"use strict";
window.P2K_DASHBOARD_MODULES = window.P2K_DASHBOARD_MODULES || {};
window.P2K_DASHBOARD_MODULES.adminTools = Object.freeze({create(context) {
const { byId, integratedAdminHref, preservedURL, config } = context;
const requestedUi = window.P2K_APP_ENTRY?.ui || new URLSearchParams(location.search).get("ui");
const dashboardUi = ["v3","v4"].includes(requestedUi) ? requestedUi : "v2";
const v3 = dashboardUi === "v4";
const tools = [
{ category: "matches", icon: "♟", title: "Match Assistant", description: "Find suitable open matches with the existing smart filters and detailed analysis.", route: "find" },
{ category: "matches", icon: "◷", title: "Upcoming Matches", description: "Analyze registration, lineups, recruitment needs and player availability.", route: "upcoming" },
{ category: "matches", icon: "+", title: "Match Creation", description: "Review match creation activity, opponents, scoring and player participation.", route: "creation" },
{ category: "matches", icon: "◎", title: "Open Match Analyzer", description: "Analyze one match, compare teams and review projections.", route: "open" },
{ category: "matches", icon: "↗", title: "Recruitment Assistant", description: "Prepare targeted recruitment messages for selected matches with availability/load context and an explainable recruitment-confidence score.", route: "recruit" },
{ category: "matches", icon: "%", title: "Recruitment confidence", description: "Review the Recruitment Assistant's candidate verification coverage and explainable recommendation-confidence result.", route: "recruit" },
{ category: "matches", icon: "▦", title: "Recruitment demand planner", description: "Combine upcoming registrations into one rating-range demand plan with risk and win-probability indicators.", path: "RecruitmentDemandPlanner.html" },
{ category: "players", icon: "★", title: "Team Points", description: "Seed, incrementally refresh, repair, monitor, search and export durable player and club point totals.", route: "teamPoints" },
{ category: "players", icon: "✓", title: "Database consistency", description: "Run resumable arithmetic, former-member or full audits and repair confirmed issues in small rollback-backed batches.", adminTool: "reconciliation" },
{ category: "players", icon: "◫", title: "Storage & capacity", description: "Monitor Core and Analytics database size, filesystem cache usage, monthly growth and projected 80% / 100% capacity dates.", adminTool: "storage" },
{ category: "players", icon: "▥", title: "Team depth visualization", description: "Compare active, available and overloaded member depth across 100-point Daily and Chess960 rating bands.", adminTool: "intelligence", adminContext: "depth" },
{ category: "players", icon: "◉", title: "Member activity & availability", description: "Monitor active/cooling/inactive members, current load, availability score and contribution efficiency.", adminTool: "intelligence", adminContext: "members" },
{ category: "players", icon: "Σ", title: "Member contribution profiles", description: "Review Club Points share, points per game, win rate, activity and availability through the shared member-intelligence projection and unified profile.", adminTool: "intelligence", adminContext: "members" },
{ category: "players", icon: "🏅", title: "Achievement challenges", description: "Track the authenticated member’s nearest unearned Daily, Live and MCA milestones on the personalized home.", publicPage: "dashboard" },
{ category: "players", icon: "♙", title: "Unified player intelligence", description: "Use shared player data across Hall, Achievements, Insights and Recruitment. Operational activity, availability and contribution intelligence remains in Administration; player-facing profiles keep achievements and challenges.", adminTool: "intelligence", adminContext: "members" },
{ category: "players", icon: "⌁", title: "Historical snapshots / time travel", description: "Review compact daily historical snapshots of members, points, matches, boards, activity and rating coverage.", adminTool: "intelligence", adminContext: "snapshots" },
{ category: "players", icon: "♜", title: "Live ranks computation", description: "Upload CSV source files for MCAs, process scores and review possible renamed accounts.", adminTool: "live-ranks" },
{ category: "opponents", icon: "↻", title: "Opponent maintenance", description: "Refresh club names, detect renamed or disabled opponents and apply confirmed opponent metadata updates.", path: "TeamPointsAdmin.html?tab=opponents" },
{ category: "opponents", icon: "◇", title: "Opponent intelligence profiles", description: "Review recurring opponent frequency, outcomes, current overlap, recency and historical win rates.", adminTool: "intelligence", adminContext: "opponents" },
{ category: "team", icon: "▤", title: "Personal Year in Review", description: "Generate and preview individual annual recaps and track member access.", path: "assets/admin/personal-recap.html" },
{ category: "team", icon: "▤", title: "Club Reports Generator", description: "Generate and edit periodic announcements using historical club statistics.", path: "assets/admin/club-reports.html" },
{ category: "team", icon: "♛", title: "Tournament management", description: "Refresh, reinitialize and validate the tournament and podium archive.", path: "TournamentManagement.html" },
{ category: "team", icon: "▤", title: "League and season centre", description: "Review database-backed league records, seasons, Club Points, boards and opponent history.", path: "LeagueSeasonCenter.html" },
{ category: "team", icon: "☰", title: "Administration center", description: "Open the classic interface for logs, diagnostics and tracked-match management.", classic: true },
{ category: "opponents", icon: "⇄", title: "Challenge Assistant", description: "Check opponent clubs and prepare challenge or rematch opportunities.", route: "challenges" },
{ category: "monitoring", icon: "▶", title: "Video Widget Engine", description: "Manage video generation requests, monitor GitHub activity and preview qualified staged widgets.", path: "assets/admin/video-widget-engine.html" },
{ category: "monitoring", icon: "⌘", title: "Scheduled task control", description: "Start, resume, pause and inspect every CRON-compatible task through the shared gateway and unified task registry.", adminTool: "tasks" },
{ category: "monitoring", icon: "≡", title: "Task logs", description: "Review the retained match, database and tournament scheduled-task execution log.", adminTool: "logs" },
{ category: "monitoring", icon: "⚙", title: "Runtime diagnostics", description: "Open API, cache, scheduler and browser diagnostics.", adminTool: "diagnostics" },
{ category: "monitoring", icon: "♥", title: "Insights API health", description: "Verify database provenance, coverage, row counts and last refresh for all Insights domains.", adminTool: "diagnostics" },
{ category: "monitoring", icon: "◌", title: "Data freshness & coverage", description: "See roster, rating, avatar, board and worker-queue freshness in one operational view.", adminTool: "intelligence", adminContext: "freshness" },
{ category: "monitoring", icon: "!", title: "Anomaly detector & action queue", description: "Surface stale or inconsistent data automatically and route administrators to the appropriate corrective tool.", adminTool: "intelligence", adminContext: "anomalies" },
{ category: "monitoring", icon: "→", title: "Admin action queue", description: "Turn detected freshness, board, queue and consistency anomalies into direct links to the relevant corrective administration tool.", adminTool: "intelligence", adminContext: "anomalies" },
{ category: "monitoring", icon: "⌬", title: "Performance telemetry", description: "Review endpoint call volume, errors, p50/p95/max latency and peak memory from protected runtime telemetry.", adminTool: "intelligence", adminContext: "performance" },
{ category: "monitoring", icon: "↻", title: "ACAMR effectiveness", description: "Measure authenticated client-assisted refresh activity, claims, distinct sessions/members and authoritative work yield.", adminTool: "intelligence", adminContext: "acamr" },
{ category: "team", icon: "⌁", title: "Explainable Club Points forecast", description: "Review low/medium/high year-end forecasts with recent-rate and trend drivers exposed.", adminTool: "intelligence", adminContext: "forecast" },
{ category: "team", icon: "⌂", title: "Personalized authenticated home", description: "Open the authenticated Dashboard member experience with club/rank context and achievement challenges.", publicPage: "dashboard" },
{ category: "monitoring", icon: "⌁", title: "Tracked match data", description: "Open the classic tracked-match manager directly to manage snapshots and lineup history.", classic: true, classicAdminTab: "management" },
{ category: "more", icon: "♔", title: "Classic administrator tabs", description: "Return to the classic interface and its original tab workflow.", classic: true }
];
const categoryLabels = { matches: "Matches", players: "Players", team: "Team", opponents: "Opponents", monitoring: "Monitoring", more: "More" };
function publicPageHref(page, extra = {}) {
const url=preservedURL(window.P2K_APP_ENTRY?.path || "ui-v2.html");
["view","adminCategory","adminDetail","adminDetailTab","adminTool","adminContext","adminToolTab","assistant","assistantFilter"].forEach(key=>url.searchParams.delete(key));
if (!window.P2K_APP_ENTRY) url.searchParams.set("ui",dashboardUi);url.searchParams.set("page",page||"dashboard");
Object.entries(extra).forEach(([key,value])=>{if(value!=null&&String(value)!=="")url.searchParams.set(key,String(value))});
return url.href;
}
function standaloneToolHref(route,{classic=false}={}) {
const url=preservedURL(route,{classic});
["page","view","adminCategory","adminDetail","adminDetailTab","adminTool","adminContext","adminToolTab","assistant","assistantFilter"].forEach(key=>url.searchParams.delete(key));
return url.href;
}
function toolHref(tool) {
if(tool.adminTool)return integratedAdminHref(tool.adminTool,tool.adminContext?{adminContext:tool.adminContext}:{});
if(tool.publicPage)return publicPageHref(tool.publicPage,tool.publicParams||{});
if(tool.path)return standaloneToolHref(tool.path);
if(tool.classic){const url=new URL(standaloneToolHref("index.html",{classic:true}));if(tool.classicAdminTab)url.searchParams.set("adminTab",tool.classicAdminTab);return url.href}
return standaloneToolHref(tool.route === "find" ? (config.routes?.matchAssistant || config.routes?.find || routeFallback("find")) : (config.routes?.[tool.route] || routeFallback(tool.route)));
}
function renderTools() {
const host = byId("adminToolGrid");
if (!host) return;
host.replaceChildren();
tools.forEach(tool => {
const card = document.createElement("article"); card.className = "dashboard-tool-card";
const head = document.createElement("div"); head.className = "dashboard-tool-head";
const icon = document.createElement("span"); icon.className = "dashboard-tool-icon"; icon.textContent = tool.icon;
const status = document.createElement("span"); status.className = "dashboard-tool-status"; status.textContent = "Current tool";
head.append(icon, status);
const title = document.createElement("h3"); title.textContent = tool.title;
const description = document.createElement("p"); description.textContent = tool.description;
const foot = document.createElement("div"); foot.className = "dashboard-tool-foot";
const category = document.createElement("span"); category.className = "dashboard-tool-category"; category.textContent = categoryLabels[tool.category];
const link = document.createElement("a"); link.className = "dashboard-button"; link.textContent = "Open";
link.href = toolHref(tool);
foot.append(category, link); card.append(head, title, description, foot); host.appendChild(card);
});
}
function routeFallback(key) {
return ({ find: "FindMatch.htm", upcoming: "AnalyzeMatches.htm", creation: "MatchCreationAnalyzer.htm", open: "AnalyzeMatch.html", recruit: "RecruitMatch.html", challenges: "ChallengeListAssistant.html", teamPoints: "TeamPointsAdmin.html" })[key] || "index.html";
}
/* v2.12.1 Trophy runtime owns public/admin state; suppress the obsolete r5fix3.8 enhancer synchronously. */
window.__P2K_TROPHY_R5FIX3_8 = true;
const TROPHY_RUNTIME_KEY = "p2k-2.13.3-4307bc8e7abf-597920fbfa80d77e";
function loadTrophyScript(id, path) {
if (document.getElementById(id)) return Promise.resolve();
return new Promise((resolve, reject) => {
 const script = document.createElement("script"); script.id = id; script.src = `${path}?v=${TROPHY_RUNTIME_KEY}`; script.defer = true;
 script.onload = resolve; script.onerror = () => reject(new Error(`Unable to load ${path}`)); document.head.appendChild(script);
});
}
const trophyPocReady = loadTrophyScript("p2kTrophyGalleryPocScript", "assets/js/admin/trophy-gallery-poc.js")
.then(() => {
 window.P2K_TROPHY_GALLERY_POC?.mount?.(context);
 void Promise.all([
  loadTrophyScript("p2kTrophyPublicV2121", "assets/js/admin/trophy-gallery-public-v2121.js"),
  loadTrophyScript("p2kTrophyCardPresentationV2122", "assets/js/admin/trophy-card-presentation-v2122.js")
 ]).catch(error => console.error("P2K Trophy public presentation failed to initialize", error));
})
.catch(error => { console.error("P2K Trophy public runtime failed to initialize", error); return null; });
let trophyAdminReady = null;
function loadTrophyAdminV2134() {
 if (window.P2K_TROPHY_ADMIN_V2121) { window.P2K_TROPHY_ADMIN_V2121.mount?.(); return Promise.resolve(); }
 if (trophyAdminReady) return trophyAdminReady;
 trophyAdminReady = Promise.all([
  trophyPocReady,
  loadTrophyScript("p2kTrophyAdminViewV2121", "assets/js/admin/trophy-gallery-admin-view-v2121.js"),
  loadTrophyScript("p2kTrophyMatchesV2121", "assets/js/admin/trophy-gallery-matches-v2121.js"),
  loadTrophyScript("p2kTrophyEngraverV2121", "assets/js/admin/trophy-gallery-engraver-v2121.js")
 ]).then(() => loadTrophyScript("p2kTrophyAdminV2121", "assets/js/admin/trophy-gallery-admin-v2121.js"))
 .then(() => window.P2K_TROPHY_ADMIN_V2121?.mount?.())
 .catch(error => { trophyAdminReady = null; console.error("P2K Trophy admin v2.13.4 failed to initialize", error); throw error; });
 return trophyAdminReady;
}
function maybeLoadTrophyAdmin(event=null) {
 const nativeKey=String(event?.detail?.nativeKey||"");
 const active=Boolean(document.querySelector('#adminShellNativeDetailHost[data-native-detail="trophy-gallery"]:not([hidden])'));
 if(nativeKey==="trophy-gallery"||active)void loadTrophyAdminV2134();
}
window.addEventListener("p2k-admin-shell-route",maybeLoadTrophyAdmin);
queueMicrotask(()=>maybeLoadTrophyAdmin());

function loadMatchRecruitmentAccessV2121() {
if (document.getElementById("p2kMatchRecruitmentAccessV2121")) return;
const script = document.createElement("script");
script.id = "p2kMatchRecruitmentAccessV2121";
script.src = "assets/js/admin/match-recruitment-access-v2121.js?v=p2k-2.12.2-src-79c27cc76eb1f256";
script.defer = true;
document.head.appendChild(script);
}
loadMatchRecruitmentAccessV2121();

function loadEventsShowcaseV2122() {
if (document.getElementById("p2kEventsShowcaseV2122")) return;
const script = document.createElement("script");
script.id = "p2kEventsShowcaseV2122";
script.src = "assets/js/admin/events-showcase-v2122.js?v=p2k-2.15.11-showcase-intl-1"+"-pdr-1"+(v3?"-ui-v4-1":"");
script.defer = true;
document.head.appendChild(script);
}
loadEventsShowcaseV2122();
function loadWidgetManagementV2153(){
  if(document.getElementById("p2kWidgetsManagementV2153"))return;
  const script=document.createElement("script");
  script.id="p2kWidgetsManagementV2153";
  script.src="assets/js/admin/widgets-v2153.js?v=p2k-2.16.3-video-poc-4"+"-pdr-1"+(v3?"-ui-v4-1":"");
  script.defer=true;
  document.head.appendChild(script);
}
loadWidgetManagementV2153();

return Object.freeze({ tools, renderTools, routeFallback });
}});
})();
