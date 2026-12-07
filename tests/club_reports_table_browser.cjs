// Real browser test of generated tables, independent of production data.
const fs=require("node:fs"),cp=require("node:child_process"),assert=require("node:assert/strict");
const source=fs.readFileSync("assets/js/admin/club-reports.js","utf8");
const fixture=source.replace(/init\(\);\s*\}\)\(\);/,"globalThis.crgTest={table,contents,anchor,nameList,publicationVisible};})();");
assert.notEqual(fixture,source);
const test=String.raw`
const host=document.getElementById("host"),columns=["#","Player","Points","W","D","L","Net wins","Games"];
const rows=Array.from({length:32},(_,i)=>[i+1,{text:"very_long_player_name_without_spaces_"+i,url:"https://www.chess.com/member/player"+i},123456.5,999,999,999,999,999]);
const check=(v,m)=>{if(!v)throw Error(m)};
try{
 const sample=crgTest.table({title:"Daily",columns,rows});host.append(sample);
 const tables=sample.querySelectorAll("table"),fold=sample.querySelector("details");
 check(tables.length===2,"two tables");check(tables[0].tBodies[0].rows.length===10,"first ten");
 check(tables[1].tBodies[0].rows.length===22,"remaining rows");
 check(fold&&!fold.open&&fold.querySelector("summary").textContent==="Show remaining 22 entries","native fold");
 check(tables[1].tBodies[0].rows[0].cells[0].textContent==="11","preserved ranking");
 check(tables[0].tHead.innerHTML===tables[1].tHead.innerHTML,"identical headings");
 for(const width of [600,360]){
  host.style.width=width+"px";fold.open=true;
  for(const t of tables){const region=t.parentElement;check(region.getBoundingClientRect().width<=width+.5,"scroll region width "+width);check(region.style.overflowX==="auto","native scrolling");check(t.getBoundingClientRect().width>=Math.min(width,parseFloat(t.style.minWidth))-.5,"readable width");if(width===360)check(region.scrollWidth>region.clientWidth,"wide mobile table scrolls");}
  check(host.scrollWidth<=width+1,"host overflow "+width);
 }
 fold.open=false;
 const ten=crgTest.table({title:"Ten",columns,rows:rows.slice(0,10)});check(!ten.querySelector("details"),"no fold when ten");
 const eleven=crgTest.table({title:"Eleven",columns,rows:rows.slice(0,11)});check(eleven.querySelector("details tbody").rows.length===1,"one folded row");
 const empty=crgTest.table({title:"Empty",columns,rows:[]});check(!empty.querySelector("table"),"empty result");
 const long=crgTest.table({title:"Trophies",columns:["Date","Award","League","Competition","Description"],rows:[["2026-12-01",{text:"Long award name",url:"https://www.chess.com"},"League","Long competition title","x".repeat(240)]]});host.append(long);check(long.querySelector("table").parentElement.clientWidth<=361,"long table region capped");const wide=crgTest.table({title:"Wide",columns:Array.from({length:12},(_,i)=>"Metric "+i),rows:[Array.from({length:12},(_,i)=>i)]});host.style.width="600px";host.append(wide);const region=wide.querySelector("table").parentElement;check(region.scrollWidth>region.clientWidth&&region.clientWidth<=600,"wide desktop table scrolls");const index=crgTest.contents([["daily","Daily leaders"],["tournaments","Medals"]]);host.append(index,crgTest.anchor("crg-section-daily"));check(index.querySelectorAll("a").length===2&&!index.open,"folded contents");check(index.querySelector("a").getAttribute("href")==="#crg-section-daily"&&document.getElementById("crg-section-daily"),"contents anchor");
 const names=crgTest.nameList({title:"Gold King",artwork:"https://www.promotetoking.org/assets/images/ranks/09_Gold_King_1500_points.png",names:["@ximoon","@other"]});host.append(names);check(names.querySelector("img")&&names.textContent.includes("@ximoon, @other")&&!names.querySelector("a"),"rank art and plain mentions");check(!crgTest.publicationVisible("daily-promotions",{state:"ready",data:{name_lists:[]}},{enabled:true,note:""}),"empty rank section hidden");check(crgTest.publicationVisible("daily-promotions",{state:"pending"},{enabled:true,note:""}),"pending rank visible");
 document.body.setAttribute("data-test","PASS");
}catch(e){document.body.setAttribute("data-test","FAIL");document.body.append(e.stack);}
`;
const file="/tmp/crg-table-browser.html";fs.writeFileSync(file,"<!doctype html><meta charset=utf-8><style>body{font-family:Arial,sans-serif}</style><div id=host></div><script>"+fixture+"</script><script>"+test+"</script>");
const chrome=process.env.CHROME_BIN||"google-chrome";
const out=cp.execFileSync(chrome,["--headless","--no-sandbox","--disable-dev-shm-usage","--disable-gpu","--dump-dom","file://"+file],{encoding:"utf8",timeout:30000,stdio:["ignore","pipe","ignore"]});
assert.match(out,/data-test="PASS"/,out.slice(-2500));console.log("PASS: native folding, row preservation, 600px/360px scroll regions, wide tables and contents anchors");
