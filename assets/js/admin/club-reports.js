(() => {
"use strict";
const $=id=>document.getElementById(id),endpoint="/server/team-points/public/club-reports.php";
let report=null,order=[],busy=false,stop=false,dirty=false,previewMode=false,charts=[],trophyImages=[],previewTimer=0;const previewReports=new Map();
const node=(tag,value)=>{const e=document.createElement(tag);if(value!==undefined&&value!==null)e.textContent=String(value);return e;};
function publicationHeading(tag,value){const h=node(tag,value);h.setAttribute("style","border-bottom:"+(tag==="h1"?"3":"2")+"px solid #f6b73c;padding-bottom:5px;margin:12px 0 8px;color:inherit");return h;}
// Allow only P2K's existing static rank artwork. No profile hyperlinks or HTML injection.
function nameList(list){
 const block=node("div");block.setAttribute("style","margin:10px 0;max-width:100%;overflow-wrap:anywhere");
 const p=node("p");p.setAttribute("style","margin:4px 0 10px;line-height:1.55");
 const art=String(list.artwork||"");
 if(/^https:\/\/www\.promotetoking\.org\/assets\/images\/(?:ranks|live-ranks)\/[A-Za-z0-9_]+\.png$/.test(art)){
  const img=node("img");img.src=art;img.alt=list.title;img.width=56;img.setAttribute("style","width:56px;max-width:100%;height:auto;vertical-align:middle;margin:0 10px 4px 0");
  p.append(img);
 }
 p.append(node("strong",list.title));
 block.append(p,node("p",(list.names||[]).join(", ")||"No eligible candidates."));
 return block;
}
function publicationVisible(key,s,e){return !!e?.enabled&&(!["daily-promotions","live-promotions"].includes(key)||s.state!=="ready"||!!String(e.note||"").trim()||!!s.data?.name_lists?.length);}
const button=(name,fn)=>{const b=node("button",name);b.type="button";b.addEventListener("click",fn);return b;};
const status=(message,error=false)=>{$("crgStatus").textContent=message;$("crgStatus").className=error?"crg-error":"";};
async function remote(action,method="GET",body=null,params={}){
 const client=window.P2K_TEAM_POINTS_CLIENT;if(!client)throw Error("Administrator client unavailable.");
 return client.endpointRequest(endpoint,{action,method,body,params,requestKind:"club-reports",timeoutMs:90000,serverTrafficClass:"foreground"});
}
async function request(action,method="GET",body=null,params={}){
 if(!previewMode)return remote(action,method,body,params);
 if(action==="list")return {preview:true,reports:[...previewReports.values()].map(r=>({id:r.id,title:r.title,updated_at:r.updated_at}))};
 if(action==="get"){const r=previewReports.get(params.id);if(!r)throw Error("Preview draft unavailable.");return {report:structuredClone(r)};}
 if(action==="create"){const r=(await remote("preview-template","GET",null,body)).report;previewReports.set(r.id,structuredClone(r));return {report:r};}
 const r=structuredClone(previewReports.get(body.id));if(!r||r.revision!==body.revision)throw Error("Preview draft changed.");
 if(action==="save"){r.title=body.title;r.order=body.order;for(const [k,v] of Object.entries(body.sections))Object.assign(r.sections[k],v);}
 else if(action==="generate"){const s=r.sections[body.section];try{const data=await remote("preview-section","GET",null,{type:r.period.type,year:r.period.year,number:r.period.number,eligibility:r.eligibility,section:body.section});s.data=data.data;s.duration_seconds=data.duration_seconds;s.state="ready";s.error=null;s.generated_at=new Date().toISOString();if(body.section==="recruitment")s.selected=s.selected.filter(id=>s.data.candidates.some(m=>m.id===id));}catch(e){s.state="failed";s.error=e.message;}}
 else throw Error("Unsupported preview action.");
 r.revision++;r.updated_at=new Date().toISOString();previewReports.set(r.id,structuredClone(r));return {report:r};
}
let exporting=false,exportRefreshing=false;
const exportButtons=["crgCopyHTML","crgCopyRich","crgCopyImages","crgDownload","crgZip"];
function pendingSections(d=draft()){return report?order.filter(k=>d.sections[k]?.enabled&&report.sections[k].mode!=="manual"&&report.sections[k].state!=="ready"):[];}
function blockedSections(d=draft()){return report?["daily","arena","tournaments","achievements","daily-promotions","live-promotions"].filter(k=>d.sections[k]?.enabled&&report.sections[k]?.state!=="ready"):[];}
function exportStatus(message,error=false){const el=$("crgExportStatus");el.textContent=message;el.classList.toggle("crg-error",error);}
function syncExportControls(d=draft()){
 const blocked=blockedSections(d),pending=pendingSections(d),running=busy||exporting;
 for(const id of exportButtons){const b=$(id);b.disabled=running||!report||blocked.length>0;b.setAttribute("aria-describedby","crgExportWarning crgExportStatus");}
 const refresh=$("crgRefreshExport");refresh.hidden=pending.length===0;refresh.disabled=running||pending.length===0;
 $("crgStopExport").hidden=!exportRefreshing;$("crgStopExport").disabled=!busy||stop;
 const warning=$("crgExportWarning");warning.classList.toggle("crg-error",blocked.length>0);
 const list=keys=>keys.map(k=>d.sections[k].title).join(", ");
 warning.textContent=blocked.length?"Export blocked — refresh required: "+list(blocked)+". Use Refresh pending sections below, or disable these sections in the draft.":pending.length?"Export available, but these sections are incomplete: "+list(pending)+". Refresh them before final publication.":"All enabled sections are ready. PNG charts can be uploaded separately to Chess.com.";
}
const setBusy=v=>{busy=v;document.querySelectorAll(".crg button,.crg input,.crg select,.crg textarea").forEach(e=>{e.disabled=v;});$("crgStop").disabled=!v;$("crgRefresh").disabled=v;syncExportControls();};
const safeURL=value=>{try{const u=new URL(String(value));return u.protocol==="https:"&&!u.username&&!u.password?u.href:null;}catch{return null;}};
function cell(value){const td=node("td");if(value&&typeof value==="object"){const href=safeURL(value.url);if(href){const a=node("a",value.text);a.href=href;td.append(a);}else td.textContent=value.text||"";}else td.textContent=value===null||value===undefined?"—":String(value);return td;}
// DMA publication structure with P2K's gold accent and warm row separators,
// a ten-row first table and native details/summary for the remainder.
// Unlike DMA's wide analytics tables, CRG always uses the same fixed-width columns.
function tableColumns(columns,rows){
 const textHead=/^(player|club|match|arena|league|tournament|award|description|achievement|metric|indicator|event|outcome|rules|country code|rating band|date precision|next modeled overtake)$/i;
 const numericHead=/^(#|rank|points|w|d|l|wins|draws|losses|net wins|games|arenas|podiums|best finish|boards|matches|known points|unfinalized|club points|members|count|unlocks|gold|silver|bronze|change|selected period|previous calendar period|value|p2k players)$/i;
 const specs=columns.map((name,i)=>{
  const title=String(name),values=rows.map(r=>r[i]).filter(v=>v!=null&&v!=="");
  const linked=values.some(v=>typeof v==="object"&&v!==null);
  const number=values.length>0&&values.every(v=>typeof v==="number"||typeof v==="string"&&/^-?\d+(?:[.,]\d+)*%?$/.test(v));
  const short=/^(#|rank|w|d|l)$/i.test(title);
  const date=/date|finished|snapshot|month/i.test(title)&&!/^date precision$/i.test(title);
  const words=linked||textHead.test(title)||(!number&&!numericHead.test(title)&&!date);
  let weight=short?.65:linked?3.8:words?2.8:date?1.8:1.35;
  if(/^description$/i.test(title))weight=4.2;
  if(/^gold|silver|bronze$/i.test(title)&&!number){weight=2.2;}
  const min=short?34:linked?150:/^description$/i.test(title)?170:words?110:date?94:60;
  return {weight,min,align:short?"center":number?"right":words||date?"left":"right"};
 });
 const sum=specs.reduce((a,x)=>a+x.weight,0)||1;
 return specs.map(x=>({...x,width:(100*x.weight/sum).toFixed(3)+"%"}));
}
function table(t){
 const wrap=node("div");wrap.className="crg-table-wrap";wrap.setAttribute("style","width:100%;max-width:600px;box-sizing:border-box;margin:8px 0 14px");
 wrap.append(publicationHeading("h3",t.title));const rows=t.rows||[];
 if(!rows.length){wrap.append(node("p","No recorded entries for this selection."));return wrap;}
 const cols=tableColumns(t.columns,rows),minWidth=cols.reduce((sum,c)=>sum+c.min,0);
 const render=part=>{
  const scroll=node("div");scroll.setAttribute("style","display:block;width:100%;max-width:100%;min-width:0;box-sizing:border-box;overflow-x:auto");
  scroll.setAttribute("role","region");scroll.setAttribute("aria-label",t.title+" — scroll horizontally if needed");scroll.setAttribute("tabindex","0");
  const el=node("table");el.setAttribute("width","100%");
  el.setAttribute("style","width:100%;min-width:"+minWidth+"px;max-width:none;table-layout:fixed;border-collapse:collapse;border:0;font-size:13px;line-height:1.35;margin:6px 0;box-sizing:border-box;color:inherit");
  const cg=node("colgroup"),head=node("thead"),tr=node("tr");
  for(let i=0;i<t.columns.length;i++){
   const c=cols[i],col=node("col");col.setAttribute("style","width:"+c.width);cg.append(col);
   const th=node("th",t.columns[i]);th.setAttribute("scope","col");
   th.setAttribute("style","width:"+c.width+";padding:6px 3px;border:0;border-bottom:2px solid #f6b73c;text-align:"+c.align+";vertical-align:bottom;white-space:normal;overflow-wrap:anywhere;word-break:break-word;box-sizing:border-box");
   tr.append(th);
  }
  head.append(tr);const body=node("tbody");
  for(const row of part){
   const r=node("tr");for(let i=0;i<t.columns.length;i++){
    const td=cell(row[i]);td.setAttribute("style","padding:5px 3px;border:0;border-bottom:1px solid #9b876b55;text-align:"+cols[i].align+";vertical-align:top;white-space:normal;overflow-wrap:anywhere;word-break:break-word;box-sizing:border-box");
    r.append(td);
   }body.append(r);
  }
  el.append(cg,head,body);scroll.append(el);return scroll;
 };
 wrap.append(render(rows.slice(0,10)));
 if(rows.length>10){
  const fold=node("details"),summary=node("summary","Show remaining "+(rows.length-10).toLocaleString("en-US")+" entries");
  fold.setAttribute("style","margin:8px 0 12px;max-width:100%;min-width:0");
  summary.setAttribute("style","cursor:pointer;font-weight:bold;overflow-wrap:anywhere");
  fold.append(summary,render(rows.slice(10)));wrap.append(fold);
 }
 return wrap;
}
function noteBlocks(text){const frag=document.createDocumentFragment();for(const line of String(text||"").split(/\r?\n/)){if(!line.trim())continue;const p=node("p");const re=/https:\/\/[^\s<>]+/g;let index=0;for(const m of line.matchAll(re)){p.append(document.createTextNode(line.slice(index,m.index)));const href=safeURL(m[0]);if(href){const a=node("a",m[0]);a.href=href;p.append(a);}else p.append(document.createTextNode(m[0]));index=m.index+m[0].length;}p.append(document.createTextNode(line.slice(index)));frag.append(p);}return frag;}
function draft(){if(!report)return {};const sections={};for(const card of $("crgSections").children){const key=card.dataset.key;sections[key]={title:card.querySelector("[data-field=title]").value,note:card.querySelector("textarea").value,enabled:card.querySelector("[data-field=enabled]").checked};if(key==="recruitment")sections[key].selected=[...card.querySelectorAll("[data-match]:checked")].map(e=>e.dataset.match);}return {id:report.id,revision:report.revision,title:$("crgTitle").value,sections,order:[...order]};}
function markDirty(){dirty=true;exportStatus("");syncExportControls();clearTimeout(previewTimer);previewTimer=setTimeout(renderPreview,180);}
function selectPeriod(){const t=$("crgType").value,s=$("crgNumber"),old=Number(s.value||1);s.replaceChildren();const n=t==="monthly"?12:t==="quarterly"?4:1;for(let i=1;i<=n;i++){const o=node("option",t==="monthly"?new Date(Date.UTC(2020,i-1,1)).toLocaleString("en",{month:"long",timeZone:"UTC"}):t==="quarterly"?"Q"+i:"Full year");o.value=i;s.append(o);}s.value=Math.min(old,n);}
function history(items){const el=$("crgHistory"),old=el.value;el.replaceChildren();if(!items.length){el.append(node("option","No saved reports"));el.firstChild.value="";}else for(const r of items){const o=node("option",r.title+" · "+r.updated_at.slice(0,10));o.value=r.id;el.append(o);}if([...el.options].some(o=>o.value===old))el.value=old;}
async function refresh(){const r=await request("list");previewMode=!!r.preview;history(r.reports||[]);setBusy(false);status(previewMode?"Candidate preview: read-only Green queries and temporary browser drafts. No production draft writes; reload discards preview drafts.":"Ready. Create a draft or reopen a saved report.");}
function render(){
 $("crgEditor").hidden=!report;$("crgOutput").hidden=!report;if(!report)return;
 $("crgTitle").value=report.title;order=[...report.order];$("crgPeriod").textContent=report.period.start+" to "+report.period.cutoff+" UTC · "+report.eligibility+" contributors · revision "+report.revision+(report.period.cutoff<report.period.end?" · partial period":"");
 const host=$("crgSections");host.replaceChildren();
 for(const key of order){
  const s=report.sections[key],card=node("div");card.className="crg-section";card.dataset.key=key;
  const h=node("header"),label=node("label"),cb=node("input"),title=node("input");cb.type="checkbox";cb.checked=s.enabled;cb.dataset.field="enabled";title.type="text";title.value=s.title;title.maxLength=300;title.dataset.field="title";title.setAttribute("aria-label","Section title");label.append(cb,title);h.append(label,node("span",s.mode+" · "+s.state));
  const move=delta=>{const i=order.indexOf(key),j=i+delta;if(j<0||j>=order.length)return;[order[i],order[j]]=[order[j],order[i]];const children=[...host.children];for(const k of order)host.append(children.find(c=>c.dataset.key===k));markDirty();};
  h.append(button("↑",()=>move(-1)),button("↓",()=>move(1)));if(s.mode!=="manual")h.append(button(s.data?"Regenerate":"Generate",()=>generate([key])));card.append(h);
  if(s.generated_at)card.append(node("p","Generated "+s.generated_at+" · "+(s.duration_seconds??0)+" s"));
  if(s.error){const e=node("p",s.error);e.className="crg-error";card.append(e);}
  const note=node("textarea");note.value=s.note;note.maxLength=40000;note.placeholder="Editorial text, objectives, comments or links…";note.setAttribute("aria-label",s.title+" editorial text");card.append(note);
  if(key==="recruitment"){for(const m of s.data?.candidates||[]){const l=node("label");l.className="crg-match";const c=node("input");c.type="checkbox";c.dataset.match=m.id;c.checked=s.selected.includes(m.id);l.append(c,node("span",matchText(m)));card.append(l);}}
  const detail=node("details");detail.append(node("summary","Generated data and source notes"));for(const w of s.data?.warnings||[])detail.append(node("p",w));for(const t of s.data?.tables||[])detail.append(table(t));for(const list of s.data?.name_lists||[])detail.append(nameList(list));if(s.data)card.append(detail);
  card.addEventListener("input",markDirty);host.append(card);
 }
 dirty=false;renderPreview();updateProgress();
}
function matchText(m){return m.name+" · "+m.category+" · "+m.start+" · "+(m.min??"?")+"–"+(m.max??(m.max_known?"open":"?"))+" · "+(m.verified?m.ours+" vs "+m.opponent:"unverified roster");}
function chartCanvas(chart){const c=node("canvas");c.width=1000;c.height=500;const ctx=c.getContext("2d");if(!ctx)return null;ctx.fillStyle="#fff";ctx.fillRect(0,0,c.width,c.height);ctx.fillStyle="#342b21";ctx.font="bold 24px sans-serif";ctx.fillText(chart.title,32,40);const rows=chart.rows||[];if(!rows.length)return null;const top=75,bottom=430,left=80,right=970,max=Math.max(1,...rows.map(r=>Number(r[1])||0));ctx.font="15px sans-serif";ctx.strokeStyle="#d7c6ae";for(let i=0;i<=4;i++){const y=bottom-(bottom-top)*i/4;ctx.beginPath();ctx.moveTo(left,y);ctx.lineTo(right,y);ctx.stroke();ctx.fillText(Math.round(max*i/4).toString(),12,y+5);}const step=(right-left)/rows.length;rows.forEach((r,i)=>{const v=Number(r[1])||0,x=left+i*step+step*.16,h=(bottom-top)*v/max;ctx.fillStyle="#c97c12";ctx.fillRect(x,bottom-h,step*.68,h);ctx.fillStyle="#342b21";ctx.save();ctx.translate(x+step*.28,bottom+8);ctx.rotate(-.5);ctx.textAlign="right";ctx.fillText(String(r[0]),0,18);ctx.restore();});return c;}
function anchor(id){const a=node("a");a.id=id;a.setAttribute("name",id);return a;}
function contents(items){const details=node("details"),summary=node("summary","Table of contents"),ol=node("ol");details.setAttribute("style","margin:12px 0;max-width:100%");summary.setAttribute("style","cursor:pointer;font-weight:bold");ol.setAttribute("style","padding-left:24px;margin:6px 0");for(const [key,title] of items){const li=node("li"),a=node("a",title);a.setAttribute("href","#crg-section-"+key);li.append(a);ol.append(li);}details.append(summary,ol);return details;}
function contentsBack(){const p=node("p"),a=node("a","↑ Table of contents");a.setAttribute("href","#crg-contents");p.setAttribute("style","font-size:12px;text-align:right;margin:8px 0");p.append(a);return p;}
function renderPreview(){
 if(!report)return;const d=draft(),out=$("crgPreview");out.replaceChildren();charts=[];trophyImages=[];out.append(anchor("crg-contents"),publicationHeading("h1",d.title||report.title),node("p",report.period.label+" · "+report.period.start+" to "+report.period.cutoff+" UTC"));const items=order.filter(k=>publicationVisible(k,report.sections[k],d.sections[k])).map(k=>[k,d.sections[k].title]);if(items.length)out.append(contents(items));
 const warnings=[];
 for(const key of order){const s=report.sections[key],e=d.sections[key];if(!publicationVisible(key,s,e))continue;const sect=node("section");sect.append(anchor("crg-section-"+key),publicationHeading("h2",e.title),noteBlocks(e.note));
  if(s.mode!=="manual"&&s.state!=="ready"){warnings.push(e.title);sect.append(node("p",s.data?"Previously generated data; latest generation failed.":"Data not generated or unavailable."));}
  if(key==="recruitment"){for(const m of s.data?.candidates||[]){if(!e.selected?.includes(m.id))continue;const p=node("p"),a=node("a",m.name),url=safeURL(m.url);if(url)a.href=url;p.append(a,document.createTextNode(" — "+matchText(m).slice(m.name.length+3)));sect.append(p);}}
  else {for(const t of s.data?.tables||[])sect.append(table(t));for(const list of s.data?.name_lists||[])sect.append(nameList(list));}
  for(const w of s.data?.warnings||[])sect.append(node("p",w));
  for(const image of s.data?.images||[]){if(!/^\/server\/trophy-gallery\/public\/media\.php\?id=[a-f0-9]{32}$/.test(image.url))continue;const fig=node("figure"),img=node("img");img.src=image.url;img.alt=image.title;img.loading="lazy";img.style.maxWidth="240px";fig.dataset.trophy=String(trophyImages.length);fig.append(img,node("figcaption",image.title));trophyImages.push({url:image.url,title:image.title,name:"trophy-"+(trophyImages.length+1)});sect.append(fig);}
  for(const chart of s.data?.charts||[]){const canvas=chartCanvas(chart);if(canvas){const fig=node("figure");fig.dataset.chart=String(charts.length);fig.append(canvas,node("figcaption",chart.title+" — PNG included in ZIP export."));charts.push({canvas,name:"chart-"+(charts.length+1)+".png"});sect.append(fig);}}
  sect.append(contentsBack());out.append(sect);
 }
 syncExportControls(d);
}
function updateProgress(active=""){const states=order.filter(k=>report.sections[k].enabled&&report.sections[k].mode!=="manual");const ready=states.filter(k=>report.sections[k].state==="ready").length;const failed=states.filter(k=>report.sections[k].state==="failed").length;$("crgProgress").max=Math.max(1,states.length);$("crgProgress").value=ready;$("crgProgressText").textContent=ready+"/"+states.length+" sections ready · "+failed+" failed"+(active?" · "+active:"");}
async function save(){if(!report)return;if(dirty){const r=await request("save","POST",draft());report=r.report;dirty=false;render();}}
async function operation(fn){if(busy)return;setBusy(true);try{await fn();}catch(e){status(e.message||String(e),true);}finally{setBusy(false);}}
async function generate(keys,{fromExport=false}={}){
 if(busy||exporting)return;
 exportRefreshing=fromExport;stop=false;
 try{
  await operation(async()=>{
   try{
    exportStatus("Checking saved draft…");await save();
    if(fromExport)keys=pendingSections();
    let completed=0;const start=performance.now();
    for(const key of keys){
     if(stop)break;
     const message="Generating "+report.sections[key].title+" ("+(completed+1)+"/"+keys.length+")…";
     updateProgress(message);status(message);exportStatus(message);
     const r=await request("generate","POST",{id:report.id,revision:report.revision,section:key});report=r.report;render();setBusy(true);completed++;
     const elapsed=(performance.now()-start)/1000;
     const progress=completed+"/"+keys.length+" processed · "+(completed/Math.max(.01,elapsed)).toFixed(2)+" sections/s"+(completed<keys.length?" · estimated "+Math.round(elapsed/completed*(keys.length-completed))+" s":"");
     updateProgress(progress);exportStatus(progress);
    }
    const remaining=pendingSections(),blocked=blockedSections();
    const message=stop?"Paused after saved section. Resume pending sections.":remaining.length?"Refresh finished; "+remaining.length+" enabled section(s) still need attention.":"Refresh complete. All enabled sections are ready.";
    status(message);exportStatus(message,blocked.length>0);
   }catch(e){exportStatus("Refresh failed: "+(e.message||String(e)),true);throw e;}
  });
 }finally{exportRefreshing=false;syncExportControls();}
}
function exported(withImages=false){clearTimeout(previewTimer);renderPreview();const d=draft();const stale=blockedSections(d);if(stale.length)throw Error("Generate or disable recognition sections before exporting: "+stale.map(k=>d.sections[k].title).join(", "));const root=$("crgPreview").cloneNode(true);for(const fig of root.querySelectorAll("[data-chart]")){const i=Number(fig.dataset.chart);if(withImages){const img=node("img");img.src=charts[i].canvas.toDataURL("image/png");img.alt=fig.querySelector("figcaption").textContent;img.setAttribute("style","max-width:100%;height:auto");fig.replaceWith(img);}else fig.replaceWith(node("p","[Insert "+charts[i].name+" — "+fig.querySelector("figcaption").textContent+"]"));}for(const fig of root.querySelectorAll("[data-trophy]")){const i=Number(fig.dataset.trophy);fig.replaceWith(node("p","[Insert "+trophyImages[i].name+" — "+trophyImages[i].title+"]"));}for(const d of root.querySelectorAll(".crg-table-wrap"))d.removeAttribute("class");for(const s of root.querySelectorAll("section"))s.replaceWith(...s.childNodes);for(const d of root.querySelectorAll("details"))d.removeAttribute("open");const article=node("div");article.setAttribute("style","max-width:600px;width:100%;margin:auto;box-sizing:border-box;font-family:inherit;font-size:14px;color:inherit;overflow-wrap:anywhere");article.append(...root.childNodes);return article.outerHTML;}
function download(name,data,type){const url=URL.createObjectURL(new Blob([data],{type})),a=node("a");a.href=url;a.download=name;a.click();setTimeout(()=>URL.revokeObjectURL(url),2000);}
function exportName(){return "P2K-"+report.period.type+"-"+report.period.start;}
function crc32(data){let c=0xffffffff;for(const b of data){c^=b;for(let i=0;i<8;i++)c=(c>>>1)^((c&1)?0xedb88320:0);}return (c^0xffffffff)>>>0;}
function zip(files){const local=[],central=[];let offset=0,cs=0;for(const [name,data] of files){const n=new TextEncoder().encode(name),crc=crc32(data),h=new Uint8Array(30+n.length),v=new DataView(h.buffer);v.setUint32(0,0x04034b50,true);v.setUint16(4,20,true);v.setUint32(14,crc,true);v.setUint32(18,data.length,true);v.setUint32(22,data.length,true);v.setUint16(26,n.length,true);h.set(n,30);local.push(h,data);const ch=new Uint8Array(46+n.length),d=new DataView(ch.buffer);d.setUint32(0,0x02014b50,true);d.setUint16(4,20,true);d.setUint16(6,20,true);d.setUint32(16,crc,true);d.setUint32(20,data.length,true);d.setUint32(24,data.length,true);d.setUint16(28,n.length,true);d.setUint32(42,offset,true);ch.set(n,46);central.push(ch);offset+=h.length+data.length;cs+=ch.length;}const end=new Uint8Array(22),v=new DataView(end.buffer);v.setUint32(0,0x06054b50,true);v.setUint16(8,files.length,true);v.setUint16(10,files.length,true);v.setUint32(12,cs,true);v.setUint32(16,offset,true);return new Blob([...local,...central,end],{type:"application/zip"});}
async function exportZip(){const enc=new TextEncoder(),files=[["announcement.html",enc.encode(exported())],["report-data.json",enc.encode(JSON.stringify({report,unsaved_editorial:draft()},null,2))]];for(const x of charts){const blob=await new Promise(resolve=>x.canvas.toBlob(resolve,"image/png"));if(!blob)throw Error("PNG rendering failed.");files.push([x.name,new Uint8Array(await blob.arrayBuffer())]);}const missing=[];let total=0;for(const x of trophyImages){try{const response=await fetch(x.url,{credentials:"same-origin",cache:"no-store"});const type=(response.headers.get("content-type")||"").split(";")[0];const ext={"image/png":"png","image/jpeg":"jpg","image/webp":"webp"}[type];if(!response.ok||!ext)throw Error("Artwork unavailable");const data=new Uint8Array(await response.arrayBuffer());total+=data.length;if(data.length>8000000||total>64000000)throw Error("Artwork budget exceeded");files.push([x.name+"."+ext,data]);}catch{missing.push(x.title);}}if(missing.length)files.push(["missing-artwork.txt",enc.encode("Could not retrieve: "+missing.join("\n"))]);download(exportName()+".zip",zip(files),"application/zip");}
async function copyRich(withImages=false){if(!navigator.clipboard||!window.ClipboardItem)throw Error("Formatted clipboard not available; use Copy HTML or download.");const html=exported(withImages);await navigator.clipboard.write([new ClipboardItem({"text/html":new Blob([html],{type:"text/html"}),"text/plain":new Blob([$("crgPreview").innerText],{type:"text/plain"})})]);}
function bindExportActions(){
 const action=(fn,pending,success)=>async()=>{
  if(busy||exporting)return;
  // Defense in depth: even a programmatic invocation must obey the same guard.
  if(blockedSections().length){syncExportControls();exportStatus("Export blocked. Refresh the named sections above before trying again.",true);return;}
  exporting=true;syncExportControls();exportStatus(pending);
  try{await fn();exportStatus(success);}
  catch(e){exportStatus("Export failed: "+(e.message||String(e)),true);}
  finally{exporting=false;syncExportControls();}
 };
 $("crgCopyHTML").onclick=action(()=>navigator.clipboard.writeText(exported()),"Copying HTML source…","HTML source copied. Paste into the Chess.com HTML editor.");
 $("crgCopyRich").onclick=action(()=>copyRich(false),"Copying formatted announcement…","Formatted announcement copied. Paste into the Chess.com editor.");
 $("crgCopyImages").onclick=action(()=>copyRich(true),"Copying formatted announcement with PNG charts…","Formatted announcement copied with PNG charts. Check image rendering after pasting.");
 $("crgDownload").onclick=action(()=>download(exportName()+".html",exported(),"text/html;charset=utf-8"),"Preparing HTML download…","HTML download requested. Check your browser downloads.");
 $("crgZip").onclick=action(exportZip,"Preparing ZIP, including chart PNGs and available artwork…","ZIP download requested. Check your browser downloads.");
}
function init(){
 const now=new Date();$("crgYear").max=now.getUTCFullYear();const previous=new Date(Date.UTC(now.getUTCFullYear(),now.getUTCMonth()-1,1));$("crgYear").value=previous.getUTCFullYear();selectPeriod();$("crgNumber").value=previous.getUTCMonth()+1;$("crgType").addEventListener("change",selectPeriod);
 $("crgCreate").addEventListener("submit",e=>{e.preventDefault();operation(async()=>{if(dirty&&!confirm("Discard unsaved edits?"))return;const r=await request("create","POST",{type:$("crgType").value,year:Number($("crgYear").value),number:Number($("crgNumber").value),eligibility:$("crgEligibility").value});report=r.report;exportStatus("");render();history((await request("list")).reports||[]);status("Draft created.");});});
 const open=id=>operation(async()=>{if(!id)return;if(dirty&&!confirm("Discard unsaved edits?"))return;report=(await request("get","GET",null,{id})).report;exportStatus("");render();status("Saved report loaded.");});
 $("crgOpen").onclick=()=>open($("crgHistory").value);$("crgReload").onclick=()=>open(report?.id);$("crgRefresh").onclick=()=>operation(refresh);
 $("crgTitle").oninput=markDirty;$("crgSave").onclick=()=>operation(async()=>{await save();status("Draft saved.");});
 $("crgGenerate").onclick=()=>generate(order.filter(k=>{const s=report.sections[k],e=draft().sections[k];return e.enabled&&s.mode!=="manual"&&s.state!=="ready";}));
 $("crgStop").onclick=()=>{stop=true;status("Stopping after the active section is saved.");};
 $("crgRefreshExport").onclick=()=>generate(pendingSections(),{fromExport:true});
 $("crgStopExport").onclick=()=>{stop=true;exportStatus("Stopping after the active section is saved.");syncExportControls();};
 bindExportActions();

 window.addEventListener("beforeunload",e=>{if(dirty){e.preventDefault();e.returnValue="";}});
 refresh().catch(e=>{status(e.message,true);setBusy(false);});
}
init();
})();
