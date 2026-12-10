"use strict";
const fs=require("node:fs"),cp=require("node:child_process"),assert=require("node:assert/strict");
const model=fs.readFileSync("assets/js/shared/match-lineup-model.js","utf8"),forecast=fs.readFileSync("assets/js/shared/registration-forecast.js","utf8"),charts=fs.readFileSync("assets/js/pages/match-creation-charts.js","utf8"),css=fs.readFileSync("assets/css/match-creation-analyzer.css","utf8");
const source=charts.replace("  observer = new MutationObserver(schedulePatch);","  globalThis.test={readUpcomingRegistrationData,buildUpcomingChartSection,openChartMatchOverlay};return;\n  observer = new MutationObserver(schedulePatch);");
assert.notEqual(source,charts);
const fixture=`
(async()=>{
 const $=s=>document.querySelector(s),check=(v,m)=>{if(!v)throw Error(m)};
 const date=new Date(),key=[date.getFullYear(),String(date.getMonth()+1).padStart(2,"0"),String(date.getDate()).padStart(2,"0")].join("-");
 const F=globalThis.P2K_REGISTRATION_FORECAST;
 const row=i=>({name:"Long match name "+i+" — Championship competition team with a long title",opponentName:"Opponent with a very long club name",boards:20,dateKey:key,status:"registered",detailState:"loaded",startTime:Date.now()/1000,webUrl:"https://www.chess.com/club/matches/"+i,registrationForecast:{members:30,opponents:20,forecast:F.forecast(20,.8,.05,.15)}});
 try{
 window.P2K_MATCH_CREATION_CHART_BUCKETS={registration:Array.from({length:25},(_,i)=>row(i+1))};
 const section=test.buildUpcomingChartSection(test.readUpcomingRegistrationData());$("#p2kCreationResults").append(section);
 for(const [mode,headers] of [["matches",["Match"]],["boards",["Match","Boards"]],["members",["Match","Members"]],["points",["Match","Win","Points"]]]){
 section.querySelector('[data-upcoming-chart-mode="'+mode+'"]').click();await test.openChartMatchOverlay(section.querySelector(".p2k-chart-bar"),{acquire:false});
 const overlay=$(".p2k-chart-match-overlay"),wrap=overlay.querySelector(".p2k-chart-match-table-wrap"),dialog=overlay.querySelector(".p2k-chart-match-dialog");
 check(overlay.parentNode.id==="p2kCreationAnalyzer","outside chart clipping");check([...overlay.querySelectorAll("th")].map(x=>x.textContent).join("|")===headers.join("|"),"context columns "+mode);
 check(wrap.scrollHeight>wrap.clientHeight,"list can scroll");wrap.scrollTop=wrap.scrollHeight;
 const last=wrap.querySelector("tbody tr:last-child").getBoundingClientRect(),box=wrap.getBoundingClientRect(),d=dialog.getBoundingClientRect();
 check(last.bottom<=box.bottom+2&&last.top>=box.top-2,"last row reachable "+JSON.stringify({last:last.toJSON(),box:box.toJSON()}));
 check(d.bottom<=window.innerHeight+2&&wrap.scrollWidth<=wrap.clientWidth+2,"viewport fit/no horizontal scroll");
 overlay.querySelector(".p2k-chart-match-close").click();check(!$(".p2k-chart-match-overlay"),"close");
 }
 window.P2K_MATCH_CREATION_CHART_BUCKETS.registration=[{...row(1),registrationForecast:null}];
 section.querySelector('[data-upcoming-chart-mode="points"]').click();
 let finish;window.P2K_MATCH_CREATION_TARGETED_DETAIL={load:()=>new Promise(r=>finish=r)};
 const promise=test.openChartMatchOverlay(section.querySelector(".p2k-chart-bar"));
 $(".p2k-chart-match-close").click();finish({loaded:1});await promise;check(!$(".p2k-chart-match-overlay"),"late reopen");
 document.body.dataset.result="PASS";
 }catch(e){document.body.dataset.result="FAIL";document.body.append(e.stack);}
})()
`;
const file="/tmp/p2k-rfri-modal.html";fs.writeFileSync(file,"<!doctype html><meta charset=utf-8><meta name=viewport content='width=device-width, initial-scale=1'><style>"+css+"</style><div id=p2kCreationAnalyzer><div id=p2kCreationResults></div></div><script>"+model+"</script><script>"+forecast+"</script><script>"+source+"</script><script>"+fixture+"</script>");
for(const size of ["390,700","1280,800"]){const output=cp.execFileSync(process.env.CHROME_BIN||"google-chrome",["--headless","--no-sandbox","--disable-dev-shm-usage","--disable-gpu","--window-size="+size,"--virtual-time-budget=1500","--dump-dom","file://"+file],{encoding:"utf8",timeout:30000,stdio:["ignore","pipe","ignore"]});assert.match(output,/data-result="PASS"/,output.slice(-3500));}
console.log("PASS: responsive contextual modal, long names, reachable final row and no late reopening");
