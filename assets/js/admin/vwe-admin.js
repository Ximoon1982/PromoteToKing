(() => {
"use strict";
const ids=["club-progress","trophy-spotlight","hall-of-fame","competition"];
const labels={"club-progress":"Club Progress","trophy-spotlight":"Trophy Spotlight","hall-of-fame":"Hall of Fame","competition":"Competition"};
const $=id=>document.getElementById(id);
const endpoint="/server/widgets/public/video-queue.php";
const selected=new Set(ids);
let state=null,busy=false,loading=false;
const node=(tag,text,cls)=>{const e=document.createElement(tag);if(text!=null)e.textContent=String(text);if(cls)e.className=cls;return e};
const date=v=>v?new Date(typeof v==="number"?v*1000:v).toLocaleString():"—";
const size=v=>v?Math.round(v/1024)+" KiB":"—";
const button=(text,fn)=>{const e=node("button",text);e.type="button";e.addEventListener("click",fn);return e};
function message(text,error=false){$("vweMessage").textContent=text;$("vweMessage").className=error?"vwe-error":""}
function canWrite(){return !!(state?.installed&&state?.head&&!state.preview&&!busy)}
function controls(){ $("vweSelected").disabled=!canWrite()||!selected.size;$("vweAll").disabled=!canWrite(); }
async function request(action,method="GET",body=null){const client=window.P2K_TEAM_POINTS_CLIENT;if(!client)throw Error("Administrator client unavailable.");return client.endpointRequest(endpoint,{action,method,body,requestKind:"widgets",timeoutMs:30000,serverTrafficClass:method==="GET"?"background":"foreground"})}
function preview(id,w){const v=$("vwePreview");v.pause();const u=new URL(endpoint,location.href);u.searchParams.set("action","preview");u.searchParams.set("id",id);u.searchParams.set("widget",w);v.src=u.href;v.hidden=false;$("vwePreviewLabel").textContent=labels[w]+" · request "+id;v.load();$("vwePreviewLabel").scrollIntoView({block:"nearest"});}
function render(){
 const s=state;const p=s.pump;const age=p?Date.now()/1000-p.at:Infinity;
 $("vweHealth").textContent=s.preview?"Candidate preview — queue access and writes disabled.":!s.installed?"Private queue installation not visible to web PHP.":!p?"Queue installed; pump has not reported yet.":age>180?"Queue pump heartbeat stale · "+date(p.at):"Queue pump "+(p.exit===0?"active":"reported an error")+" · "+date(p.at);
 $("vweSource").textContent=s.head?"Trusted rendering source: "+s.head.slice(0,12)+" · token expiry not available from local metadata.":"Trusted rendering revision not configured.";
 const grid=$("vweWidgets");grid.replaceChildren();
 for(const w of ids){const card=node("article",null,"vwe-widget");const label=node("label");const cb=node("input");cb.type="checkbox";cb.checked=selected.has(w);cb.disabled=!!s.preview;cb.onchange=()=>{cb.checked?selected.add(w):selected.delete(w);controls()};label.append(cb,document.createTextNode(labels[w]));card.append(label);
 const pub=s.published?.[w],last=s.latest?.[w];
 card.append(node("p","Published: "+date(pub?.published_at)+" · "+size(pub?.bytes)),node("p","Latest qualified staging: "+date(last?.generated_at)+" · "+size(last?.bytes)),node("p","Generation: "+(last?.renderer_seconds!=null?last.renderer_seconds+" s":"—")));
 if(last)card.append(button("Preview staged video",()=>preview(last.request_id,w)));grid.append(card)}
 $("vweSummary").textContent=s.active+" active · "+s.total+" retained requests · showing latest "+s.jobs.length;
 const list=$("vweJobs");list.replaceChildren();
 for(const j of s.jobs){const e=node("article",null,"vwe-job");const n=Object.keys(j.staged||{}).length,total=j.widgets.length;
 e.append(node("strong",j.status.replaceAll("_"," ")+" · "+j.widgets.map(w=>labels[w]||w).join(", ")),node("p","Request "+j.request_id+" · attempt "+j.attempt+" · created "+date(j.created_at)+" · updated "+date(j.updated_at)));
 const bar=node("progress");bar.max=Math.max(1,total);bar.value=n;bar.setAttribute("aria-label","Qualified videos staged");e.append(bar,node("p",n+" / "+total+" videos staged · "+(j.report_received?"report verified":j.remote_status||j.status)));
 if(j.next_at>Date.now()/1000)e.append(node("small","Next eligible poll: "+date(j.next_at)));
 if(j.run_id&&/^\d+$/.test(j.run_id)){const a=node("a","View GitHub activity");a.href="https://github.com/Ximoon1982/PromoteToKing/actions/runs/"+j.run_id;a.target="_blank";a.rel="noopener noreferrer";e.append(a)}
 if(j.last_error)e.append(node("p",j.last_error,"vwe-error"));
 for(const [w,err] of Object.entries(j.widget_errors||{}))e.append(node("p",labels[w]+": "+err,"vwe-error"));
 const acts=node("div",null,"vwe-actions");for(const w of Object.keys(j.staged||{}))acts.append(button("Preview "+labels[w],()=>preview(j.request_id,w)));
 if(["failed","partial_failure"].includes(j.status)&&j.attempt<3&&!s.jobs.some(x=>x.retry_of===j.request_id)){const b=button("Retry failed widgets",()=>mutate("retry",{request_id:j.request_id}));b.disabled=!canWrite();acts.append(b)}
 e.append(acts);list.append(e)}
 if(!s.jobs.length)list.append(node("p","No generation requests."));
 controls();
}
async function refresh(){if(loading||busy||document.hidden)return;loading=true;try{state=await request("status");render();message("Status updated "+new Date().toLocaleTimeString())}catch(e){message(e.message,true)}finally{loading=false}}
async function mutate(action,body){if(!canWrite())return;busy=true;controls();try{const r=await request(action,"POST",body);message("Queued "+r.request_id);state=await request("status");render()}catch(e){message(e.message,true)}finally{busy=false;controls()}}
$("vweSelected").onclick=()=>mutate("enqueue",{widgets:ids.filter(w=>selected.has(w))});
$("vweAll").onclick=()=>mutate("enqueue",{widgets:ids});
$("vweRefresh").onclick=()=>void refresh();
document.addEventListener("visibilitychange",()=>{if(!document.hidden)void refresh()});
setInterval(()=>void refresh(),10000);void refresh();
})();