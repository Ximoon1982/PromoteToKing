#!/usr/bin/env python3
"""Exercise the actual Match Creation Analyzer UI with deterministic API fixtures."""
import os,re,shutil
from pathlib import Path
from playwright.sync_api import sync_playwright,expect
ROOT=Path(__file__).resolve().parents[1]
HTML=re.sub(r'<script\b[^>]*>.*?</script>','',(ROOT/'MatchCreationAnalyzer.htm').read_text(),flags=re.S|re.I)
FIXTURE=r'''() => {
 const id="5010288",other="5014960",url=id=>"https://api.chess.com/pub/match/"+id;
 const makeTeam=(slug,ratings)=>({"@id":"https://api.chess.com/pub/club/"+slug,name:slug,players:ratings.map((r,i)=>r==null?{username:slug+i}:{username:slug+i,rating:r}),score:0});
 const start=Math.floor(Date.now()/1000)+86400;
 const list={registered:[id,other].map((id,i)=>({"@id":url(id),name:i?"Chessfighters":"Team Italia",opponent:"https://api.chess.com/pub/club/"+(i?"chessfighters":"team-italia"),time_class:"daily",start_time:start})),in_progress:[],finished:[]};
 const match=(id)=>({"@id":url(id),id:Number(id),name:id==="5010288"?"Team Italia":"Chessfighters",status:"registration",start_time:start,boards:id==="5010288"?43:2,settings:{max_rating:1400,min_team_players:1,time_class:"daily"},teams:{team1:makeTeam("promote-to-king",id==="5010288"?[...Array(46).fill(1250),null,null,null]:[1250,window.rating]),team2:makeTeam(id==="5010288"?"team-italia":"chessfighters",Array(id==="5010288"?43:2).fill(1100))}});
 window.rating=null;window.calls=[];
 const response=async(u,o={})=>{if(o.cacheProbe)throw Object.assign(Error("miss"),{code:"CACHE_MISS"});calls.push({u,mode:o.cacheMode});return {data:u.includes("/club/")?list:match(u.split("/").pop()),cacheState:"REFRESH",fetchedAt:Date.now(),transport:"fetch"}};
 window.P2K_SITE_CONFIG={api:{defaultAttempts:1},clubSlug:"promote-to-king"};
 window.P2K_API_CLIENT={jsonDetailed:response,json:async(u,o)=>(await response(u,o)).data,processPriority:async(items,worker,options)=>{
  const succeeded=[],failures=[],pending=[];
  for(let i=0;i<items.length;i++){
   try{succeeded.push({item:items[i],value:await worker(items[i],i,"",false)});}
   catch(error){failures.push({item:items[i],error})}
   options.onProgress?.({settled:i+1,total:items.length,item:items[i],state:"succeeded"})
  }
  return {succeeded,failures,pending,cancelled:false};
 }};
}'''
with sync_playwright() as pw:
 exe=os.environ.get('CHROMIUM') or shutil.which('chromium') or shutil.which('google-chrome')
 browser=pw.chromium.launch(executable_path=exe,headless=True,args=['--no-sandbox'])
 page=browser.new_page(bypass_csp=True);errors=[];page.on('pageerror',lambda e: errors.append(str(e)))
 page.route('**/*',lambda route:route.fulfill(status=200,content_type='text/html',body=HTML) if route.request.is_navigation_request() else route.abort())
 page.goto('http://maf3.test/MatchCreationAnalyzer.htm');page.evaluate(FIXTURE)
 for file in ['shared/match-lineup-model.js','shared/registration-forecast.js','pages/match-creation-analyzer.js','pages/match-creation-charts.js']:
  page.add_script_tag(path=str(ROOT/'assets/js'/file))
 button=page.locator('#p2kCreationAnalyzeButton')
 expect(button).to_be_enabled();button.click();expect(button).to_be_enabled(timeout=20000)
 bucket=page.evaluate('P2K_MATCH_CREATION_CHART_BUCKETS.registration')
 assert bucket[0]['registrationForecast']['forecast']['boards']==43,bucket
 assert bucket[1]['registrationForecast']['forecast'] is None,bucket
 assert page.evaluate('calls.filter(x=>x.u.includes("/match/")).every(x=>x.mode==="network-only")')
 d=page.locator('#p2kCreationTabPanel details').filter(has_text='Technical diagnostics');expect(d).to_have_count(1)
 assert d.evaluate('(e)=>!e.open')
 assert d.evaluate('(e)=>!!e.previousElementSibling')
 page.evaluate('window.rating=1300')
 day=bucket[1]['dateKey']
 result=page.evaluate('(day)=>P2K_MATCH_CREATION_TARGETED_DETAIL.load("registration",day,null,"points")',day)
 assert result['requested']==1 and result['loaded']==1,result
 bucket=page.evaluate('P2K_MATCH_CREATION_CHART_BUCKETS.registration')
 assert all(x['registrationForecast']['forecast'] for x in bucket),bucket
 assert not errors,errors
 browser.close()
 print('PASS MAF3 browser: known forecasts, targeted missing forecast refresh, folded diagnostics, registration revalidation')
