"""Chromium qualification of the real revision 8 shell with deterministic API fixtures."""
from pathlib import Path
from playwright.sync_api import sync_playwright
from urllib.parse import urlparse, parse_qs
import json, shutil, os
root=Path(__file__).resolve().parents[1]
fixture=json.loads((root/'tests/personal_recap_v2165_fixture.json').read_text())
chrome=os.environ.get('CHROME_BIN') or shutil.which('google-chrome') or shutil.which('chromium')
assert chrome, 'Chromium required'
html=(root/'assets/recap/index.html').read_text()
with sync_playwright() as pw:
    browser=pw.chromium.launch(executable_path=chrome,headless=True,args=['--no-sandbox','--disable-dev-shm-usage'])
    cases=[(390,844,'light','/recap2026/',None,'ok'),(360,740,'light','/recap2026/ximoon','ximoon','ok'),(360,740,'dark','/recap2026/ximoon?preview=1','ximoon','ok'),(620,720,'light','/assets/recap/?y=2026&member=ximoon&preview=1','ximoon','ok'),(1280,900,'dark','/recap2026/',None,'ok'),(390,844,'light','/recap2026/',None,'empty'),(390,844,'light','/recap2026/',None,'login'),(390,844,'light','/recap2026/other','other','mismatch'),(390,844,'light','/recap2026/',None,'unpublished')]
    cases += [(w,h,t,'/recap2026/',None,'dense' if dense else 'ok') for w,h in [(1920,1080),(1366,768),(1280,720),(430,932),(390,844),(360,740)] for t in ['light','dark'] for dense in [False,True]]
    cases += [(w,h,t,'/recap2026/',None,mode) for w,h in [(1366,768),(360,740)] for t in ['light','dark'] for mode in ['daily-only','arena-only','friendly-only','inactive','ongoing','zero-score','random-limits','unresolved-variant']]
    for w,h,theme,path,expected,mode in cases:
        page=browser.new_page(viewport={'width':w,'height':h},color_scheme=theme,reduced_motion='reduce')
        data=json.loads(json.dumps(fixture));requests=[];errors=[];page.on('pageerror',lambda e: errors.append(str(e)))
        if mode=='empty':
            data['seniority']={};data['arena'].update(arenas=0,points=0,wins=0,draws=0,losses=0,games=0,results_covered=0,best_streak=None,best_score=None,best_finish=None,milestones=[],progression=[]);data['comparison']['axes']['arena']['percentile']=None
        if mode=='dense':
            data['daily']['league_starts']={k:i+1 for i,k in enumerate(['1WL','TCMAC','KOTML','TMCL','WKCL','PCL','CW','Other league'])}
            for domain in ['daily','arena']:
                r=data[domain];start=r['rank_start']['points'];end=r['rank_end']['points']
                r['milestones']=[{'name':('Live ' if domain=='arena' else '')+name,'minimum':start+(end-start)*(i+1)/7,'date':'2026-03-12','precision':'exact','achievement':True} for i,name in enumerate(['Pawn','Knight','Bishop','Rook','Queen','King'])]
        if mode in ('daily-only','friendly-only','inactive','ongoing'):
            data['arena'].update(arenas=0,points=0,wins=0,draws=0,losses=0,games=0,undated_arenas=0,approximate_arenas=0,milestones=[],progression=[])
            data['activity']['arena']={}
            for mo in data['months'].values():mo['arena_points']=0
        if mode in ('arena-only','inactive','ongoing'):
            for k in ['games','points','wins','draws','losses','matches_played','matches_started','matches_finished','games_started_recorded','ongoing_at_cutoff','carried_in','league_matches','league_started','league_finished','league_games','league_points']:
                data['daily'][k]=0
            data['daily']['milestones']=[];data['daily']['progression']=[];data['activity']['daily']={}
            for mo in data['months'].values():mo['daily_points']=0
            if mode=='ongoing':data['daily'].update(matches_played=1,ongoing_at_cutoff=1)
        if mode=='friendly-only':
            data['daily'].update(league_matches=0,league_started=0,league_finished=0,league_games=0,league_points=0,league_starts={})
        if mode=='zero-score':
            data['daily'].update(points=0,wins=0,draws=0,losses=data['daily']['games'])
            data['arena'].update(points=0,wins=0,draws=0,losses=data['arena']['games'])
        if mode=='random-limits':
            data['daily']['formats']['rating_limit']={'Open':50,'Unknown':29,'U1800':23,'U1600':5,'U1400':4,'U1200':3,'U1000':2,**{'U'+str(1801+i):1 for i in range(29)}}
            data['daily']['formats']['time_control']={str(i)+' days/move':i for i in range(1,11)}
        if mode=='unresolved-variant':data['daily']['formats']['rules']={'Standard':67,'Chess960':6,'Unknown':1}
        def serve(route):
            u=urlparse(route.request.url);p=u.path
            if p=='/server/team-points/public/personal-recap.php':
                requests.append(parse_qs(u.query));status={'login':401,'mismatch':403,'unpublished':404}.get(mode,200)
                body={'ok':True,'recap':data,'preview':'preview=1' in path} if status==200 else {'ok':False,'error':{'code':{'login':'LOGIN_REQUIRED','mismatch':'MEMBER_MISMATCH','unpublished':'NOT_PUBLISHED'}[mode],'message':{'login':'Sign in','mismatch':'This recap is available only to its member.','unpublished':'Your recap is not published yet.'}[mode]}}
                return route.fulfill(status=status,json=body)
            if p.startswith('/recap2026') or p=='/assets/recap/':return route.fulfill(status=200,content_type='text/html',body=html)
            f=root/p.lstrip('/')
            if f.is_file():return route.fulfill(path=f)
            return route.fulfill(status=404,body='not found')
        page.route('http://127.0.0.1:8765/**',serve);page.goto('http://127.0.0.1:8765'+path)
        page.wait_for_selector('#deck .slide');assert len(requests)==1,requests;assert requests[0].get('member',[None])[0]==expected,requests
        assert requests[0]['action']==['preview' if 'preview=1' in path else 'view'],requests
        if mode in ('login','mismatch','unpublished'):
            assert page.locator('.welcome').count()==1
            if mode=='login':assert 'Sign in with Chess.com' in page.locator('.signin').inner_text() and parse_qs(urlparse(page.locator('.signin').get_attribute('href')).query)['return']==[path]
            else:assert page.locator('.signin').inner_text()=='Return to Promote to King'
        else:
            expected_cards={'empty':7,'daily-only':7,'arena-only':5,'friendly-only':6,'inactive':1,'ongoing':5}.get(mode,8)
            assert page.locator('.slide').count()==expected_cards, (mode,page.locator('.slide').count())
            sizes=page.locator('.slide').evaluate_all('(a)=>a.map(e=>[e.className,e.clientHeight,e.scrollHeight,e.clientWidth,e.scrollWidth])')
            assert all(a[4]<=a[3]+2 and a[2]<=a[1]+2 for a in sizes),sizes
            assert page.locator('.slide .endnote,.signature details,.signature .motto,.sidebar p').count()==0
            daily=mode not in ('arena-only','inactive');arena=mode not in ('empty','daily-only','friendly-only','inactive','ongoing')
            assert page.locator('.slide.daily').count()==int(daily)
            assert page.locator('.slide.arena').count()==int(arena)
            assert page.locator('.slide.league').count()==int(daily and mode not in ('friendly-only','ongoing'))
            assert page.locator('.slide.across').count()==int(daily and mode!='ongoing')
            if page.locator('.across').count():
                variant=page.locator('.across .statline').last.inner_text()
                assert 'Standard / Chess960' in variant and 'Unknown' not in variant
                if mode=='unresolved-variant':assert '73 of 74 classified' in variant
                else:assert '68 / 6' in variant
                chart=page.locator('.across .mini-chart').nth(1)
                assert chart.locator('.legendrow').filter(has_text='Unknown').count()==0
                assert ('79' if mode=='random-limits' else '32') in chart.locator('.legendrow').filter(has_text='Open').inner_text()
                assert chart.locator('.legendrow').count()<=5
                assert page.locator('.across .mini-chart').nth(0).locator('.legendrow').count()<=5
                if mode=='random-limits':
                    counts=chart.locator('.legendrow b').all_inner_texts()
                    assert sum(map(int,counts))==145,counts
                    assert chart.locator('.legendrow').filter(has_text='Other').count()==1
            nested=page.locator('.league .bars,.rank .milestones,.mini-chart .legend').evaluate_all('(a)=>a.map(e=>[e.className,e.clientHeight,e.scrollHeight,getComputedStyle(e).overflowY])')
            assert all(h+2>=s and o=='visible' for _,h,s,o in nested),nested
            if mode=='dense':
                assert page.locator('.league .barrow').count()==8
                assert page.locator('.rank-marker').count()==12
            if daily or arena:
                assert page.locator('.calendar rect').count()==344
                assert page.locator('.percent').count()==int(daily)+int(arena)
                assert page.locator('.rank-graph').count()==int(daily)+int(arena)
                assert 'active club members' in page.locator('.signature').inner_text()
                assert page.locator('.signature .caption').count()==0
                assert 'percentile axes' not in page.locator('.signature').inner_text() and 'provisional' not in page.locator('.signature').inner_text()
                assert page.locator('.signature .radar').count()==1
                keys=(['Daily games','Daily points'] if daily else [])+(['League games'] if daily and mode not in ('friendly-only','ongoing') else [])+['Active days']+(['Arenas','Arena points'] if arena else [])
                assert page.locator('.signature .radar text.svg-ink').all_text_contents()==keys, (mode,keys,page.locator('.signature .radar text.svg-ink').all_text_contents())
                assert 'Scoring %' not in page.locator('.signature').inner_text() and 'Opposing clubs' not in page.locator('.signature').inner_text()
                assert page.locator('.signature .radar text.svg-ink').filter(has_text='Active days').evaluate('(e)=>e.nextElementSibling.textContent')=='78'
                if daily:
                    daily_panel=page.locator('.signature .percent').filter(has_text='Daily Points')
                    assert '523 eligible daily scorers' in daily_panel.inner_text()
                    assert daily_panel.locator('svg').get_attribute('aria-label')=='79.2 percentile'
                    assert page.locator('.signature .radar text.svg-ink').filter(has_text='Daily points').evaluate('(e)=>e.nextElementSibling.textContent')=='79.2'
                if arena:
                    arena_panel=page.locator('.signature .percent').filter(has_text='Arena Points')
                    assert '132 eligible arena scorers' in arena_panel.inner_text()
                    assert arena_panel.locator('svg').get_attribute('aria-label')=='71.5 percentile'
                    radar_value=page.locator('.signature .radar text.svg-ink').filter(has_text='Arena points').evaluate('(e)=>e.nextElementSibling.textContent')
                    assert radar_value=='71.5',radar_value
                    assert page.locator('.signature .radar text.svg-ink').filter(has_text='Arenas').evaluate('(e)=>e.nextElementSibling.textContent')=='62.4'
                assert page.locator('img[data-rank-src]').count()>=2*(int(daily)+int(arena))
                if mode=='arena-only':assert page.locator('.signature-bars').count()==0 and 'Daily Points' not in page.locator('.signature').inner_text()
                if not arena:assert 'Arena Points' not in page.locator('.signature').inner_text() and 'Arena points' not in ' '.join(page.locator('.activity .key').all_inner_texts())
                if not daily:assert 'Daily points' not in ' '.join(page.locator('.activity .key').all_inner_texts())
            if mode not in ('empty','daily-only','arena-only','friendly-only','inactive','ongoing'):
                assert page.locator('.rank-marker path').count()>=2
                page.locator('#index button').nth(4).evaluate('(b)=>b.click()')
                page.locator('.rank-marker').first.evaluate("(m)=>m.dispatchEvent(new MouseEvent('click',{bubbles:true}))")
                assert not page.locator('.rank-selection').first.get_attribute('hidden')
                assert 'pts' in page.locator('.rank-selection').first.inner_text()
                page.locator('#index button').first.evaluate('(b)=>b.click()')
            assert page.locator('.seniority').count()==1 and 'p2k-watermark.webp' in page.locator('.cover').evaluate('(el)=>getComputedStyle(el,"::before").backgroundImage')
            assert 'NaN' not in page.locator('#deck').inner_html()
            if expected_cards>1:
                page.keyboard.press('ArrowRight');page.wait_for_timeout(450);assert page.locator('#position').inner_text()==f'2 / {expected_cards}';assert page.locator('#deck').evaluate('(e)=>Math.abs(e.scrollLeft-e.clientWidth)<3')
                page.keyboard.press('End');page.wait_for_timeout(450);assert page.locator('#position').inner_text()==f'{expected_cards} / {expected_cards}';assert page.locator('#deck').evaluate(f'(e)=>Math.abs(e.scrollLeft-e.clientWidth*{expected_cards-1})<3')
                page.keyboard.press('ArrowLeft');page.wait_for_timeout(450);assert page.locator('#position').inner_text()==f'{expected_cards-1} / {expected_cards}'
            else:assert page.locator('#nav').is_hidden() and page.locator('#position').is_hidden()
        assert not errors,errors
        print(f'PASS {w}x{h} {theme} {path} {mode}',flush=True);page.close()
    browser.close()
print('PASS PYR8: grouped six-axis radar, matching point panels, single-discipline radars, no caption, all PYR7 browser guards')
