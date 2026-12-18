#!/usr/bin/env python3
"""Exercise real browser cache/coordinator and consecutive Analyze clicks (no live APIs)."""
import os,re,shutil
from pathlib import Path
from playwright.sync_api import sync_playwright,expect
ROOT=Path(__file__).resolve().parents[1]
JS=ROOT/'assets/js/shared'
HTML=re.sub(r'<script\b[^>]*>.*?</script>','',(ROOT/'AnalyzeMatches.htm').read_text(),flags=re.S|re.I)
URL='https://api.chess.com/pub/match/5008450'
FIXTURE=r'''() => {
  const matchUrl='https://api.chess.com/pub/match/5008450';
  const makeMatch = (n) => ({'@id':matchUrl,url:'https://www.chess.com/club/matches/5008450',name:'1WL P2K vs Chanquete',status:'registration',start_time:Date.now()/1000+86400,settings:{min_team_players:2,max_rating:1800},teams:{team1:{name:'Promote to King','@id':'https://api.chess.com/pub/club/promote-to-king',locked:false,players:Array.from({length:n},(_,i)=>({username:'p'+i,rating:1500+i}))},team2:{name:'Chanquete','@id':'https://api.chess.com/pub/club/chanquete',locked:false,players:[{username:'o1',rating:1500},{username:'o2',rating:1600},{username:'o3',rating:1700},{username:'o4',rating:1650}]}}});
  window.mock={n:3,fail:false,unchanged:false,delay:0,requests:[],modes:[],release:null};
  window.snapshot = (n, fetchedAt=Date.now())=>({url:matchUrl,body:JSON.stringify(makeMatch(n)),status:200,fetchedAt,transport:'fetch'});
  const err=(message,props={})=>Object.assign(new Error(message),props);
  const counters={requests:0,cacheHits:0,cacheStaleHits:0,cacheMisses:0,staleIfErrorFallbacks:0,cancellations:0,retries:0};
  const api=window.P2K_API_MODULES.requestCoordinator.create({
    defaultAttempts:1,defaultTimeoutMs:1000,retryBaseDelayMs:0,counters,integer:v=>Number(v)||1,normalizeUrl:u=>u,
    apiError:err,activityAwareOptions:o=>({options:o,cleanup(){}}),normalizeError:e=>e,isTransient:e=>e.transient===true,
    isCancelled:e=>e.name==='AbortError',abortError:()=>err('cancelled',{name:'AbortError'}),recordError(){},recordWarning(){},delay:async()=>{},jitter:()=>0,waitUntil:async()=>{},endpointPriority:()=>0,
    schedule:task=>task(),fetchSnapshot:async(url,cached)=>{
      mock.requests.push(url); if(mock.delay)await new Promise(r=>setTimeout(r,mock.delay));
      if(url===matchUrl){if(mock.fail)throw err('network unavailable',{category:'network',transient:true,retryable:true});if(mock.unchanged&&cached)return {...cached,fetchedAt:Date.now(),transport:'conditional-cache'};return snapshot(mock.n)}
      return {url,body:JSON.stringify({registered:[{'@id':matchUrl}]}),status:200,fetchedAt:Date.now(),transport:'fetch'};
    },cachedData:e=>JSON.parse(e.body),queueObservation(){},noteSuccess(){},noteTransientFailure(){}
  });
  const detailed=(url,options={})=>{mock.modes.push([url,options.cacheMode]);return api.jsonDetailed(url,options)};
  window.P2K_API_CLIENT={jsonDetailed:detailed,json:async(u,o)=>(await detailed(u,o)).data,processPriority:async(items,worker,options)=>{
    const succeeded=[],failures=[];for(let i=0;i<items.length;i++){try{succeeded.push({item:items[i],index:i,value:await worker(items[i])})}catch(error){failures.push({item:items[i],index:i,error})}options.onProgress?.({settled:i+1,total:items.length})}return {succeeded,failures,pending:[],cancelled:false}
  }};
  window.P2K_SITE_CONFIG={api:{defaultAttempts:1}};
  window.P2K_ANALYSIS_COORDINATOR={register:(key,handler)=>window.syncAnalysis=handler.refresh,complete(){}};
}'''

def setup(ctx,core=False):
 p=ctx.new_page();p.route('**/*',lambda route:route.fulfill(status=200,content_type='text/html',body=HTML) if route.request.is_navigation_request() else route.abort())
 p.goto('http://maf1.test/AnalyzeMatches.htm');p.add_script_tag(path=str(JS/'api-cache.js'));p.add_script_tag(path=str(JS/'api-request-coordinator.js'));p.evaluate(FIXTURE)
 if core:p.add_script_tag(path=str(JS/'upcoming-analysis-core.js'))
 return p

