"""Chromium qualification of the real revision 4 shell with deterministic API fixtures."""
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
    for w,h,theme,path,expected,mode in cases:
        page=browser.new_page(viewport={'width':w,'height':h},color_scheme=theme,reduced_motion='reduce')
        data=json.loads(json.dumps(fixture));requests=[];errors=[];page.on('pageerror',lambda e: errors.append(str(e)))
        if mode=='empty':
            data['seniority']={};data['arena'].update(arenas=0,points=0,wins=0,draws=0,losses=0,games=0,results_covered=0,best_streak=None,best_score=None,best_finish=None,milestones=[],progression=[]);data['comparison']['axes']['arena']['percentile']=None;data['comparison']['axes']['performance']['percentile']=None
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
            assert page.locator('.slide').count()==8
            sizes=page.locator('.slide').evaluate_all('(a)=>a.map(e=>[e.className,e.clientHeight,e.scrollHeight,e.clientWidth,e.scrollWidth])')
            assert all(a[4]<=a[3]+2 and a[2]<=a[1]+24 for a in sizes),sizes
            assert page.locator('.calendar rect').count()==344 and page.locator('.percent').count()==2
            assert page.locator('.rank-graph').count()==2 and page.locator('.mini-chart').count()==2 and page.locator('.rate').count()==4
            assert page.locator('.seniority').count()==1 and 'p2k-watermark.webp' in page.locator('.cover').evaluate('(el)=>getComputedStyle(el,"::before").backgroundImage')
            assert page.locator('img[data-rank-src]').count()>=4
            assert 'NaN' not in page.locator('#deck').inner_html()
            page.keyboard.press('ArrowRight');page.wait_for_timeout(450);assert page.locator('#position').inner_text()=='2 / 8';assert page.locator('#deck').evaluate('(e)=>Math.abs(e.scrollLeft-e.clientWidth)<3')
            page.keyboard.press('End');page.wait_for_timeout(450);assert page.locator('#position').inner_text()=='8 / 8';assert page.locator('#deck').evaluate('(e)=>Math.abs(e.scrollLeft-e.clientWidth*7)<3')
            page.keyboard.press('ArrowLeft');page.wait_for_timeout(450);assert page.locator('#position').inner_text()=='7 / 8'
        assert not errors,errors
        print(f'PASS {w}x{h} {theme} {path} {mode}',flush=True);page.close()
    browser.close()
print('PASS PYR4: POC rendering, all routes, auth states, missing data, native cards and global keyboard navigation')
