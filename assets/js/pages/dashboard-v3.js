/* Optional configurable Dashboard v4; legacy v3 storage namespace is intentionally retained. The shared dashboard keeps ownership of account and match workflows. */
(() => {
"use strict";
if (new URLSearchParams(location.search).get("ui") !== "v4") return;

function mount() {
 const panel = document.getElementById("publicDashboardPanel");
 const original = panel?.querySelector(".dashboard-primary-grid");
 const profile = original?.querySelector(".dashboard-personal-card");
 const achievements = profile?.querySelector("#personalizedHome");
 if (!profile || !achievements || panel.querySelector(".dashboard-v3")) return;

 const host = document.createElement("section");
 host.className = "dashboard-v3";
 host.setAttribute("aria-label", "Dashboard widgets");
 host.innerHTML = `
 <div class="v3-toolbar"><button type="button" class="dashboard-button" id="p2k-v3-customize" disabled>Customize widgets</button></div>
 <div class="v3-board"><div class="v3-grid" id="p2k-v3-grid"></div></div>
 <div id="p2k-v3-parking" hidden></div>
 <dialog class="v3-dialog" id="p2k-v3-layout-dialog">
  <form method="dialog">
   <h2>Customize widgets</h2>
   <p>Drag a widget or select it and choose a highlighted square. Your arrangement is saved to your Chess.com account.</p>
   <div id="p2k-v3-placement-grid" class="placement-grid" role="group" aria-label="Desktop widget placement"></div>
   <p id="p2k-v3-placement-status" class="placement-status" role="status"></p>
   <div id="p2k-v3-widget-options"></div>
   <menu><button class="dashboard-button" id="p2k-v3-reset-layout" type="button">Reset</button><button class="dashboard-button" value="cancel">Cancel</button><button class="dashboard-button dashboard-button-primary" value="save">Apply</button></menu>
  </form>
 </dialog>`;
 const playingLabel = profile.querySelector("#personalCurrentGames")?.previousElementSibling;
 if (playingLabel) playingLabel.textContent = "Playing";
 original.before(host);
 original.hidden = true;

 const $ = id => document.getElementById(id);
 const esc = value => String(value ?? "").replace(/[&<>"']/g, char => ({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;"})[char]);
 const catalog = {
  profile:{title:"Member Profile",sizes:["3x2","3x4","3x3","2x3"]},
  "arena-showcase":{title:"Upcoming Arenas",dimensions:true},
  "league-daily-matches":{title:"League Daily Matches",dimensions:true},
  "friendly-daily-matches":{title:"Friendly Daily Matches",dimensions:true},
  "hall-of-fame":{title:"Hall of Fame",sizes:["2x3","2x4"]},
  "trophy-spotlight":{title:"Trophy Spotlight",sizes:["2x2","2x3","2x4","4x3"]},
  "club-progress":{title:"Grinding the leaderboard",sizes:["2x2","3x3"]},
  achievements:{title:"Achievements & challenges",sizes:["3x1","3x2"]},
  "club-pulse":{title:"Club Pulse",sizes:["2x2"]},
  "player-daily-points":{title:"Daily points progression",sizes:["2x2","3x2","1x1"]},
  "player-live-points":{title:"Live points progression",sizes:["2x2","3x2","1x1"]},
  "latest-achievement":{title:"Latest achievements",sizes:["2x2","3x2","1x1"]},
  "recruitment-radar":{title:"Recruitment Radar",sizes:["2x5","3x5"]},
  "rivalry-spotlight":{title:"Rivalry Spotlight",sizes:["2x4","3x4"]},
  "around-the-world":{title:"P2K Around the World",sizes:["2x6","3x6"]},
  "player-spotlight":{title:"Player Spotlight",sizes:["2x6","3x6"]},
  "tournament-winners":{title:"Tournament Winners",sizes:["2x8","3x8"]},
  competition:{title:"Competition",sizes:["2x4","3x4"]},
  administrator:{title:"Club Operations",sizes:["2x6","3x6"]}
 };
 const defaultWidgets = ["profile","achievements","arena-showcase","league-daily-matches","friendly-daily-matches","hall-of-fame","trophy-spotlight","club-progress","player-daily-points","player-live-points","latest-achievement"];
 const preferredSize = key => catalog[key].dimensions ? "1x1" : catalog[key].sizes[0];
 let current = null, draft, selectedWidget = "", settings = {}, settingsLoaded = false, layoutRevision = null, layoutUsername = "", previewMode = false, playerDataPromise = null;

 const desktopColumns=8;
 const footprint=item=>item.size.split('x').map(Number);
 function fits(item,x,y,placements){
  const [width,height]=footprint(item);
  if(x<0||y<0||x+width>desktopColumns||y+height>200)return false;
  return placements.every(other=>{
   if(other.key===item.key)return true;
   const [w,h]=footprint(other);
   return x+width<=other.x||other.x+w<=x||y+height<=other.y||other.y+h<=y;
  });
 }
 function firstSpace(item,placements){
  for(let y=0;;y++){
   for(let x=0;x<desktopColumns;x++)if(fits(item,x,y,placements))return {x,y};
  }
 }
 function defaultLayout(){
  const placements=[];
  for(const key of defaultWidgets){
   if(settings[key]?.enabled===false)continue;
   const item={key,size:preferredSize(key)};
   placements.push({...item,...firstSpace(item,placements)});
  }
  return placements;
 }
 const layout=()=>current ?? defaultLayout();

 function validLayout(saved) {
  if (!Array.isArray(saved)) return null;
  const placements=[];
  for (const item of saved) {
   const validSize=item&&Object.hasOwn(catalog,item.key)&&(
    catalog[item.key].dimensions ? /^([1-8])x([1-9]|1\d|20)$/.test(item.size) : catalog[item.key].sizes.includes(item.size)
   );
   if (!validSize||!Number.isInteger(item.x)||!Number.isInteger(item.y)||item.y>200||placements.some(other=>other.key===item.key)||!fits(item,item.x,item.y,placements)) return null;
   placements.push({key:item.key,size:item.size,x:item.x,y:item.y});
  }
  return placements;
 }
 async function loadUserLayout() {
  try {
   await window.P2K_REAL_OAUTH_READY;
   const session=window.P2K_AUTH?.getSession?.();
   if (window.P2K_AUTH?.mode === "real-oauth" && session?.username) layoutUsername=String(session.username).toLowerCase();
   const url=new URL("server/widgets/public/api.php?action=dashboard-layout&ui=v3",location.href);
   const response=await fetch(url,{credentials:"same-origin",cache:"no-store",headers:{Accept:"application/json"}});
   const payload=await response.json().catch(()=>({}));
   if (!response.ok||payload?.ok!==true) throw new Error(payload?.error?.message||"Could not load your saved layout.");
   layoutUsername=String(payload.username||session?.username||"").toLowerCase();
   layoutRevision=payload.revision;
   previewMode=payload.preview===true;
   current=validLayout(payload.layout);
  } catch(error) { console.warn("P2K Dashboard v4 layout:",error.message); }
 }
 async function saveUserLayout(layout) {
  if(!layoutUsername)throw new Error("Sign in with Chess.com to save your dashboard layout.");
  if(!Number.isInteger(layoutRevision))throw new Error("Your saved layout could not be loaded. Reopen the editor to retry.");
  const csrf=String(window.P2K_AUTH?.getCsrf?.()||"");
  if(!csrf)throw new Error("Your Chess.com session needs to be refreshed before saving.");
  const url=new URL("server/widgets/public/api.php?action=dashboard-layout&ui=v3",location.href);
  const response=await fetch(url,{method:"POST",credentials:"same-origin",cache:"no-store",headers:{Accept:"application/json","Content-Type":"application/json","X-P2K-OAuth-CSRF":csrf},body:JSON.stringify({revision:layoutRevision,layout})});
  const payload=await response.json().catch(()=>({}));
  if(!response.ok||payload?.ok!==true)throw new Error(payload?.error?.message||"Could not save your dashboard layout.");
  layoutRevision=Number(payload.revision)||layoutRevision+1;
 }

 function widgetFrame(item) {
  const showcase = ["arena-showcase","league-daily-matches","friendly-daily-matches"].includes(item.key);
  const url = new URL(showcase ? "server/events-showcase/public/embed-card.php" : "server/widgets/public/embed.php", location.href);
  url.searchParams.set("ui", "v3");
  url.searchParams.set("theme", settings[item.key]?.theme || "auto");
  if (showcase) {
   const section=item.key==="arena-showcase"?"arenas":item.key==="league-daily-matches"?"league":"friendly";
   url.searchParams.set("surface","dashboard");
   url.searchParams.set("section",section);
   url.searchParams.set("columns",String(footprint(item)[0]));
   url.searchParams.set("rows",String(footprint(item)[1]));
  } else {
   url.searchParams.set("widget",item.key);
   url.searchParams.set("size",item.size);
  }
  const frame = document.createElement("iframe");
  frame.title = settings[item.key]?.title || catalog[item.key].title;
  frame.loading = "lazy";
  frame.src = url.href;
  return frame;
 }

 async function loadPlayerData(){
  if(playerDataPromise)return playerDataPromise;
  playerDataPromise=(async()=>{
   await window.P2K_REAL_OAUTH_READY;
   if(window.P2K_AUTH?.mode!=="real-oauth"||!window.P2K_AUTH?.getSession?.()?.username)throw new Error("Sign in with Chess.com to see your player widgets.");
   const url=new URL("server/widgets/public/api.php?action=player-dashboard&ui=v3",location.href);
   const response=await fetch(url,{credentials:"same-origin",cache:"no-store",headers:{Accept:"application/json"}});
   const payload=await response.json().catch(()=>({}));
   if(!response.ok||payload?.ok!==true)throw new Error(payload?.error?.message||"Player data is temporarily unavailable.");
   return payload;
  })().catch(error=>{playerDataPromise=null;throw error;});
  return playerDataPromise;
 }
 function progressSvg(rows,live){
  const clean=(rows||[]).filter(row=>Number.isFinite(Number(row.cumulative))&&Number.isFinite(Date.parse(row.day)));
  if(clean.length<2)return '<div class="v3-player-empty">Not enough dated history for a trend yet.</div>';
  const width=270,height=110,pad=4,values=clean.map(row=>Number(row.cumulative)),low=Math.min(...values),high=Math.max(...values),span=Math.max(1,high-low);
  const points=values.map((value,index)=>[pad+index*(width-pad*2)/(values.length-1),height-pad-(value-low)/span*(height-pad*2)]);
  const line=points.map((point,index)=>(index?'L':'M')+point[0].toFixed(1)+' '+point[1].toFixed(1)).join(' ');
  const area=line+' L'+points.at(-1)[0].toFixed(1)+' '+(height-pad)+' L'+points[0][0].toFixed(1)+' '+(height-pad)+' Z';
  return '<svg class="v3-player-chart" viewBox="0 0 '+width+' '+height+'" preserveAspectRatio="none" role="img" aria-label="'+(live?'Live arena':'Daily match')+' points progression"><path class="v3-player-area" d="'+area+'"/><path class="v3-player-path" d="'+line+'"/></svg>';
 }
 function playerWidget(item){
  const card=document.createElement('section');card.className='v3-player-widget';card.dataset.playerWidget=item.key;
  card.setAttribute('aria-live','polite');card.innerHTML='<div class="v3-player-loading">Loading player data…</div>';
  loadPlayerData().then(payload=>{
   const player=payload.player||{},live=item.key==='player-live-points',latest=item.key==='latest-achievement';
   if(latest){
    const earned=Array.isArray(player.achievements)?player.achievements:[];
    const time=value=>{const raw=String(value||'').trim();if(!raw)return 0;const normalized=/^\d{4}-\d{2}-\d{2}$/.test(raw)?raw+'T00:00:00Z':/^\d{4}-\d{2}-\d{2} \d/.test(raw)?raw.replace(' ','T')+'Z':raw;const parsed=Date.parse(normalized);return Number.isFinite(parsed)?parsed:0;};
    const dated=earned.map(a=>({...a,_date:a.earned_at||a.first_recorded_at||null,_timestamp:time(a.earned_at||a.first_recorded_at)})).sort((a,b)=>b._timestamp-a._timestamp);
    const [columns,rows]=footprint(item),limit=columns*rows;
    const display=dated.slice(0,limit);
    if(!display.length){card.innerHTML='<div class="v3-player-empty">No earned achievements are available yet.</div>';return;}
    card.classList.add('v3-achievement-grid');
    card.style.setProperty('--achievement-columns',columns);
    card.style.setProperty('--achievement-rows',rows);
    card.innerHTML=display.map(achievement=>{
     const image=String(achievement.miniature||achievement.thumbnail||achievement.icon||achievement.image||'');
     const imageUrl=image?new URL(image.replace(/^\//,''),location.href).href:'';
     const date=achievement._date||'';
     const label=achievement.name||achievement.title||achievement.label||'Achievement';
     const formatted=time(date)?new Intl.DateTimeFormat(undefined,{dateStyle:'medium'}).format(new Date(time(date))):'Date unavailable';
     return '<article class="v3-achievement-square">'+(imageUrl?'<img src="'+esc(imageUrl)+'" alt="'+esc(label)+'" loading="lazy">':'<div class="v3-achievement-art-fallback" aria-hidden="true">🏅</div>')+'<strong title="'+esc(label)+'">'+esc(label)+'</strong><time>'+esc(formatted)+'</time></article>';
    }).join('');
    return;
   }
   const rows=live?(payload.live_progression||[]):(payload.daily_progression||[]);
   const current=live?Number(player.live?.points||0):Number(player.points||0),stats=live?(player.live||{}):player;
   const compact=item.size==='1x1';
   const metrics=[['W',stats.wins],['D',stats.draws],['L',stats.losses],['Games',stats.games]].filter((entry,index)=>entry[1]!==null&&entry[1]!==undefined&&(index<3||item.size==='3x2'));
   card.innerHTML='<div class="v3-player-chart-head"><span>'+esc(live?'Live points':'Daily points')+'</span><strong>'+esc(Number.isFinite(current)?current.toLocaleString(undefined,{maximumFractionDigits:1}):'—')+'</strong></div>'+progressSvg(rows,live)+(compact?'':'<div class="v3-player-metrics">'+metrics.map(([label,value])=>'<div><strong>'+esc(Number(value).toLocaleString())+'</strong><span>'+esc(label)+'</span></div>').join('')+'</div>');
  }).catch(error=>{card.innerHTML='<p class="v3-player-empty">'+esc(error.message||'Player data is temporarily unavailable.')+'</p>';});
  return card;
 }

 function render() {
  if(window.P2K_AUTH?.mode!=="real-oauth"||!window.P2K_AUTH?.getSession?.()?.username)return;
  const grid = $("p2k-v3-grid");
  const parking = $("p2k-v3-parking");
  const focus = document.activeElement;
  parking.append(profile,achievements);
  const items = [...layout()].filter(item=>settings[item.key]?.enabled!==false)
    .sort((a,b)=>a.y-b.y||a.x-b.x);
  const fragment = document.createDocumentFragment();
  for (const item of items) {
   const [columns,rows] = footprint(item);
   const tile = document.createElement("div");
   tile.className = "v3-tile";
   tile.dataset.widget = item.key;
   tile.style.setProperty("--span",columns);
   tile.style.setProperty("--rows",rows);
   tile.style.setProperty("--start-col",item.x+1);
   tile.style.setProperty("--start-row",item.y+1);
   tile.dataset.size = item.size;
   if (item.key === "profile") tile.append(profile);
   else if (item.key === "achievements") {
    tile.classList.add("dashboard-card");
    const hint = document.createElement("p");
    hint.className = "v3-achievement-hint";
    hint.textContent = "Sign in to see your achievement challenges.";
    tile.append(hint,achievements);
    tile.classList.add("v3-achievements-compact");
   } else if (["player-daily-points","player-live-points","latest-achievement"].includes(item.key)) {
    tile.append(playerWidget(item));
   } else if (settingsLoaded) tile.append(widgetFrame(item));
   else tile.textContent = "Loading widget…";
   fragment.append(tile);
  }
  grid.replaceChildren(fragment);
  if (focus?.isConnected && host.contains(focus)) focus.focus();
 }
 function drawPlan(message){
  const grid=$('p2k-v3-placement-grid');
  const cell=Math.floor((grid.clientWidth-28)/desktopColumns);
  grid.style.setProperty('--placement-cell',Math.max(28,cell)+'px');
  const selected=draft.find(item=>item.key===selectedWidget);
  const rows=Math.max(5,...draft.map(item=>item.y+footprint(item)[1]))+1;
  const widgetsByAnchor=new Map(draft.map(item=>[item.x+','+item.y,item]));
  let output='';
  for(let y=0;y<rows;y++){
   for(let x=0;x<desktopColumns;x++){
    const item=widgetsByAnchor.get(x+','+y);
    if(item){
     const [w,h]=footprint(item);
     output+='<button type="button" class="grid-widget" data-place-widget="'+item.key+'" aria-pressed="'+(item===selected)+'" aria-label="'+esc(catalog[item.key].title)+', '+w+' by '+h+', column '+(x+1)+', row '+(y+1)+'" style="grid-column:'+(x+1)+' / span '+w+';grid-row:'+(y+1)+' / span '+h+'">'+esc(catalog[item.key].title)+'</button>';
    }
    const available=selected&&fits(selected,x,y,draft)&&!draft.some(placed=>{
     const [w,h]=footprint(placed);
     return x>=placed.x&&x<placed.x+w&&y>=placed.y&&y<placed.y+h;
    });
    output+='<button type="button" class="grid-cell" data-x="'+x+'" data-y="'+y+'" style="grid-column:'+(x+1)+';grid-row:'+(y+1)+'" aria-label="Column '+(x+1)+', row '+(y+1)+'" '+(available?'':'disabled')+'></button>';
   }
  }
  grid.innerHTML=output;
  $('p2k-v3-placement-status').textContent=message||(selected?'Place '+catalog[selected.key].title+' in a highlighted cell.':'Select a widget to move it.');
 }
 function options(){
  $('p2k-v3-widget-options').innerHTML=Object.entries(catalog).filter(([key])=>settings[key]?.enabled!==false).map(([key,config])=>{
   const item=draft.find(entry=>entry.key===key);
   let sizeControl='';
   if(config.dimensions){
    const [w,h]=footprint(item||{size:preferredSize(key)});
    sizeControl='<label class="dimension-label">Cols <select data-dimension-control="'+key+':width" '+(!item?'disabled':'')+'>'+Array.from({length:8},(_,i)=>i+1).map(n=>'<option value="'+n+'" '+(w===n?'selected':'')+'>'+n+'</option>').join('')+'</select></label><label class="dimension-label">Rows <select data-dimension-control="'+key+':height" '+(!item?'disabled':'')+'>'+Array.from({length:20},(_,i)=>i+1).map(n=>'<option value="'+n+'" '+(h===n?'selected':'')+'>'+n+'</option>').join('')+'</select></label>';
   }else{
    sizeControl='<select data-size-control="'+key+'" aria-label="Size for '+config.title+'" '+(!item||config.sizes.length===1?'disabled':'')+'>'+config.sizes.map(size=>'<option '+((item?.size||preferredSize(key))===size?'selected':'')+'>'+size+'</option>').join('')+'</select>';
   }
   return '<div class="config-row"><label><input type="checkbox" data-enable="'+key+'" '+(item?'checked':'')+'>'+config.title+'</label>'+sizeControl+'<button class="widget-button" type="button" data-select-widget="'+key+'" '+(item?'':'disabled')+'>Place</button></div>';
  }).join('');
 }
 function chooseWidget(key){
  selectedWidget=key;
  drawPlan();
 }
 function moveWidget(key,x,y){
  const item=draft.find(entry=>entry.key===key);
  if(!item||!fits(item,x,y,draft))return false;
  Object.assign(item,{x,y});
  drawPlan(catalog[key].title+' placed at column '+(x+1)+', row '+(y+1)+'.');
  return true;
 }
 $('p2k-v3-customize').onclick=async()=>{
  const button = $('p2k-v3-customize');
  if (layoutRevision === null && layoutUsername) {
   button.disabled = true;
   try { await loadUserLayout(); } finally { button.disabled = false; }
  }
  draft=layout().filter(item=>settings[item.key]?.enabled!==false).map(item=>({...item}));
  selectedWidget='';
  options();
  $('p2k-v3-layout-dialog').returnValue='';
  $('p2k-v3-layout-dialog').showModal();
  drawPlan(!layoutUsername&&!previewMode?'Sign in to save this layout; you can still arrange widgets here.':'');
 };
 $('p2k-v3-reset-layout').onclick=()=>{draft=defaultLayout();selectedWidget='';options();drawPlan('Default layout restored.')};
 $('p2k-v3-layout-dialog').querySelector('form').addEventListener('submit',async event=>{
  if(event.submitter?.value!=='save')return;
  event.preventDefault();
  const saveButton=event.submitter;saveButton.disabled=true;
  if(previewMode){current=draft.map(item=>({...item}));render();$('p2k-v3-layout-dialog').close('preview');saveButton.disabled=false;return;}
  $('p2k-v3-placement-status').textContent='Saving your layout…';
  try{await saveUserLayout(draft);current=draft.map(item=>({...item}));render();$('p2k-v3-layout-dialog').close('saved');}
  catch(error){$('p2k-v3-placement-status').textContent=error.message||'Unable to save your layout.';}
  finally{saveButton.disabled=false;}
 });
 $('p2k-v3-widget-options').addEventListener('change',event=>{
  const {enable,sizeControl}=event.target.dataset;
  if(enable){
   if(event.target.checked){
    const item={key:enable,size:preferredSize(enable)};
    draft.push({...item,...firstSpace(item,draft)});
    selectedWidget=enable;
   }else{
    draft=draft.filter(item=>item.key!==enable);
    if(selectedWidget===enable)selectedWidget='';
   }
   options();
   drawPlan();
   document.querySelector('[data-enable="'+enable+'"]').focus();
  }
  if(sizeControl){
   const item=draft.find(entry=>entry.key===sizeControl);
   item.size=event.target.value;
   const moved=!fits(item,item.x,item.y,draft);
   if(moved)Object.assign(item,firstSpace(item,draft));
   selectedWidget=sizeControl;
   drawPlan(moved?'Moved '+catalog[sizeControl].title+' to the first space that fits.':'');
  }
  const dimensionControl=event.target.dataset.dimensionControl;
  if(dimensionControl){
   const [key,axis]=dimensionControl.split(':');const item=draft.find(entry=>entry.key===key);if(!item)return;
   const [w,h]=footprint(item);item.size=(axis==='width'?event.target.value:w)+'x'+(axis==='height'?event.target.value:h);
   const moved=!fits(item,item.x,item.y,draft);if(moved)Object.assign(item,firstSpace(item,draft));
   selectedWidget=key;options();drawPlan(moved?'Moved '+catalog[key].title+' to the first space that fits.':'');
  }
 });
 $('p2k-v3-widget-options').addEventListener('click',event=>{
  const key=event.target.dataset.selectWidget;
  if(!key)return;
  chooseWidget(key);
  $('p2k-v3-placement-grid').querySelector('[data-place-widget="'+key+'"]').focus();
 });
 $('p2k-v3-placement-grid').addEventListener('click',event=>{
  if(suppressPlacementClick)return;
  const button=event.target.closest('button');
  if(!button)return;
  const {placeWidget,x,y}=button.dataset;
  if(placeWidget)chooseWidget(placeWidget);
  else if(x!==undefined)moveWidget(selectedWidget,Number(x),Number(y));
  $('p2k-v3-placement-grid').querySelector('[data-place-widget="'+selectedWidget+'"]')?.focus();
 });
 const placementGrid=$('p2k-v3-placement-grid');
 let drag=null, suppressPlacementClick=false;
 function dropCell(event){
  const rect=placementGrid.getBoundingClientRect();
  const x=Math.floor((event.clientX-rect.left)/(rect.width+4)*desktopColumns);
  const cell=parseFloat(getComputedStyle(placementGrid).gridAutoRows)||34;
  const y=Math.floor((event.clientY-rect.top)/(cell+4));
  return {x,y};
 }
 placementGrid.addEventListener('pointerdown',event=>{
  const block=event.target.closest('[data-place-widget]');
  if(!block||event.button!==0)return;
  drag={key:block.dataset.placeWidget,id:event.pointerId,left:event.clientX,top:event.clientY,moving:false};
  block.setPointerCapture(event.pointerId);
 });
 placementGrid.addEventListener('pointermove',event=>{
  if(!drag||drag.id!==event.pointerId)return;
  if(Math.hypot(event.clientX-drag.left,event.clientY-drag.top)>7)drag.moving=true;
  if(!drag.moving)return;
  const item=draft.find(entry=>entry.key===drag.key);
  const {x,y}=dropCell(event);
  placementGrid.querySelector('.is-drop-target')?.classList.remove('is-drop-target');
  if(fits(item,x,y,draft))placementGrid.querySelector('[data-x="'+x+'"][data-y="'+y+'"]')?.classList.add('is-drop-target');
 });
 placementGrid.addEventListener('pointerup',event=>{
  if(!drag||drag.id!==event.pointerId)return;
  const {key,moving}=drag;
  drag=null;
  if(!moving)return;
  suppressPlacementClick=true;
  setTimeout(()=>{suppressPlacementClick=false},0);
  selectedWidget=key;
  const {x,y}=dropCell(event);
  if(!moveWidget(key,x,y))drawPlan('That position is occupied or outside the grid.');
 });
 placementGrid.addEventListener('pointercancel',()=>{
  drag=null;
  placementGrid.querySelector('.is-drop-target')?.classList.remove('is-drop-target');
 });

 render();
 const config = new URL("server/widgets/public/api.php?action=dashboard-config&ui=v3", location.href);
 fetch(config,{credentials:"same-origin",headers:{Accept:"application/json"}})
  .then(async response=>{
   if(!response.ok)throw new Error("Widget configuration is temporarily unavailable.");
   settings = (await response.json()).widgets || {};
  })
  .catch(error=>console.warn("P2K Dashboard v4:",error.message))
  .finally(async()=>{settingsLoaded=true;await loadUserLayout();$("p2k-v3-customize").disabled=false;render()});
}

// Guests use the shared fixed showcase and never load the private layout.
let mounted=false;
const start=()=>{
 const member=window.P2K_AUTH?.mode==="real-oauth"&&Boolean(window.P2K_AUTH?.getSession?.()?.username);
 if(member&&!mounted){mounted=true;mount();}
 else if(!member&&mounted){
  // The configurable grid moved the original personal DOM. On logout discard
  // its browsing contexts immediately and reconstruct the guest shell cleanly.
  const host=document.querySelector(".dashboard-v3");
  if(host){host.hidden=true;host.querySelectorAll("iframe").forEach(frame=>frame.remove());}
  location.reload();
 }
};
const initialize=()=>{
 window.addEventListener("p2k-auth-change",start);
 Promise.resolve(window.P2K_REAL_OAUTH_READY).then(start,start);
};
if(document.readyState==="loading")document.addEventListener("DOMContentLoaded",initialize,{once:true});
else initialize();
})();