def analyze(p):
 p.locator('#p2kAnalyzeButton').click();expect(p.locator('#p2kAnalyzeButton')).to_be_enabled(timeout=20000)

def card(p,count):
 expect(p.locator('#p2kResults')).to_contain_text(f'Registered players: Promote to King {count} / Chanquete 4');expect(p.locator('.p2k-match-verification')).to_contain_text('Last verified:')

with sync_playwright() as pw:
 executable=os.environ.get('CHROMIUM') or shutil.which('chromium') or shutil.which('google-chrome')
 browser=pw.chromium.launch(executable_path=executable,headless=True,args=['--no-sandbox'])
 ctx=browser.new_context(timezone_id='Europe/Berlin',bypass_csp=True);p=setup(ctx,True)
 errors=[];p.on('pageerror',lambda e: errors.append(str(e)))
 analyze(p);card(p,3);before=re.search(r'P2K victory probability:\s*[\d.]+%',p.locator('#p2kResults').inner_text()).group(); first=p.evaluate(f'async()=> (await P2K_API_CACHE.get({URL!r})).fetchedAt')
 # A second click inside TTL must not return the old match or old predictions.
 p.evaluate('mock.n=5');analyze(p);card(p,5);assert re.search(r'P2K victory probability:\s*[\d.]+%',p.locator('#p2kResults').inner_text()).group()!=before
 assert p.evaluate(f'mock.modes.filter(x=>x[0]==={URL!r}).every(x=>x[1]==="network-only")')
 second=p.evaluate(f'async()=> (await P2K_API_CACHE.get({URL!r})).fetchedAt');assert second>first
 # Conditional unchanged still advances verification; stale fallback does not.
 p.evaluate('mock.unchanged=true');analyze(p);card(p,5);third=p.evaluate(f'async()=> (await P2K_API_CACHE.get({URL!r})).fetchedAt');assert third>second
 p.evaluate('mock.fail=true');analyze(p);card(p,5);expect(p.locator('.p2k-match-verification')).to_contain_text('Refresh failed; cached data retained');expect(p.locator('#p2kStatusText')).to_contain_text('1 match uses older cached data');assert p.evaluate(f'async()=> (await P2K_API_CACHE.get({URL!r})).fetchedAt')==third
 # Synchronization retains recent-cache economy, does not initiate same request.
 p.evaluate('mock.fail=false; mock.unchanged=false; window.beforeSync=mock.requests.length');p.evaluate('async()=>await syncAnalysis({synchronized:true})');card(p,5);assert p.evaluate('mock.requests.length-beforeSync')==2
 p.evaluate(f'async()=>{{await P2K_API_CACHE.put(snapshot(5,Date.now()-360000));mock.n=6;window.beforeSync=mock.requests.length}}');p.evaluate('async()=>await syncAnalysis({synchronized:true})');card(p,6);assert p.evaluate('mock.requests.length-beforeSync')==3
 assert not errors,errors
 # Distinct persistent pages: A has 6, B has 6 in memory; A obtains 7 and
 # B joins while A is in flight. B must read the actual new persisted payload.
 q=setup(ctx)
 q.evaluate(f'async()=> (await P2K_API_CACHE.get({URL!r})).fetchedAt');p.bring_to_front();p.evaluate('()=>{mock.n=7;mock.delay=1000;window.active=P2K_API_CLIENT.jsonDetailed("'+URL+'",{cacheMode:"network-only"});}');q.wait_for_function('P2K_API_CACHE.diagnostics().remoteInFlight>0');q.evaluate('()=>{window.joined=P2K_API_CLIENT.jsonDetailed("'+URL+'",{cacheMode:"network-only"});}');assert p.evaluate('async()=>(await active).data.teams.team1.players.length')==7
 joined=q.evaluate('async()=>{const r=await joined;return {n:r.data.teams.team1.players.length,at:r.fetchedAt,requests:mock.requests.length}}');assert joined['n']==7 and joined['at']>third and joined['requests']==0,joined
 # Subsequent peer refresh invalidates even a passive tab's memory cache.
 p.evaluate('mock.n=8;mock.delay=0');p.evaluate('async()=>await P2K_API_CLIENT.jsonDetailed("'+URL+'",{cacheMode:"network-only"})');q.wait_for_function(f'async()=>JSON.parse((await P2K_API_CACHE.get({URL!r})).body).teams.team1.players.length===8')
 ctx.close();browser.close()
 print('PASS MAF1: consecutive Analyze, conditional unchanged, retained fallback, fresh sync reuse, cross-tab coalescing and passive invalidation')
