"""Actual analyzer document and JavaScript with deterministic mocked acquisition."""
import json,re,sys,os
from pathlib import Path
from playwright.sync_api import sync_playwright
ROOT=Path(sys.argv[1]) if len(sys.argv)>1 else Path(__file__).resolve().parents[1]
FALLBACK=Path(sys.argv[2]) if len(sys.argv)>2 else ROOT
fixture=json.loads((Path(__file__).parent/'i2217_fairplay_fixture.json').read_text())
fixture['name']='Example match'
reg={'status':'registration','name':'Registration','boards':2,'settings':{'rules':'chess','min_team_players':1},'teams':{'team1':{'name':'Team 1','players':[{'username':'a','rating':1500},{'username':'b','rating':1300}]},'team2':{'name':'Team 2','players':[{'username':'c','rating':1400},{'username':'d','rating':1200}]}}}
mock='''window.P2K_API_CLIENT={json:async()=>({}),jsonDetailed:async(url,opts)=>{
 if(url.endsWith('/stats')){if(opts.cacheMode==='cache-only')throw Error('cache miss');window.statsReads++;return {data:{chess_daily:{last:{rating:1600}}},fetchedAt:Date.now()};}
 return {data:url.endsWith('/1')?window.reg:window.example,fetchedAt:Date.now(),sourceCheck:{freshness:'recent',route:'OAuth',status:200,checkedAt:Date.now()}};
},processPriority:async(names,worker)=>{for(const n of names)await worker(n);}};window.statsReads=0;'''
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
    page.goto('https://p2k.test/AnalyzeMatch.html?match=2017912')
    body=page.locator('#p2kResults')
    page.get_by_text('Official Fair Play adjustments included on 1 board',exact=False).wait_for()
    assert '210 / 282 games completed · 72 remaining' in body.inner_text()
    assert '113.5' in body.inner_text() and '96.5' in body.inner_text()
    assert '149.5' in body.inner_text() and '132.5' in body.inner_text()
    assert 'A statistical forecast is unavailable' not in body.inner_text()
    assert page.evaluate('window.statsReads')==94
    page.get_by_text('Board-by-board results and projection',exact=False).click()
    row=page.locator('.p2k-board-projection-table tbody tr').nth(4)
    assert '0.0–2.0' in row.inner_text()
    assert row.locator('[title="Recorded game score: 1.0–1.0"]').count()==1
    page.locator('#p2kTeamChoices input[value="team2"]').check()
    assert page.evaluate('window.statsReads')==94
    assert 'Official Fair Play adjustments included on 1 board' in body.inner_text()
    page.get_by_text('Board-by-board results and projection',exact=False).click()
    assert '2.0–0.0' in page.locator('.p2k-board-projection-table tbody tr').nth(4).inner_text()
    page.evaluate("window.example.teams.team1.score-=.5;window.example.teams.team2.score+=.5")
    page.locator('#p2kAnalyzeButton').click()
    page.get_by_text('A statistical forecast is unavailable',exact=False).wait_for()
    assert page.evaluate('window.statsReads')==94
    assert not errors,errors
    browser.close()
print('PASS I2 browser: actual analyzer shell, corrected board and score, 94 rating reads, mirrored perspective, unexplained discrepancy blocked')
