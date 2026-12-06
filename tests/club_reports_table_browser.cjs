// Real browser test of generated tables, independent of production data.
const fs=require("node:fs"),cp=require("node:child_process"),assert=require("node:assert/strict");
const source=fs.readFileSync("assets/js/admin/club-reports.js","utf8");
const fixture=source.replace(/init\(\);\s*\}\)\(\);/,"globalThis.crgTest={table};})();");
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
  for(const t of tables){check(t.getBoundingClientRect().width<=width+.5,"table width "+width);check(t.scrollWidth<=width+1,"table content overflow "+width);}
  check(host.scrollWidth<=width+1,"host overflow "+width);
 }
 fold.open=false;
 const ten=crgTest.table({title:"Ten",columns,rows:rows.slice(0,10)});check(!ten.querySelector("details"),"no fold when ten");
 const eleven=crgTest.table({title:"Eleven",columns,rows:rows.slice(0,11)});check(eleven.querySelector("details tbody").rows.length===1,"one folded row");
 const empty=crgTest.table({title:"Empty",columns,rows:[]});check(!empty.querySelector("table"),"empty result");
 const long=crgTest.table({title:"Trophies",columns:["Date","Award","League","Competition","Description"],rows:[["2026-12-01",{text:"Long award name",url:"https://www.chess.com"},"League","Long competition title","x".repeat(240)]]});host.append(long);check(long.querySelector("table").scrollWidth<=361,"long text wraps");
 document.body.setAttribute("data-test","PASS");
}catch(e){document.body.setAttribute("data-test","FAIL");document.body.append(e.stack);}
`;
const file="/tmp/crg-table-browser.html";fs.writeFileSync(file,"<!doctype html><meta charset=utf-8><style>body{font-family:Arial,sans-serif}</style><div id=host></div><script>"+fixture+"</script><script>"+test+"</script>");
const chrome=process.env.CHROME_BIN||"google-chrome";
const out=cp.execFileSync(chrome,["--headless","--no-sandbox","--disable-dev-shm-usage","--disable-gpu","--dump-dom","file://"+file],{encoding:"utf8",timeout:30000,stdio:["ignore","pipe","ignore"]});
assert.match(out,/data-test="PASS"/,out.slice(-2500));console.log("PASS: native folding, row preservation, 600px and 360px real-browser table widths");
