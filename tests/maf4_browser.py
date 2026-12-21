#!/usr/bin/env python3
"""Real Open Match Analyzer, browser cache, coordinator, OAuth batching and transport.
Only upstream network responses are simulated; no real authentication or API calls."""
import os,re,shutil
from pathlib import Path
from playwright.sync_api import sync_playwright,expect
ROOT=Path(__file__).resolve().parents[1]
HTML=re.sub(r'<script\b[^>]*>.*?</script>','',(ROOT/'AnalyzeMatch.html').read_text(),flags=re.S|re.I)
URL='https://api.chess.com/pub/match/5012416'
FIXTURE=r'''() => {
 const url="https://api.chess.com/pub/match/5012416";
 const team=(slug,name,n)=>({"@id":"https://api.chess.com/pub/club/"+slug,name,players:Array.from({length:n},(_,i)=>({username:slug+i,rating:1500+i})),score:0,locked:false});
 const match=n=>({"@id":url,url:"https://www.chess.com/club/matches/5012416",name:"P2K vs Chanquete",status:"registration",start_time:Date.now()/1000+86400,boards:3,settings:{min_team_players:1,max_rating:1800,time_class:"daily"},teams:{team1:team("promote-to-king","Promote to King",n),team2:team("chanquete","Chanquete",3)}});
 window.mock={n:5,fail:false,ack:true,age:42,rows:[],direct:[],hold:null,observations:[]};
 const reply=(status,body,headers={})=>new Response(body,{status,headers});
 const nativeFetch=async(u,o)=>{
   if(o.method==="POST"){
     const requests=JSON.parse(o.body).requests;
     const results=await Promise.all(requests.map(async row=>{
       const isMatch=row.url===url, n=mock.n;
       if(isMatch){mock.rows.push(row);if(mock.hold&&!row.fresh_match)await mock.hold;}
       const status=isMatch&&mock.fail?503:!row.fresh_match&&row.headers["if-none-match"]?304:200;
       return {...row,status,headers:{"content-type":"application/json","age":String(mock.age),"date":new Date().toUTCString(),"etag":"v"+n},body:status===200?JSON.stringify(isMatch?match(n):{}):"",fresh_match:mock.ack&&row.fresh_match===true,upstream_checked_at_ms:Date.now()};
     }));
     return reply(200,JSON.stringify({ok:true,results,launched:results.length,elapsed_ms:10}));
   }
   if(u===url){
     mock.direct.push({cache:o.cache,conditional:o.headers.has("If-None-Match")});
     if(mock.fail)throw Object.assign(Error("network"),{category:"network",retryable:true});
     return reply(200,JSON.stringify(match(mock.n)),{"age":String(mock.age),"content-type":"application/json"});
   }
   return reply(200,"{}");
 };
 window.P2K_SITE_CONFIG={api:{defaultAttempts:1},clubSlug:"promote-to-king"};
 window.P2K_AUTH={realOAuth:true,getSession:()=>({oauthVerified:true}),getCsrf:()=>"fixture"};
 const err=(message,props={})=>Object.assign(Error(message),props);
 const deps={nativeFetch,maxConcurrency:12,integer:(v,d)=>Number(v)||d,apiError:err,abortError:()=>err("aborted",{name:"AbortError"}),timeoutError:()=>err("timeout",{category:"timeout"}),normalizeError:e=>e,emitConcurrencyChange(){},configuredConcurrency:()=>1,adaptiveConcurrency:()=>1,retryAfterDeadline:()=>0};
 const oauth=P2K_API_MODULES.oauthContext.create(deps);window.oauth=oauth;oauth.setEnabled(true);
 const counters={requests:0,fetches:0,conditionalFetches:0,cacheHits:0,cacheStaleHits:0,cacheMisses:0,staleIfErrorFallbacks:0,cancellations:0,retries:0};
 const t=P2K_API_MODULES.transport.create({...deps,defaultTimeoutMs:5000,jsonpEnabled:false,counters,normalizeUrl:u=>u,isCancelled:e=>e.name==="AbortError",categoryForStatus:status=>({category:status>=500?"server":"http",retryable:status>=500}),oauthSessionActive:oauth.sessionActive,executeOAuthGateway:oauth.executeGateway,waitForRealOAuthDecision:oauth.waitForRealDecision,oauthBearerMode:oauth.isBearerMode});
 const api=P2K_API_MODULES.requestCoordinator.create({...deps,defaultAttempts:1,defaultTimeoutMs:5000,retryBaseDelayMs:0,counters,normalizeUrl:u=>u,activityAwareOptions:o=>({options:o,cleanup(){}}),isTransient:e=>["server","network","timeout"].includes(e.category),isCancelled:e=>e.name==="AbortError",recordError(){},recordWarning(){},delay:async()=>{},jitter:()=>0,waitUntil:async()=>{},endpointPriority:()=>0,schedule:task=>task(),fetchSnapshot:t.fetchSnapshot,cachedData:e=>JSON.parse(e.body),queueObservation:(u,data,detail)=>mock.observations.push({u,state:detail.cacheState}),noteSuccess(){},noteTransientFailure(){}});
 window.P2K_API_CLIENT=api;
 window.seed=async()=>P2K_API_CACHE.put({url,body:JSON.stringify(match(3)),fetchedAt:Date.now()-200,status:200,etag:"old",lastModified:"yesterday",transport:"fetch"});
}'''
with sync_playwright() as pw:
 exe=os.environ.get('CHROMIUM') or shutil.which('chromium') or shutil.which('google-chrome')
 browser=pw.chromium.launch(executable_path=exe,headless=True,args=['--no-sandbox'])
 page=browser.new_page(bypass_csp=True,timezone_id="Europe/Berlin")
 page.route('**/*',lambda route:route.fulfill(status=200,content_type='text/html',body=HTML) if route.request.is_navigation_request() else route.abort())
 page.goto('http://maf4.test/AnalyzeMatch.html')
 for name in ['api-cache','api-transport','api-request-coordinator','api-oauth-context','match-lineup-model']:
  page.add_script_tag(path=str(ROOT/'assets/js/shared'/f'{name}.js'))
 page.evaluate(FIXTURE);page.evaluate('seed()')
 # Start ordinary conditional request before explicitly analyzing. It must not be joined.
 page.evaluate(f'()=>{{mock.hold=new Promise(r=>window.releaseOld=r);window.old=P2K_API_CLIENT.jsonDetailed({URL!r},{{cacheMode:"network-only"}})}}')
 page.wait_for_function('mock.rows.length===1')
 page.add_script_tag(path=str(ROOT/'assets/js/pages/analyze-match.js'))
 button=page.locator('#p2kAnalyzeButton');status=page.locator('#p2kStatusText');results=page.locator('#p2kResults')
 page.locator('#p2kMatchReference').fill('5012416')
 def analyze():
  button.click();expect(button).to_be_enabled(timeout=15000)
 def count(n):
  assert re.search(r'Registered players\s+'+str(n)+r'\s+3',results.inner_text()),results.inner_text()[:1000]
 analyze();count(5);expect(status).to_contain_text('HTTP 200');expect(status).to_contain_text('upstream cache age 42s')
 assert page.evaluate('mock.rows[1].fresh_match===true && !mock.rows[1].headers["if-none-match"] && !mock.rows[1].headers["if-modified-since"]')
 page.evaluate('releaseOld()');page.evaluate('old')
 page.evaluate('mock.n=7;mock.age=0');analyze();count(7)
 assert page.evaluate('mock.rows.length===3')
 page.locator('#p2kTeamChoices input[value="team2"]').check();assert page.evaluate('mock.rows.length===3')
 page.locator('#p2kTeamChoices input[value="team1"]').check()
 page.evaluate('mock.fail=true');analyze();count(7);expect(status).to_contain_text('live refresh failed');expect(status).not_to_contain_text('API response received')
 page.evaluate('mock.fail=false;mock.ack=false');analyze();count(7);expect(status).to_contain_text('live refresh failed')
 page.evaluate('oauth.setEnabled(false);mock.n=9;mock.ack=true');analyze();count(9);expect(status).to_contain_text('public API')
 assert page.evaluate('mock.direct.length===1 && mock.direct[0].cache==="no-store" && !mock.direct[0].conditional')
 # Other endpoints don't inherit a fresh match policy, even if the option is supplied.
 page.evaluate('async()=>await P2K_API_CLIENT.jsonDetailed("https://api.chess.com/pub/club/promote-to-king",{freshMatch:true,cacheMode:"network-only"})')
 browser.close()
 print('PASS MAF4: fresh OAuth acquisition independent of pending cache request, repeated lineups, source headers, perspective reuse, degraded gateway/fallback, anonymous no-store')
