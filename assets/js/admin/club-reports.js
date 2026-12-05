(() => {
"use strict";
const $=id=>document.getElementById(id),endpoint="/server/team-points/public/club-reports.php";
let report=null,order=[],busy=false,stop=false,dirty=false,previewMode=false,charts=[];
const node=(tag,value)=>{const e=document.createElement(tag);if(value!==undefined&&value!==null)e.textContent=String(value);return e;};
const button=(name,fn)=>{const b=node("button",name);b.type="button";b.addEventListener("click",fn);return b;};
const status=(message,error=false)=>{$("crgStatus").textContent=message;$("crgStatus").className=error?"crg-error":"";};
async function request(action,method="GET",body=null,params={}){
 const client=window.P2K_TEAM_POINTS_CLIENT;if(!client)throw Error("Administrator client unavailable.");
 return client.endpointRequest(endpoint,{action,method,body,params,requestKind:"club-reports",timeoutMs:90000,serverTrafficClass:"foreground"});
}
const setBusy=v=>{busy=v;document.querySelectorAll(".crg button,.crg input,.crg select,.crg textarea").forEach(e=>{e.disabled=v||previewMode;});$("crgStop").disabled=!v;$("crgRefresh").disabled=v;};
const safeURL=value=>{try{const u=new URL(String(value));return u.protocol==="https:"&&["www.chess.com","chess.com","www.promotetoking.org","promotetoking.org"].includes(u.hostname)?u.href:null;}catch{return null;}};
function cell(value){const td=node("td");if(value&&typeof value==="object"){const href=safeURL(value.url);if(href){const a=node("a",value.text);a.href=href;td.append(a);}else td.textContent=value.text||"";}else td.textContent=value===null||value===undefined?"—":String(value);return td;}
function table(t){const wrap=node("div");wrap.className="crg-table-wrap";wrap.append(node("h3",t.title));if(!t.rows?.length){wrap.append(node("p","No recorded entries for this selection."));return wrap;}const el=node("table");el.setAttribute("border","1");el.setAttribute("cellpadding","4");const head=node("thead"),tr=node("tr");for(const c of t.columns)tr.append(node("th",c));head.append(tr);const body=node("tbody");for(const row of t.rows){const r=node("tr");for(const v of row)r.append(cell(v));body.append(r);}el.append(head,body);wrap.append(el);return wrap;}
function noteBlocks(text){const frag=document.createDocumentFragment();for(const line of String(text||"").split(/\r?\n/)){if(!line.trim())continue;const p=node("p");const re=/https:\/\/[^\s<>]+/g;let index=0;for(const m of line.matchAll(re)){p.append(document.createTextNode(line.slice(index,m.index)));const href=safeURL(m[0]);if(href){const a=node("a",m[0]);a.href=href;p.append(a);}else p.append(document.createTextNode(m[0]));index=m.index+m[0].length;}p.append(document.createTextNode(line.slice(index)));frag.append(p);}return frag;}
function draft(){if(!report)return {};const sections={};for(const card of $("crgSections").children){const key=card.dataset.key;sections[key]={title:card.querySelector("[data-field=title]").value,note:card.querySelector("textarea").value,enabled:card.querySelector("[data-field=enabled]").checked};if(key==="recruitment")sections[key].selected=[...card.querySelectorAll("[data-match]:checked")].map(e=>e.dataset.match);}return {id:report.id,revision:report.revision,title:$("crgTitle").value,sections,order:[...order]};}
function markDirty(){dirty=true;renderPreview();}
function selectPeriod(){const t=$("crgType").value,s=$("crgNumber"),old=Number(s.value||1);s.replaceChildren();const n=t==="monthly"?12:t==="quarterly"?4:1;for(let i=1;i<=n;i++){const o=node("option",t==="monthly"?new Date(Date.UTC(2020,i-1,1)).toLocaleString("en",{month:"long",timeZone:"UTC"}):t==="quarterly"?"Q"+i:"Full year");o.value=i;s.append(o);}s.value=Math.min(old,n);}
function history(items){const el=$("crgHistory"),old=el.value;el.replaceChildren();if(!items.length){el.append(node("option","No saved reports"));el.firstChild.value="";}else for(const r of items){const o=node("option",r.title+" · "+r.updated_at.slice(0,10));o.value=r.id;el.append(o);}if([...el.options].some(o=>o.value===old))el.value=old;}
async function refresh(){const r=await request("list");previewMode=!!r.preview;history(r.reports||[]);setBusy(false);status(previewMode?"Candidate preview: production drafts are protected; generation is available after promotion.":"Ready. Create a draft or reopen a saved report.");}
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
  const detail=node("details");detail.append(node("summary","Generated data and source notes"));for(const w of s.data?.warnings||[])detail.append(node("p",w));for(const t of s.data?.tables||[])detail.append(table(t));if(s.data)card.append(detail);
  card.addEventListener("input",markDirty);host.append(card);
 }
 dirty=false;renderPreview();updateProgress();
}
function matchText(m){return m.name+" · "+m.category+" · "+m.start+" · "+(m.min??"?")+"–"+(m.max??(m.max_known?"open":"?"))+" · "+(m.verified?m.ours+" vs "+m.opponent:"unverified roster");}
function chartCanvas(chart){const c=node("canvas");c.width=1000;c.height=500;const ctx=c.getContext("2d");if(!ctx)return null;ctx.fillStyle="#fff";ctx.fillRect(0,0,c.width,c.height);ctx.fillStyle="#22334a";ctx.font="bold 24px sans-serif";ctx.fillText(chart.title,32,40);const rows=chart.rows||[];if(!rows.length)return null;const top=75,bottom=430,left=80,right=970,max=Math.max(1,...rows.map(r=>Number(r[1])||0));ctx.font="15px sans-serif";ctx.strokeStyle="#c7d0db";for(let i=0;i<=4;i++){const y=bottom-(bottom-top)*i/4;ctx.beginPath();ctx.moveTo(left,y);ctx.lineTo(right,y);ctx.stroke();ctx.fillText(Math.round(max*i/4).toString(),12,y+5);}const step=(right-left)/rows.length;rows.forEach((r,i)=>{const v=Number(r[1])||0,x=left+i*step+step*.16,h=(bottom-top)*v/max;ctx.fillStyle="#35668c";ctx.fillRect(x,bottom-h,step*.68,h);ctx.fillStyle="#22334a";ctx.save();ctx.translate(x+step*.28,bottom+8);ctx.rotate(-.5);ctx.textAlign="right";ctx.fillText(String(r[0]),0,18);ctx.restore();});return c;}
function renderPreview(){
 if(!report)return;const d=draft(),out=$("crgPreview");out.replaceChildren();charts=[];out.append(node("h1",d.title||report.title),node("p",report.period.label+" · "+report.period.start+" to "+report.period.cutoff+" UTC"));
 const warnings=[];
 for(const key of order){const s=report.sections[key],e=d.sections[key];if(!e?.enabled)continue;const sect=node("section");sect.append(node("h2",e.title),noteBlocks(e.note));
  if(s.mode!=="manual"&&s.state!=="ready"){warnings.push(e.title);sect.append(node("p",s.data?"Previously generated data; latest generation failed.":"Data not generated or unavailable."));}
  if(key==="recruitment"){for(const m of s.data?.candidates||[]){if(!e.selected?.includes(m.id))continue;const p=node("p"),a=node("a",m.name),url=safeURL(m.url);if(url)a.href=url;p.append(a,document.createTextNode(" — "+matchText(m).slice(m.name.length+3)));sect.append(p);}}
  else for(const t of s.data?.tables||[])sect.append(table(t));
  for(const w of s.data?.warnings||[])sect.append(node("p",w));
  for(const chart of s.data?.charts||[]){const canvas=chartCanvas(chart);if(canvas){const fig=node("figure");fig.dataset.chart=String(charts.length);fig.append(canvas,node("figcaption",chart.title+" — PNG included in ZIP export."));charts.push({canvas,name:"chart-"+(charts.length+1)+".png"});sect.append(fig);}}
  out.append(sect);
 }
 $("crgExportWarning").textContent=warnings.length?"Incomplete sections: "+warnings.join(", ")+". Disable or regenerate before final publication.":"Preview includes all enabled sections. PNG charts can be uploaded separately to Chess.com.";
}
function updateProgress(active=""){const states=order.filter(k=>report.sections[k].enabled&&report.sections[k].mode!=="manual");const ready=states.filter(k=>report.sections[k].state==="ready").length;const failed=states.filter(k=>report.sections[k].state==="failed").length;$("crgProgress").max=Math.max(1,states.length);$("crgProgress").value=ready;$("crgProgressText").textContent=ready+"/"+states.length+" sections ready · "+failed+" failed"+(active?" · "+active:"");}
async function save(){if(!report)return;if(dirty){const r=await request("save","POST",draft());report=r.report;dirty=false;render();}}
async function operation(fn){if(busy||previewMode)return;setBusy(true);try{await fn();}catch(e){status(e.message||String(e),true);}finally{setBusy(false);}}
async function generate(keys){await operation(async()=>{await save();stop=false;let completed=0;const start=performance.now();for(const key of keys){if(stop)break;updateProgress("Generating "+report.sections[key].title);status("Generating "+report.sections[key].title+"…");const r=await request("generate","POST",{id:report.id,revision:report.revision,section:key});report=r.report;render();setBusy(true);completed++;const elapsed=(performance.now()-start)/1000;updateProgress(completed+"/"+keys.length+" processed · "+(completed/Math.max(.01,elapsed)).toFixed(2)+" sections/s"+(completed<keys.length?" · estimated "+Math.round(elapsed/completed*(keys.length-completed))+" s":""));}status(stop?"Paused after saved section. Resume pending sections.":"Generation finished. Review failed or incomplete sections before publication.");});}
function exported(){const root=$("crgPreview").cloneNode(true);for(const fig of root.querySelectorAll("[data-chart]")){const i=Number(fig.dataset.chart);fig.replaceWith(node("p","[Insert "+charts[i].name+" — "+fig.querySelector("figcaption").textContent+"]"));}for(const d of root.querySelectorAll(".crg-table-wrap"))d.replaceWith(...d.childNodes);for(const s of root.querySelectorAll("section")){s.replaceWith(...s.childNodes);}return root.innerHTML;}
function download(name,data,type){const url=URL.createObjectURL(new Blob([data],{type})),a=node("a");a.href=url;a.download=name;a.click();setTimeout(()=>URL.revokeObjectURL(url),2000);}
function exportName(){return "P2K-"+report.period.type+"-"+report.period.start;}
function crc32(data){let c=0xffffffff;for(const b of data){c^=b;for(let i=0;i<8;i++)c=(c>>>1)^((c&1)?0xedb88320:0);}return (c^0xffffffff)>>>0;}
function zip(files){const local=[],central=[];let offset=0,cs=0;for(const [name,data] of files){const n=new TextEncoder().encode(name),crc=crc32(data),h=new Uint8Array(30+n.length),v=new DataView(h.buffer);v.setUint32(0,0x04034b50,true);v.setUint16(4,20,true);v.setUint32(14,crc,true);v.setUint32(18,data.length,true);v.setUint32(22,data.length,true);v.setUint16(26,n.length,true);h.set(n,30);local.push(h,data);const ch=new Uint8Array(46+n.length),d=new DataView(ch.buffer);d.setUint32(0,0x02014b50,true);d.setUint16(4,20,true);d.setUint16(6,20,true);d.setUint32(16,crc,true);d.setUint32(20,data.length,true);d.setUint32(24,data.length,true);d.setUint16(28,n.length,true);d.setUint32(42,offset,true);ch.set(n,46);central.push(ch);offset+=h.length+data.length;cs+=ch.length;}const end=new Uint8Array(22),v=new DataView(end.buffer);v.setUint32(0,0x06054b50,true);v.setUint16(8,files.length,true);v.setUint16(10,files.length,true);v.setUint32(12,cs,true);v.setUint32(16,offset,true);return new Blob([...local,...central,end],{type:"application/zip"});}
async function exportZip(){const enc=new TextEncoder(),files=[["announcement.html",enc.encode(exported())],["report-data.json",enc.encode(JSON.stringify({report,unsaved_editorial:draft()},null,2))]];for(const x of charts){const blob=await new Promise(resolve=>x.canvas.toBlob(resolve,"image/png"));if(!blob)throw Error("PNG rendering failed.");files.push([x.name,new Uint8Array(await blob.arrayBuffer())]);}download(exportName()+".zip",zip(files),"application/zip");}
async function copyRich(){if(!navigator.clipboard||!window.ClipboardItem)throw Error("Formatted clipboard not available; use Copy HTML or download.");const html=exported();await navigator.clipboard.write([new ClipboardItem({"text/html":new Blob([html],{type:"text/html"}),"text/plain":new Blob([$("crgPreview").innerText],{type:"text/plain"})})]);}
function init(){
 const now=new Date();$("crgYear").max=now.getUTCFullYear();const previous=new Date(Date.UTC(now.getUTCFullYear(),now.getUTCMonth()-1,1));$("crgYear").value=previous.getUTCFullYear();selectPeriod();$("crgNumber").value=previous.getUTCMonth()+1;$("crgType").addEventListener("change",selectPeriod);
 $("crgCreate").addEventListener("submit",e=>{e.preventDefault();operation(async()=>{if(dirty&&!confirm("Discard unsaved edits?"))return;const r=await request("create","POST",{type:$("crgType").value,year:Number($("crgYear").value),number:Number($("crgNumber").value),eligibility:$("crgEligibility").value});report=r.report;render();history((await request("list")).reports||[]);status("Draft created.");});});
 const open=id=>operation(async()=>{if(!id)return;if(dirty&&!confirm("Discard unsaved edits?"))return;report=(await request("get","GET",null,{id})).report;render();status("Saved report loaded.");});
 $("crgOpen").onclick=()=>open($("crgHistory").value);$("crgReload").onclick=()=>open(report?.id);$("crgRefresh").onclick=()=>operation(refresh);
 $("crgTitle").oninput=markDirty;$("crgSave").onclick=()=>operation(async()=>{await save();status("Draft saved.");});
 $("crgGenerate").onclick=()=>generate(order.filter(k=>{const s=report.sections[k],e=draft().sections[k];return e.enabled&&s.mode!=="manual"&&s.state!=="ready";}));
 $("crgStop").onclick=()=>{stop=true;status("Stopping after the active section is saved.");};
 const action=fn=>async()=>{try{await fn();status("Export ready.");}catch(e){status(e.message,true);}};
 $("crgCopyHTML").onclick=action(()=>navigator.clipboard.writeText(exported()));$("crgCopyRich").onclick=action(copyRich);$("crgDownload").onclick=action(()=>download(exportName()+".html",exported(),"text/html;charset=utf-8"));$("crgZip").onclick=action(exportZip);
 window.addEventListener("beforeunload",e=>{if(dirty){e.preventDefault();e.returnValue="";}});
 refresh().catch(e=>{status(e.message,true);setBusy(false);});
}
init();
})();
