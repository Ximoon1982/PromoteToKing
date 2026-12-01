/* Optional Dashboard v3. The shared dashboard keeps ownership of account and match workflows. */
(() => {
"use strict";
if (new URLSearchParams(location.search).get("ui") !== "v3") return;

function mount() {
 const panel = document.getElementById("publicDashboardPanel");
 const original = panel?.querySelector(".dashboard-primary-grid");
 const profile = original?.querySelector(".dashboard-personal-card");
 const achievements = profile?.querySelector("#personalizedHome");
 const achievementHome = achievements?.parentElement;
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
   <p>Drag a widget or select it and choose a highlighted cell. The grid previews the desktop layout.</p>
   <div id="p2k-v3-placement-grid" class="placement-grid" role="group" aria-label="Desktop widget placement"></div>
   <p id="p2k-v3-placement-status" class="placement-status" role="status"></p>
   <div id="p2k-v3-widget-options"></div>
   <menu><button class="dashboard-button" id="p2k-v3-reset-layout" type="button">Reset</button><button class="dashboard-button" value="cancel">Cancel</button><button class="dashboard-button dashboard-button-primary" value="save">Apply</button></menu>
  </form>
 </dialog>`;
 original.before(host);
 original.hidden = true;

 const $ = id => document.getElementById(id);
 const esc = value => String(value ?? "").replace(/[&<>"']/g, char => ({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;"})[char]);
 const catalog = {
  profile:{title:"Member Profile",sizes:["3x4","3x3","2x3"]},
  "match-showcase":{title:"Upcoming Match Showcase",sizes:["5x2","6x2","4x2","3x2"]},
  "hall-of-fame":{title:"Hall of Fame",sizes:["2x3","2x4"]},
  "trophy-spotlight":{title:"Trophy Spotlight",sizes:["2x3","2x2","2x4"]},
  "club-progress":{title:"Club Progress",sizes:["2x3","2x2","4x4"]},
  achievements:{title:"Achievements & challenges",sizes:["2x2","2x3"]},
  "club-pulse":{title:"Club Points",sizes:["2x3","2x4"]},
  "recruitment-radar":{title:"Recruitment Radar",sizes:["2x5","3x5"]},
  "rivalry-spotlight":{title:"Rivalry Spotlight",sizes:["2x4","3x4"]},
  "around-the-world":{title:"P2K Around the World",sizes:["2x6","3x6"]},
  "player-spotlight":{title:"Player Spotlight",sizes:["2x6","3x6"]},
  "tournament-winners":{title:"Tournament Winners",sizes:["2x8","3x8"]},
  competition:{title:"Competition",sizes:["2x4","3x4"]},
  administrator:{title:"Club Operations",sizes:["2x6","3x6"]}
 };
 const defaultWidgets = ["profile","match-showcase","hall-of-fame","trophy-spotlight","club-progress"];
 const preferredSize = key => catalog[key].sizes[0];
 const preferenceKey = "p2k.dashboard.v3.layout";
 let current = null, draft, selectedWidget = "", settings = {}, settingsLoaded = false;

 const desktopColumns=8;
 const footprint=item=>item.size.split('x').map(Number);
 function fits(item,x,y,placements){
  const [width,height]=footprint(item);
  if(x<0||y<0||x+width>desktopColumns)return false;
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

 function loadPreferences() {
  try {
   const saved = JSON.parse(localStorage.getItem(preferenceKey));
   if (!Array.isArray(saved)) return;
   const placements = [];
   for (const item of saved) {
    if (!item || !Object.hasOwn(catalog, item.key) || !catalog[item.key].sizes.includes(item.size) ||
        !Number.isInteger(item.x) || !Number.isInteger(item.y) || item.y > 200 ||
        placements.some(other => other.key === item.key) || !fits(item,item.x,item.y,placements)) return;
    placements.push(item);
   }
   current = placements;
  } catch { /* Storage is optional. */ }
 }
 const persist = () => {
  try { localStorage.setItem(preferenceKey, JSON.stringify(current)); } catch { /* Storage is optional. */ }
 };

 function widgetFrame(item) {
  const showcase = item.key === "match-showcase";
  const url = new URL(showcase ? "server/events-showcase/public/embed-card.php" : "server/widgets/public/embed.php", location.href);
  url.searchParams.set("ui", "v3");
  url.searchParams.set("theme", settings[item.key]?.theme || "auto");
  if (showcase) {
   url.searchParams.set("surface","dashboard");
   url.searchParams.set("columns",String(footprint(item)[0]));
  } else {
   url.searchParams.set("widget",item.key);
  }
  const frame = document.createElement("iframe");
  frame.title = settings[item.key]?.title || catalog[item.key].title;
  frame.loading = "lazy";
  frame.src = url.href;
  return frame;
 }

 function render() {
  const grid = $("p2k-v3-grid");
  const parking = $("p2k-v3-parking");
  const focus = document.activeElement;
  achievementHome.append(achievements);
  parking.append(profile);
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
    const title = document.createElement("h3");
    title.textContent = catalog.achievements.title;
    const hint = document.createElement("p");
    hint.className = "v3-achievement-hint";
    hint.textContent = "Sign in to see your achievement challenges.";
    tile.append(title,hint,achievements);
   } else if (settingsLoaded) tile.append(widgetFrame(item));
   else tile.textContent = "Loading widget…";
   fragment.append(tile);
  }
  grid.replaceChildren(fragment);
  if (focus?.isConnected && host.contains(focus)) focus.focus();
 }
 function drawPlan(message){
  const grid=$('p2k-v3-placement-grid');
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
   return '<div class="config-row"><label><input type="checkbox" data-enable="'+key+'" '+(item?'checked':'')+'>'+config.title+'</label><select data-size-control="'+key+'" aria-label="Size for '+config.title+'" '+(!item||config.sizes.length===1?'disabled':'')+'>'+config.sizes.map(size=>'<option '+((item?.size||preferredSize(key))===size?'selected':'')+'>'+size+'</option>').join('')+'</select><button class="widget-button" type="button" data-select-widget="'+key+'" '+(item?'':'disabled')+'>Place</button></div>';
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
 $('p2k-v3-customize').onclick=()=>{
  draft=layout().filter(item=>settings[item.key]?.enabled!==false).map(item=>({...item}));
  selectedWidget='';
  options();
  drawPlan();
  $('p2k-v3-layout-dialog').returnValue='';
  $('p2k-v3-layout-dialog').showModal();
 };
 $('p2k-v3-reset-layout').onclick=()=>{draft=defaultLayout();selectedWidget='';options();drawPlan('Default layout restored.')};
 $('p2k-v3-layout-dialog').addEventListener('close',()=>{if($('p2k-v3-layout-dialog').returnValue==='save'){current=draft;persist();render()}});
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
  const y=Math.floor((event.clientY-rect.top)/38);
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

 loadPreferences();
 render();
 const config = new URL("server/widgets/public/api.php?action=dashboard-config&ui=v3", location.href);
 fetch(config,{credentials:"same-origin",headers:{Accept:"application/json"}})
  .then(async response=>{
   if(!response.ok)throw new Error("Widget configuration is temporarily unavailable.");
   settings = (await response.json()).widgets || {};
  })
  .catch(error=>console.warn("P2K Dashboard v3:",error.message))
  .finally(()=>{settingsLoaded=true;$("p2k-v3-customize").disabled=false;render()});
}

if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", mount, {once:true});
else mount();
})();
