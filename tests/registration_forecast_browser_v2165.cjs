"use strict";
const fs=require("node:fs"),cp=require("node:child_process"),assert=require("node:assert/strict");
const model=fs.readFileSync("assets/js/shared/match-lineup-model.js","utf8"),forecast=fs.readFileSync("assets/js/shared/registration-forecast.js","utf8"),charts=fs.readFileSync("assets/js/pages/match-creation-charts.js","utf8");
const source=charts.replace("  observer = new MutationObserver(schedulePatch);","  globalThis.test={readUpcomingRegistrationData,buildUpcomingChartSection,openChartMatchOverlay};return;\n  observer = new MutationObserver(schedulePatch);");
assert.notEqual(source,charts);
const fixture=String.raw`
(async()=>{
 const $=s=>document.querySelector(s),check=(v,m)=>{if(!v)throw Error(m)};
 const date=new Date(),key=[date.getFullYear(),String(date.getMonth()+1).padStart(2,"0"),String(date.getDate()).padStart(2,"0")].join("-");
 const record=(name,boards,registrationForecast)=>({name,boards,registrationForecast,dateKey:key,status:"registered",detailState:"loaded",opponentName:"Opponent",startTime:Date.now()/1000,webUrl:"https://www.chess.com/club/matches/1"});
 const F=globalThis.P2K_REGISTRATION_FORECAST;
 const data=()=>test.readUpcomingRegistrationData();
 try{
  window.P2K_MATCH_CREATION_CHART_BUCKETS={registration:[record("Match A",20,{members:30,opponents:20,forecast:F.forecast(20,.8,.05,.15)}),record("Unknown",null,null)]};
  const section=test.buildUpcomingChartSection(data());$("#p2kCreationResults").append(section);
  check(section.querySelectorAll("[data-upcoming-chart-mode]").length===4,"four selectors");
  section.querySelector('[data-upcoming-chart-mode="points"]').click();
  check(section.querySelector(".p2k-forecast-balance").textContent.includes("Forecast 100")&&section.querySelector(".p2k-forecast-balance").textContent.includes("Expected value 82"),"balance");
  check(section.querySelector(".p2k-forecast-balance").textContent.includes("Coverage 1/2"),"coverage");
  check(section.querySelector("svg circle")&&section.querySelector("svg").textContent.includes("100+?"),"uncertainty marker and incomplete data");
  const bar=section.querySelector(".p2k-chart-bar");await test.openChartMatchOverlay(bar,{acquire:false});
  const popup=document.querySelector(".p2k-chart-match-overlay");
  check(popup.querySelectorAll("th").length===3&&popup.textContent.includes("80.0%")&&popup.textContent.includes("100")&&!popup.textContent.includes("Eligible opponent"),"contextual drill-down");
  popup.querySelector(".p2k-chart-match-close").click();
  section.querySelector('[data-upcoming-chart-mode="members"]').click();
  check(section.querySelector(".p2k-forecast-balance").textContent.includes("30 eligible P2K registrations"),"own members independent of paired boards");
  check(section.querySelector("svg").textContent.includes("30+?"),"incomplete roster marking");
  window.P2K_MATCH_CREATION_CHART_BUCKETS.registration=[record("Missing",null,null)];
  section.querySelector('[data-upcoming-chart-mode="points"]').click();
  check(section.querySelector(".p2k-forecast-balance").textContent.includes("forecast unavailable"),"unknown is not zero");
  check(section.querySelector(".p2k-chart-average").textContent==="Average unavailable","no invented average");
  section.querySelector('[data-upcoming-chart-mode="matches"]').click();
  check(section.querySelector(".p2k-chart-average").textContent.includes("matches"),"existing mode");
  document.body.dataset.result="PASS";
 }catch(e){document.body.dataset.result="FAIL";document.body.append(e.stack);}
})()
`;
const file="/tmp/p2k-rfri-browser.html";
fs.writeFileSync(file,"<!doctype html><meta charset=utf-8><div id=p2kCreationAnalyzer><div id=p2kCreationResults></div></div><script>"+model+"</script><script>"+forecast+"</script><script>"+source+"</script><script>"+fixture+"</script>");
const output=cp.execFileSync(process.env.CHROME_BIN||"google-chrome",["--headless","--no-sandbox","--disable-dev-shm-usage","--disable-gpu","--virtual-time-budget=1500","--dump-dom","file://"+file],{encoding:"utf8",timeout:30000,stdio:["ignore","pipe","ignore"]});
assert.match(output,/data-result="PASS"/,output.slice(-3500));
console.log("PASS: Chromium registration graph controls, forecast markers, coverage, popup, current data switching, unavailable state");
