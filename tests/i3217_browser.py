"""Actual analyzer document and JavaScript with deterministic mocked acquisition."""
import json,re,sys,os
from pathlib import Path
from playwright.sync_api import sync_playwright
ROOT=Path(sys.argv[1]) if len(sys.argv)>1 else Path(__file__).resolve().parents[1]
FALLBACK=Path(sys.argv[2]) if len(sys.argv)>2 else ROOT
fixture=json.loads((Path(__file__).parent/'i2217_fairplay_fixture.json').read_text())
fixture['name']='Example match'
reg={'status':'registration','name':'Registration','boards':2,'settings':{'rules':'chess','min_team_players':1},'teams':{'team1':{'name':'Team 1','players':[{'username':'a','rating':1500},{'username':'b','rating':1300}]},'team2':{'name':'Team 2','players':[{'username':'c','rating':1400},{'username':'d','rating':1200}]}}}
mock='''window.statsReads=0;window.matchReads=0;window.successes={};window.batchSizes=[];window.deadline=Date.now()+60000;
window.P2K_API_CLIENT={json:async()=>({}),jsonDetailed:async(url,opts)=>{
 if(url.endsWith('/stats')){
   if(opts.cacheMode==='cache-only')throw Error('cache miss');
   const name=decodeURIComponent(url.split('/').at(-2));window.statsReads++;
   if(Date.now()<window.deadline&&(!name.startsWith('t2')||Object.keys(window.successes).length>=2))
      throw Object.assign(Error('deferred'),{deferred:true,notBeforeMs:window.deadline});
   window.successes[name]=(window.successes[name]||0)+1;
   return {data:{chess_daily:{last:{rating:name.startsWith('t1')?1700:1500}}},fetchedAt:Date.now()};
 }
 if(++window.matchReads===1)throw Object.assign(Error('deferred'),{deferred:true,notBeforeMs:Date.now()+10});
 return {data:window.example,fetchedAt:Date.now(),sourceCheck:{freshness:'recent',route:'OAuth',status:200,checkedAt:Date.now()}};
},processPriority:async(names,worker,opts)=>{window.batchSizes.push(names.length);const pending=[],failures=[];
 for(const item of names)try{await worker(item);}catch(error){
 if(error.deferred){pending.push({item});opts.onProgress({item,state:'deferred',error});}else failures.push({item,error});}
 return {pending,failures};}};'''
html=(ROOT/'AnalyzeMatch.html').read_text()
# Keep real layout and actual forecast scripts, replace unrelated account/transport
# setup with deterministic mocks. The test makes no external API calls.
html=re.sub(r'<script[^>]+src="([^"]+)"[^>]*></script>', lambda m:m.group(0) if any(x in m[1] for x in ('match-lineup-model.js','ongoing-match-projection.js','pages/analyze-match.js','match-history-ui.js')) else '',html)
html=html.replace('<script src="assets/js/shared/match-lineup-model.js', '<script src="/fixture.js"></script><script src="assets/js/shared/match-lineup-model.js',1)
def handle(route):
    from urllib.parse import urlparse
    p=urlparse(route.request.url).path.lstrip('/')
    if p=='AnalyzeMatch.html':return route.fulfill(status=200,content_type='text/html',body=html)
    if p=='fixture.js':return route.fulfill(status=200,content_type='application/javascript',body='window.example='+json.dumps(fixture)+';window.reg='+json.dumps(reg)+';'+mock)
    if p.endswith('analyzer-green-ratings.php'):return route.fulfill(status=200,content_type='application/json',body='{"ok":true,"ratings":{}}')
    file=ROOT/p
    if not file.is_file():file=FALLBACK/p
    if file.is_file():return route.fulfill(path=file)
    return route.fulfill(status=404,body='')
with sync_playwright() as pw:
    browser=pw.chromium.launch(executable_path=os.environ.get('CHROMIUM') or None,args=['--no-sandbox'])
    page=browser.new_page(viewport={'width':1200,'height':1000})
    errors=[];page.on('pageerror',lambda e:errors.append(str(e)))
    page.route('**/*',handle)
    page.clock.install()
    page.goto('https://p2k.test/AnalyzeMatch.html?match=2017912')
    body=page.locator('#p2kResults')
    page.get_by_text('Official Fair Play adjustments included on 1 board',exact=False).wait_for()
    assert page.evaluate('window.matchReads')==2
    assert '210 / 282 games completed · 72 remaining' in body.inner_text()
    assert '113.5' in body.inner_text() and '96.5' in body.inner_text()
    assert '149.5' in body.inner_text() and '132.5' in body.inner_text()
    assert 'neutral-only estimate' in body.inner_text()
    assert 'Team 1: 0/47 · Team 2: 2/47' in body.inner_text()
    assert '2 current · 92 pending · 0 failed · 0 unavailable' in body.inner_text()
    assert 'Comparative rating plots are unavailable' in body.inner_text()
    assert body.locator('[data-chart-type="cumulative"]').count()==0
    assert page.evaluate('window.statsReads')==94
    page.clock.fast_forward(61000)
    page.get_by_role('button',name='Resume rating acquisition').click()
    page.get_by_text('94 current · 0 pending · 0 failed · 0 unavailable',exact=False).wait_for()
    assert 'Team 1: 47/47 · Team 2: 47/47' in body.inner_text()
    assert 'neutral-only estimate' not in body.inner_text()
    assert body.locator('[data-chart-type="cumulative"]').count()==1
    assert body.locator('[data-chart-type="distribution"]').count()==1
    assert page.evaluate('window.batchSizes')==[94,92]
    assert page.evaluate('Object.values(window.successes).every(v=>v===1)')
    assert page.evaluate('window.matchReads')==2
    body.locator('[data-chart-type="cumulative"]').click()
    assert '47/47' in page.locator('#p2kChartModalBody').inner_text()
    page.locator('#p2kChartModalClose').click()
    page.locator('#p2kTeamChoices input[value="team2"]').check()
    assert 'Team 2: 47/47 · Team 1: 47/47' in body.inner_text()
    assert page.evaluate('window.statsReads')==186
    assert not errors,errors
    browser.close()
print('PASS I3 browser: deferred match acquisition; initial 2/94, hide misleading plots; resume 92 without reacquiring; paired ratings, charts, modal and corrected score retained.')
