// Real Chromium DOM/control integration, with deterministic clipboard responses.
const fs=require("node:fs"),cp=require("node:child_process"),assert=require("node:assert/strict");
const source=fs.readFileSync("assets/js/admin/club-reports.js","utf8");
const fixture=source.replace(/init\(\);\s*\}\)\(\);/,"globalThis.crgTest={render,renderPreview,bindExportActions,syncExportControls,setBusy,blockedSections,pendingSections,exported,setReport:r=>{report=r;render();}};})();");
assert.notEqual(fixture,source);
const html=fs.readFileSync("assets/admin/club-reports.html","utf8").replace(/<script\b[^>]*>[\s\S]*?<\/script>/gi,"").replace(/<link\b[^>]*>/gi,"");
const test=String.raw`
(async()=>{
 const $=id=>document.getElementById(id);
 const check=(v,m)=>{if(!v)throw Error(m)};
 const keys=["daily","arena","tournaments","achievements","trophies","opening"];
 const section=(title,state,mode="automatic")=>({title,mode,state,enabled:true,note:"",selected:[],data:state==="ready"?{tables:[],warnings:[]}:null});
 const r={id:"test",title:"Report",revision:1,period:{type:"monthly",label:"November 2026",start:"2026-11-01",cutoff:"2026-11-30",end:"2026-11-30"},eligibility:"current",order:keys,sections:{daily:section("Daily points","pending"),arena:section("Arena points","ready"),tournaments:section("Tournament medals","failed"),achievements:section("Achievements","ready"),trophies:section("Trophies","pending"),opening:section("Opening","manual","manual")}};
 const ids=["crgCopyHTML","crgCopyRich","crgCopyImages","crgDownload","crgZip"];
 try{
  crgTest.setReport(r);crgTest.bindExportActions();
  check(ids.every(id=>$(id).disabled),"all export buttons disabled");
  check($("crgExportWarning").textContent.includes("Daily points")&&$("crgExportWarning").textContent.includes("Tournament medals"),"blocking section names");
  check($("crgExportWarning").classList.contains("crg-error"),"visible blocking warning");
  check(!$("crgRefreshExport").hidden&&!$("crgRefreshExport").disabled,"local refresh available");
  check($("crgOutput").contains($("crgExportWarning"))&&$("crgOutput").contains($("crgExportStatus")),"feedback in same output panel");
  let blocked=false;try{crgTest.exported()}catch{blocked=true}check(blocked,"underlying guard retained");
  r.sections.daily.state="ready";r.sections.tournaments.state="ready";crgTest.setReport(r);
  check(ids.every(id=>!$(id).disabled),"exports enabled when blockers clear");
  check($("crgExportWarning").textContent.includes("Trophies"),"optional incomplete section warning retained");
  crgTest.setBusy(true);check(ids.every(id=>$(id).disabled),"busy disables exports");
  crgTest.setBusy(false);check(ids.every(id=>!$(id).disabled),"busy cleared");
  let copied="";Object.defineProperty(navigator,"clipboard",{configurable:true,value:{writeText:async text=>{copied=text;}}});
  await $("crgCopyHTML").onclick();
  check(copied.includes("Report")&&$("crgExportStatus").textContent.includes("HTML source copied"),"local successful copy feedback");
  Object.defineProperty(navigator,"clipboard",{configurable:true,value:{writeText:async()=>{throw Error("Clipboard permission denied");}}});
  await $("crgCopyHTML").onclick();
  check($("crgExportStatus").textContent.includes("Clipboard permission denied")&&$("crgExportStatus").classList.contains("crg-error"),"local clipboard failure");
  check(ids.every(id=>!$(id).disabled),"failure allows retry");
  r.sections.tournaments.state="failed";crgTest.setReport(r);
  const cb=$("crgSections").querySelector('[data-key="tournaments"] [data-field="enabled"]');cb.checked=false;cb.dispatchEvent(new Event("input",{bubbles:true}));
  check(ids.every(id=>!$(id).disabled),"disable blocked section immediately re-enables exports");
  document.body.setAttribute("data-test","PASS");
 }catch(e){document.body.setAttribute("data-test","FAIL");document.body.append(e.stack);}
})()
`;
const file="/tmp/crg-export-ui-browser.html";fs.writeFileSync(file,html.replace("</body>","<script>"+fixture+"</script><script>"+test+"</script></body>"));
const out=cp.execFileSync(process.env.CHROME_BIN||"google-chrome",["--headless","--no-sandbox","--disable-dev-shm-usage","--disable-gpu","--virtual-time-budget=2000","--dump-dom","file://"+file],{encoding:"utf8",timeout:30000,stdio:["ignore","pipe","ignore"]});
assert.match(out,/data-test="PASS"/,out.slice(-3500));console.log("PASS: export blockers, local status and retry, busy state, optional sections, immediate eligibility edits");
