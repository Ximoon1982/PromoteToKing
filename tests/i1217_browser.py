"""Actual analyzer document and JavaScript with deterministic mocked acquisition."""
import json,re,sys,os
from pathlib import Path
from playwright.sync_api import sync_playwright
ROOT=Path(sys.argv[1]) if len(sys.argv)>1 else Path(__file__).resolve().parents[1]
FALLBACK=Path(sys.argv[2]) if len(sys.argv)>2 else ROOT
fixture=json.loads((Path(__file__).parent/'i217_ongoing_fixture.json').read_text())
fixture['name']='Example match'
fixture['start_time']=1796119200
fixture['teams']['team1']['name']='Promote to King'
archive_match={'@id':'https://api.chess.com/pub/match/5000908','status':'registration','start_time':fixture['start_time'],'settings':{'rules':'chess','min_team_players':1},'teams':{'team1':{'name':'Promote to King','players':[{'username':'a','rating':1500,'timeout_percent':0},{'username':'b','timeout_percent':2}]},'team2':{'name':'Team 2','players':[{'username':'c','rating':1400},{'username':'d','rating':None}]}}}
from datetime import datetime,timezone
def ts(n):return datetime.fromtimestamp(fixture['start_time']+60*n,timezone.utc).isoformat()
archives=[{'trackedAt':ts(n),'match':json.loads(json.dumps(archive_match)),'marker':i} for i,n in enumerate((-40,-30,-20,-10))]
archives[3]['match']['teams']['team1']['players'].append({'username':'extra','rating':1300})
archives.append({'trackedAt':ts(1),'match':archive_match})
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
    if p=='api/match-history/':return route.fulfill(status=200,content_type='application/json',body=json.dumps({'snapshots':archives}))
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
    page.goto('https://p2k.test/AnalyzeMatch.html?match=5000908')
    page.get_by_text('Ongoing match forecast',exact=False).first.wait_for()
    body=page.locator('#p2kResults')
    assert '41 / 68 games completed · 27 remaining' in body.inner_text()
    assert 'Team 2 has mathematically secured the win.' in body.inner_text()
    assert '5.0' in body.inner_text() and '36.0' in body.inner_text()
    assert page.evaluate('window.statsReads')==30
    graph=page.locator('#p2kResults .p2k-match-history')
    graph.wait_for()
    assert graph.locator('[data-p2k-history-match-start]').count()==1
    assert graph.locator('[data-p2k-history-index]').count()==3
    assert graph.locator('[data-p2k-history-index="1"]').count()==0
    graph.locator('[data-p2k-history-index="0"]').dispatch_event('click')
    panel=graph.locator('.p2k-history-details-dialog')
    panel.wait_for()
    assert 'Recording 1 of 4' in panel.inner_text()
    panel.locator('[data-p2k-history-next]').click()
    assert 'Recording 2 of 4' in panel.inner_text()
    with page.expect_download() as download:
        panel.locator('[data-p2k-history-download="json"]').click()
    data=json.loads(Path(download.value.path()).read_text())
    assert data==archives[1]
    with page.expect_download() as download:
        panel.locator('[data-p2k-history-download="csv"]').click()
    import csv,io
    table=list(csv.DictReader(io.StringIO(Path(download.value.path()).read_text(encoding='utf-8-sig'))))
    assert len(table)==4 and table[0]['timeout_percent']=='0'
    assert table[1]['username']=='b' and table[1]['rating']=='' and table[1]['timeout_percent']=='2'
    assert table[3]['rating']=='' and table[3]['timeout_percent']==''
    panel.locator('.p2k-history-details-close').click()
    page.locator('#p2kTeamChoices input[value="team2"]').check()
    assert page.evaluate('window.statsReads')==30
    assert 'Team 2 has mathematically secured the win.' in body.inner_text()
    page.locator('[data-chart-type="cumulative"]').click()
    assert page.locator('#p2kChartModal').is_visible()
    assert 'unfinished games' in page.locator('#p2kChartModalTitle').inner_text()
    page.locator('#p2kChartModalClose').click()
    page.evaluate("window.example.status='finished';window.example.teams.team2.score=63")
    page.locator('#p2kAnalyzeButton').click()
    page.get_by_text('Final score',exact=True).wait_for()
    page.locator('#p2kResults .p2k-match-history [data-p2k-history-match-start]').wait_for(state='attached')
    assert page.evaluate('window.statsReads')==30
    page.locator('#p2kMatchReference').fill('1')
    page.locator('#p2kAnalyzeButton').click()
    page.get_by_text('Registration data',exact=True).wait_for()
    assert 'Ongoing match forecast' not in body.inner_text()
    assert 'Prediction' in body.inner_text()
    assert page.evaluate('window.statsReads')==30
    assert not errors,errors
    browser.close()
print('PASS I1 browser: ongoing + finished history, start marker, compressed graph and all recordings, exact JSON and complete CSV downloads, registration unchanged')
