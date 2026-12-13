(() => {
"use strict";
const ids=["club-progress","trophy-spotlight","hall-of-fame","competition"];
const labels={"club-progress":"Club Progress","trophy-spotlight":"Trophy Spotlight","hall-of-fame":"Hall of Fame","competition":"Competition"};
const $=id=>document.getElementById(id);
const endpoint="/server/widgets/public/video-queue.php";
const selected=new Set(ids);
let state=null,busy=false,loading=false;
const drafts=new Map();
const node=(tag,text,cls)=>{const e=document.createElement(tag);if(text!=null)e.textContent=String(text);if(cls)e.className=cls;return e};
const date=v=>v?new Date(typeof v==="number"?v*1000:v).toLocaleString():"—";
const size=v=>v?Math.round(v/1024)+" KiB":"—";
const button=(text,fn)=>{const e=node("button",text);e.type="button";e.addEventListener("click",fn);return e};
function message(text,error=false){$("vweMessage").textContent=text;$("vweMessage").className=error?"vwe-error":""}
function canWrite(){return !!(state?.installed&&state?.head&&!state.preview&&!busy)}
function controls(){ $("vweSelected").disabled=!canWrite()||!selected.size;$("vweAll").disabled=!canWrite(); }
async function request(action,method="GET",body=null){const client=window.P2K_TEAM_POINTS_CLIENT;if(!client)throw Error("Administrator client unavailable.");return client.endpointRequest(endpoint,{action,method,body,requestKind:"widgets",timeoutMs:30000,serverTrafficClass:method==="GET"?"background":"foreground"})}
function preview(id,w){const v=$("vwePreview");v.pause();const u=new URL(endpoint,location.href);u.searchParams.set("action","preview");u.searchParams.set("id",id);u.searchParams.set("widget",w);v.src=u.href;v.hidden=false;$("vwePreviewLabel").textContent=labels[w]+" · request "+id;v.load();$("vwePreviewLabel").scrollIntoView({block:"nearest"});}
function renderSchedule(){
 const s=state?.schedule||{},host=$("vweSchedule"),bar=$("vweScheduleProgress");
 if(!host)return;
 const active=s.activity?.status==="checking"?s.activity:(s.last_activity||s.activity);
 $("vweScheduleHealth").textContent=state?.preview?"Candidate preview — scheduling controls disabled.":!s.installed?"Release-owned worker not active. Complete the one-time CRON launcher migration.":s.error?s.error:
 active?.total?(active.status==="checking"?"Checking ":"Last check cycle: ")+active.done+" / "+active.total+" sources"+(active.widget?" · "+(labels[active.widget]||active.widget):"")+(active.elapsed_seconds!=null?" · "+active.elapsed_seconds+" s":""):
 "No scheduled checks due; manual generation is available.";
 bar.hidden=!s.installed||!active?.total;
 if(!bar.hidden){bar.max=active.total;bar.value=active.done}
 // Do not steal focus or reset an unsaved policy while automatic status polling.
 if(host.contains(document.activeElement))return;
 host.replaceChildren();
 if(!s.installed||s.error||state.preview)return;
 for(const w of ids){
  const cfg=s.policies?.[w],row=s.widgets?.[w]||{};
  if(!cfg)continue;
  const draft=drafts.get(w)||{...cfg},card=node("article",null,"vwe-widget vwe-schedule-widget");
  card.append(node("strong",labels[w]),node("p","Decision: "+(row.decision||"Not checked")+" · "+(row.change||"—")),node("p","Last check: "+date(row.last_check)+" · Next: "+date(row.next_check)),node("p","Last scheduled generation: "+date(row.last_success)));
  if(row.verification)card.append(node("p","Baseline verification: "+row.verification));
  const publication=s.publication_policies?.[w]===true,pub=row.publication;
  card.append(node("p","Automatic publication: "+(publication?"Enabled":"Off")));
  if(pub)card.append(node("p","Publication: "+pub.status+" · "+date(pub.at)+(pub.error?" · "+pub.error:""),pub.error?"vwe-error":null));
  const toggle=button(publication?"Disable automatic publication":"Enable automatic publication",()=>void savePublication(w,!publication));
  toggle.disabled=!canWrite();card.append(toggle);
  if(row.note)card.append(node("p",row.note,"vwe-schedule-note"));
  if(row.last_error)card.append(node("p",row.last_error,"vwe-error"));
  const health=state.health?.widgets?.[w];
  if(health)card.append(node("p","Publication health: "+health.state+" · "+health.detail,health.state==="critical"||health.state==="warning"?"vwe-error":null));
  if(row.blocked_request){
   const rec=row.recovery||{};
   card.append(node("p","Dispatch recovery: "+(rec.state||"pending")+" · "+row.blocked_request,"vwe-error"));
   if(rec.state==="manual-review")card.append(node("p","Private worker identity review required. "+(rec.error||""),"vwe-error"));
   else {
    const progress=node("progress");progress.max=3;progress.value=Math.min(3,Number(rec.successful_absence_checks)||0);progress.setAttribute("aria-label","Successful absence checks");
    card.append(progress,node("p",progress.value+" / 3 successful absence checks · next: "+date(rec.next_check)+(rec.error?" · "+rec.error:"")));
    const recheck=button("Request recovery check",()=>void recheckDispatch(w,row.blocked_request));recheck.disabled=!canWrite();card.append(recheck);
   }
  }
  const form=node("div",null,"vwe-schedule-fields");
  const mode=node("select");mode.setAttribute("aria-label",labels[w]+" scheduling mode");
  for(const [value,text] of [["off","Off"],["observe","Observe only"],["enabled","Enabled"]]){const opt=node("option",text);opt.value=value;mode.append(opt)}
  mode.value=draft.mode;
  const track=()=>{drafts.set(w,{...draft})};
  mode.onchange=()=>{draft.mode=mode.value;track()};
  const label=node("label","Mode");label.append(mode);form.append(label);
  for(const [key,text] of [["check_minutes","Check every (min)"],["min_minutes","Minimum gap (min)"],["max_minutes","Maximum gap (min; 0 = off)"]]){
   const field=node("input");field.type="number";field.min=key==="max_minutes"?"0":"5";field.max="1440";field.step="1";field.value=draft[key];field.setAttribute("aria-label",labels[w]+" "+text);
   field.oninput=()=>{draft[key]=field.value===""?null:Number(field.value);track()};
   const l=node("label",text);l.append(field);form.append(l);
  }
  card.append(form);
  const save=button("Save policy",()=>void saveSchedule(w,draft));
  save.disabled=!canWrite();card.append(save);host.append(card)
 }
}
async function recheckDispatch(w,id){
 if(!canWrite())return;busy=true;controls();
 try{await request("recovery-check","POST",{widget:w,request_id:id});state=await request("status");message("Recovery check requested; safety intervals remain in effect.")}
 catch(e){message(e.message,true)}
 finally{busy=false;document.activeElement?.blur();render()}
}
async function savePublication(w,enabled){
 if(!canWrite())return;
 if(enabled&&!window.confirm("Automatically publish future qualified scheduled "+labels[w]+" videos to the live widget URL? Manual previews remain staged."))return;
 busy=true;controls();message("Saving "+labels[w]+" publication policy…");
 try{
  await request("publication-policy","POST",{widget:w,enabled});
  state=await request("status");message(labels[w]+" publication policy saved.");
 }catch(e){message(e.message,true)}
 finally{busy=false;document.activeElement?.blur();render()}
}
async function saveSchedule(w,policy){
 if(!canWrite())return;
 busy=true;controls();message("Saving "+labels[w]+" scheduling policy…");
 try{
  await request("schedule-policy","POST",{widget:w,policy});
  drafts.delete(w);
  state=await request("status");
  message(labels[w]+" scheduling policy saved.");
 }catch(e){message(e.message,true)}
 finally{busy=false;document.activeElement?.blur();render()}
}
function renderRetention(){
 const host=$("vweRetention");if(!host)return;host.replaceChildren();
 const r=state.retention||{},p=r.policy||{},s=r.storage;
 const mb=v=>v==null?"—":(v/1048576).toFixed(2)+" MiB";
 host.append(node("p",state.preview?"Candidate preview — no production retention access.":"Daily maintenance · "+(r.status||"pending")+" · Last complete: "+date(r.last_completed||r.previous_completed)));
 if(state.preview)return;
 host.append(node("p","Keep newest "+(p.latest_per_widget||3)+" per widget and all staged files for "+(p.stage_hours||24)+" h; history "+(p.history_days||90)+" days. Active and referenced jobs are protected. GitHub artifacts: "+(p.github_artifact_days||7)+" days."));
 if(s){
  host.append(node("p","Storage snapshot: "+date(r.measured_at)),node("p","Staged: "+mb(s.staged_bytes)+" ("+s.staged_files+" files) · MP4 "+mb(s.mp4_bytes)+" · PNG "+mb(s.png_bytes)+" · metadata "+mb(s.metadata_bytes)),
   node("p","History: "+mb(s.history_bytes)+" ("+s.history_files+" requests) · Published "+mb(s.published_bytes)+" · Previous "+mb(s.previous_bytes)));
  if(s.unsafe_entries)host.append(node("p",s.unsafe_entries+" unsafe entries excluded from measurement.","vwe-error"));
 }
 host.append(node("p","Last cleanup: "+(r.removed_stage_groups||0)+" staged widget sets, "+(r.removed_history||0)+" job records · Reclaimed "+mb(r.reclaimed_bytes)+" · Next: "+date(r.next_at)));
 if(r.error)host.append(node("p",r.error,"vwe-error"));
 for(const warning of r.warnings||[])host.append(node("p",warning,"vwe-error"));
}
function render(){
 const s=state;renderSchedule();renderRetention();const p=s.pump;const age=p?Date.now()/1000-p.at:Infinity;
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
 e.append(node("strong",j.status.replaceAll("_"," ")+" · "+j.widgets.map(w=>labels[w]||w).join(", ")+(j.origin==="scheduled"?" · scheduled":"")),node("p","Request "+j.request_id+" · attempt "+j.attempt+" · created "+date(j.created_at)+" · updated "+date(j.updated_at)));
 const bar=node("progress");bar.max=Math.max(1,total);bar.value=n;bar.setAttribute("aria-label","Qualified videos staged");e.append(bar,node("p",n+" / "+total+" videos staged · "+(j.report_received?"report verified":j.remote_status||j.status)));
 if(j.origin==="scheduled"&&j.schedule_reasons)e.append(node("small",Object.entries(j.schedule_reasons).map(([w,reason])=>(labels[w]||w)+": "+reason).join(" · ")));
 if(j.next_at>Date.now()/1000)e.append(node("small","Next eligible poll: "+date(j.next_at)));
 if(j.run_id&&/^\d+$/.test(j.run_id)){const a=node("a","View GitHub activity");a.href="https://github.com/Ximoon1982/PromoteToKing/actions/runs/"+j.run_id;a.target="_blank";a.rel="noopener noreferrer";e.append(a)}
 if(j.last_error)e.append(node("p",j.last_error,"vwe-error"));
 for(const [w,err] of Object.entries(j.widget_errors||{}))e.append(node("p",labels[w]+": "+err,"vwe-error"));
 const acts=node("div",null,"vwe-actions");for(const [w,v] of Object.entries(j.staged||{})){if(v.preview_available!==false)acts.append(button("Preview "+labels[w],()=>preview(j.request_id,w)));else acts.append(node("small",labels[w]+" preview expired / unavailable"));}
 if(["failed","partial_failure"].includes(j.status)&&j.dispatch_recovery?.state!=="absent-confirmed"&&j.attempt<3&&!s.jobs.some(x=>x.retry_of===j.request_id)){const b=button("Retry failed widgets",()=>mutate("retry",{request_id:j.request_id}));b.disabled=!canWrite();acts.append(b)}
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