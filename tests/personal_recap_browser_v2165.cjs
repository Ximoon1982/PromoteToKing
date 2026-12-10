"use strict";
const fs=require("node:fs"),cp=require("node:child_process"),assert=require("node:assert/strict");
const css=fs.readFileSync("assets/css/personal-recap.css","utf8"),rank=fs.readFileSync("assets/js/shared/rank-ladder.js","utf8"),js=fs.readFileSync("assets/js/pages/personal-recap.js","utf8"),html=fs.readFileSync("assets/recap/index.html","utf8");
const rk=(name,points,image)=>({name,points,image});
const d={schema:2,member:"ximoon",generated_at:"2026-12-10T00:00:00Z",provisional:true,daily:{points:186,games:280,wins:160,draws:52,losses:68,matches:140,matches_started:135,chess960_games:21,league_matches:87,league_points:120,team_wins:66,team_draws:8,team_losses:25,friendly_matches:53,leagues:[{name:"TCMAC",points:50,matches:30},{name:"1WL",points:40,matches:27},{name:"TMCL",points:30,matches:30}],unique_opponents:128,opposing_clubs:94,active_days:180,largest_match:{boards:377,name:"One World League — Grand Prix",url:"https://www.chess.com/club/matches/1"},opponent_boards_covered:140,opponent_boards_total:140,best_month:"2026-09",rank_start:rk("Rook",115,"/assets/images/ranks/04_Rook_100_points.png"),rank_end:rk("King",301,"/assets/images/ranks/06_King_250_points.png")},arena:{points:2600,arenas:120,wins:180,draws:30,losses:120,best_finish:1,podiums:5,results_covered:100,scraped_results_used:70,pairing_results_used:0,approximate_arenas:1,approximate_points:10,undated_arenas:0,best_month:"2026-08",rank_start:{...rk("Live Bishop",650,"/assets/images/live-ranks/03_Live_Bishop_500_points.png"),estimated:true,verified_points:640},rank_end:{...rk("Live Rook",3250,"/assets/images/live-ranks/04_Live_Rook_2500_points.png"),estimated:true,verified_points:3240}},months:Object.fromEntries(Array.from({length:12},(_,i)=>["2026-"+String(i+1).padStart(2,"0"),{daily_points:15.5,arena_points:216.67}])),activity:{daily:{"2026-01-01":2},arena:{"2026-12-10":1}},comparison:{members:500,axes:Object.fromEntries(["activity","performance","league","arena","consistency","diversity","daily_points"].map((k,i)=>[k,{percentile:i===3?null:60+i*5,members:499}]))},warnings:["Test coverage"]};
const check=String.raw`
(async()=>{
 const $=id=>document.getElementById(id);
 try{
 for(let i=0;i<100&&!$("pyrRecap").children.length;i++)await new Promise(r=>setTimeout(r,10));
 const deck=$("pyrRecap"),slides=[...deck.children],expected=window.expectedCards;
 if(slides.length!==expected)throw Error("card count "+slides.length+" "+$("pyrStatus").textContent);
 if(document.documentElement.scrollWidth>innerWidth+2)throw Error("page horizontal overflow");
 if(deck.clientWidth<250||deck.clientHeight<400)throw Error("unexpected deck viewport");
 for(const [i,s] of slides.entries()){if(Math.abs(s.getBoundingClientRect().width-deck.clientWidth)>2)throw Error("card width "+i+" "+s.getBoundingClientRect().width+"/"+deck.clientWidth);if(s.scrollWidth>s.clientWidth+2)throw Error("horizontal card overflow "+i);if(s.scrollHeight>s.clientHeight+30)throw Error("card vertical overflow "+i+" "+s.scrollHeight+"/"+s.clientHeight+" viewport "+innerWidth+"x"+innerHeight+" children "+[...s.children].map(c=>c.tagName+" "+c.className+" "+c.getBoundingClientRect().height).join("; "));}
 if(!deck.querySelector(".pyr-radar")||deck.querySelector(".pyr-heat").querySelectorAll("rect").length!==344)throw Error("missing visuals or incorrect date count");
 if(!deck.querySelector("img[data-rank-src]").src.includes("04_Rook_100_points"))throw Error("rank artwork");
 $("pyrNext").click();await new Promise(r=>setTimeout(r,100));if(Math.abs(deck.scrollLeft-deck.clientWidth)>3)throw Error("next arrow");
 $("pyrDots").lastElementChild.click();await new Promise(r=>setTimeout(r,100));if(Math.abs(deck.scrollLeft-(expected-1)*deck.clientWidth)>3||$("pyrPosition").textContent!==expected+" / "+expected)throw Error("last card");
 $("pyrPrev").click();await new Promise(r=>setTimeout(r,100));if(Math.abs(deck.scrollLeft-(expected-2)*deck.clientWidth)>3)throw Error("previous arrow");
 document.body.dataset.result="PASS";
 }catch(e){document.body.dataset.result="FAIL";document.body.append(e.stack);}
})()
`;
function fixture(data,count){return html.replace(/<link rel="stylesheet"[^>]+>/,'<style>'+css+'</style>').replace(/<script defer src="\/assets\/js\/shared\/rank-ladder.js"><\/script>/,'<script>'+rank+'</script>').replace(/<script defer src="\/assets\/js\/pages\/personal-recap.js[^>]+><\/script>/,'').replace('</body>','<script>window.expectedCards='+count+';window.fetch=async()=>({ok:true,json:async()=>({ok:true,preview:true,recap:'+JSON.stringify(data)+'})});</script><script>'+js+'</script><script>'+check+'</script></body>');}
for(const [width,height,live] of [[390,844,true],[360,740,true],[620,720,true],[390,844,false]]){
 const data=structuredClone(d);if(!live){data.arena.arenas=0;data.arena.rank_end.points=data.arena.rank_start.points;data.arena.points=0;data.arena.undated_arenas=0;}
 const inner=fixture(data,live?8:7);const outer='<!doctype html><meta charset=utf-8><iframe id="f" style="border:0;width:'+width+'px;height:'+height+'px"></iframe><script>document.getElementById("f").srcdoc='+JSON.stringify(inner).replace(/<\/script/gi,"<\\/script")+';let check=setInterval(()=>{let d=document.getElementById("f").contentDocument;if(d?.body?.dataset.result){document.body.dataset.result=d.body.dataset.result;document.body.append(d.body.dataset.result==="FAIL"?d.body.textContent:"");clearInterval(check);}},50);</script>';
 const file="/tmp/pyr-recap-browser.html";fs.writeFileSync(file,outer);const out=cp.execFileSync(process.env.CHROME_BIN||"google-chrome",["--headless","--no-sandbox","--disable-dev-shm-usage","--disable-gpu","--force-prefers-reduced-motion","--window-size=1280,950","--virtual-time-budget=3000","--dump-dom","file://"+file],{encoding:"utf8",timeout:30000,stdio:["ignore","pipe","ignore"]});assert.match(out,/data-result="PASS"/,out.slice(-3000));
}
console.log("PASS PYR: eight/seven swipe cards, real 390/360px iframe viewports, no horizontal overflow, rank art, calendar, arrows and final card");
