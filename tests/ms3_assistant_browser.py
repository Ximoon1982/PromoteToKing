#!/usr/bin/env python3
"""Real Match Assistant UI and recommendation renderer with deterministic match fixtures."""
import os,re,shutil
from pathlib import Path
from urllib.parse import urlparse
from playwright.sync_api import sync_playwright,expect
ROOT=Path(__file__).resolve().parents[1]
HTML=re.sub(r'<script\b[^>]*>.*?</script>','',(ROOT/'FindMatch.htm').read_text(),flags=re.S|re.I)
FIXTURE=r'''() => {
 const user="samplepromoter";
 const club="https://api.chess.com/pub/club/promote-to-king";
 const url=id=>"https://api.chess.com/pub/match/"+id;
 const makeTeam=(slug,ratings,locked=false)=>({"@id":"https://api.chess.com/pub/club/"+slug,name:slug==="promote-to-king"?"Promote to King":slug,players:ratings.map((r,i)=>({username:slug+i,rating:r})),locked,score:0});
 // Use future start dates relative to the run; fixtures are not real matches.
 const start=Math.floor(Date.now()/1000)+86400;
 const spec=[
  [901,"1WL U1800 R2: Promote to King vs Sample Knights","chess",1,1800,false],
  [902,"Promote to King vs Sample Bishops","chess",3,1800,false],
  [903,"TCMAC Chess960: Promote to King vs Sample Rooks","chess960",2,1800,false],
  [904,"1WL U1200: Promote to King vs Sample Pawns","chess",1,1200,false],
  [905,"1WL U1800: Promote to King vs Sample Kings","chess",1,1800,true],
  [906,"Promote to King vs Sample Queens","chess",0,1800,false],
 ];
 const matches=Object.fromEntries(spec.map(([id,name,rules,days,max_rating,locked])=>[id,{"@id":url(id),url:"https://www.chess.com/club/matches/"+id,name,status:"registration",start_time:start,time_class:"daily",settings:{rules,time_class:"daily",time_control:days?"1/"+(days*86400):"",min_team_players:3,max_rating},teams:{team1:makeTeam("promote-to-king",[1100],locked),team2:makeTeam("sample-opponent-"+id,[1050,1090,1130,1150])}}]));
 window.calls=[];
 const list={registered:spec.map(([id,name])=>({"@id":url(id),name,time_class:"daily",start_time:start}))};
 const response=async(u)=>{calls.push(String(u));if(u.endsWith("/matches"))return list;if(u.endsWith("/clubs"))return {clubs:[{"@id":club}]};if(u.includes("/match/"))return matches[u.split("/").pop()];return {username:user}};
 window.P2K_SITE_CONFIG={clubSlug:"promote-to-king",api:{defaultAttempts:1},leagueAcronyms:["1WL","TCMAC"]};
 window.P2K_API_CLIENT={json:response,processPriority:async(items,worker,options)=>{
  const succeeded=[],failures=[];
  for(let i=0;i<items.length;i++){
   try{succeeded.push({item:items[i],index:i,value:await worker(items[i],i)});}
   catch(error){failures.push({item:items[i],error})}
   options.onProgress?.({settled:i+1,total:items.length,state:"succeeded"});
  }
  return {succeeded,failures,pending:[],cancelled:false};
 }};
 window.P2K_AUTH={mode:"real-oauth",getSession:()=>({username:user}),getCsrf:()=>"fixture"};
}'''
defaults=dict(timezone="automatic",variant="all",category="all",duration="all",eligibility="eligible")
preferences=defaults.copy()
reads=[]
with sync_playwright() as pw:
 exe=os.environ.get('CHROMIUM') or shutil.which('chromium') or shutil.which('google-chrome')
 browser=pw.chromium.launch(executable_path=exe,headless=True,args=['--no-sandbox'])
 page=browser.new_page(bypass_csp=True,viewport={'width':1050,'height':1000},timezone_id='UTC')
 errors=[];page.on('pageerror',lambda e: errors.append(str(e)))
 def route(r):
  path=urlparse(r.request.url).path
  if path=='/api/member-preferences/':
   reads.append(path);r.fulfill(json={'ok':True,'username':'samplepromoter','revision':1,'preferences':preferences})
  elif path.endswith('player-clubs.php'):r.fulfill(json={'ok':True,'fresh':True,'clubs':[{'@id':'https://api.chess.com/pub/club/promote-to-king'}]})
  elif path.endswith('player-stats.php'):r.fulfill(json={'ok':True,'chess_daily':{'last':{'rating':1600}},'chess960_daily':{'last':{'rating':1550}}})
  elif path.endswith('detailed-match-analysis.php'):r.fulfill(json={'allowed':False})
  elif path=='/FindMatch.htm':r.fulfill(status=200,content_type='text/html',body=HTML)
  elif path=='/parent':r.fulfill(status=200,content_type='text/html',body='<iframe id="assistant" title="Assistant"></iframe>')
  else:
   asset=ROOT/path.lstrip('/')
   if asset.is_file():r.fulfill(path=str(asset))
   else:r.abort()
 page.route('**/*',route)
 def install(target):
  target.evaluate(FIXTURE)
  for asset in ['shared/member-preferences.js','shared/info-popover.js','pages/find-match.js']:
   target.add_script_tag(path=str(ROOT/'assets/js'/asset))
 def setup():
  page.goto('http://ms3.test/FindMatch.htm')
  install(page);page.locator('#p2kUsername').fill('samplepromoter')
 def search(target):
  target.locator('#p2kSearchButton').click()
  expect(target.locator('#p2kSearchButton')).to_have_text('Refresh matches',timeout=20000)
  expect(target.locator('#p2kSearchButton')).to_be_enabled()
 def titles(target):return target.locator('.match-title').all_text_contents()
 setup()
 shots=os.getenv('MS3_SCREENSHOTS')
 if shots:
  out=Path(shots)/'match-assistant';out.mkdir(parents=True,exist_ok=True)
  page.locator('#p2kMatchAssistant').screenshot(path=str(out/'01-filters.png'))
 search(page)
 assert len(reads)==1
 expect(page.locator('.match-card')).to_have_count(4)
 assert all('Pawns' not in t and 'Kings' not in t for t in titles(page))
 assert re.search(r'days? per move',page.locator('.match-details').first.inner_text())
 if shots:page.locator('#p2kResults').screenshot(path=str(out/'02-results.png'))
 calls=page.evaluate('calls.length')
 page.locator('input[name=p2kCategory][value=league]').check()
 page.locator('input[name=p2kDuration][value=short]').check()
 expect(page.locator('.match-card')).to_have_count(2)
 page.locator('input[name=p2kEligibility][value=all]').check()
 page.locator('input[name=p2kRecommendationFilter][value=all]').check()
 expect(page.locator('.match-card')).to_have_count(4)
 outside=page.locator('.match-card').filter(has_text='Sample Pawns')
 expect(outside).to_contain_text('Outside rating range')
 expect(outside.locator('.recommendation-line')).to_have_count(0)
 locked=page.locator('.match-card').filter(has_text='Sample Kings')
 expect(locked).to_contain_text('Registration locked')
 expect(locked.locator('.recommendation-line')).to_have_count(0)
 assert page.evaluate('calls.length')==calls
 # Account defaults are read on a new view and applied before match filtering.
 preferences.update(timezone='America/New_York',variant='classical',category='league',duration='short',eligibility='all')
 setup();search(page)
 expect(page.locator('input[name=p2kMatchType][value=classical]')).to_be_checked()
 expect(page.locator('input[name=p2kEligibility][value=all]')).to_be_checked()
 expect(page.locator('input[name=p2kRecommendationFilter][value=all]')).to_be_checked()
 expect(page.locator('.match-card')).to_have_count(3)
 assert 'GMT-5' in page.locator('.start-date').first.inner_text() or 'EST' in page.locator('.start-date').first.inner_text() or 'GMT-4' in page.locator('.start-date').first.inner_text() or 'EDT' in page.locator('.start-date').first.inner_text()
 # Embedded hidden dashboard engine: all-information browsing never contaminates top five.
 page.goto('http://ms3.test/parent');page.evaluate('''() => {window.P2K_AUTH={mode:"real-oauth",getSession:()=>({username:"samplepromoter"})};window.messages=[];window.addEventListener("message",e=>{if(e.origin===location.origin&&e.data?.type==="p2k-dashboard-recommendations")messages.push(e.data)});document.getElementById("assistant").src="/FindMatch.htm?dashboardRecommendations=1&username=samplepromoter";}''')
 frame=page.locator('#assistant').element_handle().content_frame()
 frame.wait_for_selector('#p2kSearchButton')
 install(frame)
 expect(frame.locator('#p2kSearchButton')).to_have_text('Refresh matches',timeout=20000)
 page.wait_for_function('messages.some(m=>m.recommendations.length===1)')
 top=page.evaluate('messages.filter(m=>m.recommendations.length).at(-1).recommendations')
 assert len(top)==1 and 'Sample Knights' in top[0]['name'],top
 assert ('GMT-5' in top[0]['startTimeLabel'] or 'EST' in top[0]['startTimeLabel'] or 'GMT-4' in top[0]['startTimeLabel'] or 'EDT' in top[0]['startTimeLabel'])
 count=frame.evaluate('calls.length')
 page.evaluate('''() => document.getElementById("assistant").contentWindow.postMessage({type:"p2k-member-preferences-saved",username:"samplepromoter",preferences:{timezone:"UTC",variant:"chess960",category:"league",duration:"short",eligibility:"eligible"}},location.origin)''')
 page.wait_for_function('messages.some(m=>m.recommendations.some(r=>r.name.includes("Sample Rooks")))')
 assert frame.evaluate('calls.length')==count
 assert not errors,errors
 browser.close()
 print('PASS MS3 Match Assistant: account defaults, category/time/eligibility filters, no reacquisition, safe ineligible labels, timezone and top-five eligibility, save re-filtering')
