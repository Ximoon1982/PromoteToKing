"""Fixed-dimension public widget: use actual production JS/CSS and server model,
mock only HTTP and provide a synthetic corrected-points history fixture."""
from pathlib import Path
from http.server import ThreadingHTTPServer,SimpleHTTPRequestHandler
from threading import Thread
from functools import partial
from datetime import datetime,timedelta,timezone
from playwright.sync_api import sync_playwright,expect
import json,shutil,subprocess
ROOT=Path(__file__).resolve().parents[1]
models={w:json.loads(subprocess.check_output(['php','-r','require "server/team-points/src/LppmService.php"; echo json_encode((new \\P2K\\TeamPoints\\LppmService([],sys_get_temp_dir()."/lppm-browser-fixture-no-state"))->model($argv[1],strtotime("2026-11-29T21:00:00Z")));',w],cwd=ROOT)) for w in ['7d','30d','90d','6m']}
p=models['90d'];base=datetime.fromtimestamp(p['anchor'],timezone.utc).date()
actual=[{'date':str(base-timedelta(days=183-i)),'value':p['own']['points']-(183-i)*410} for i in range(184)]
server=ThreadingHTTPServer(('127.0.0.1',0),partial(SimpleHTTPRequestHandler,directory=str(ROOT)))
Thread(target=server.serve_forever,daemon=True).start()
origin='http://127.0.0.1:'+str(server.server_port)
def page_html(theme):
    return '<!doctype html><html class="p2kw-theme-'+theme+'"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/assets/css/widgets/p2k-embed-v2153.css"><body data-widget="club-progress"><main class="p2kw-root" id="p2kwRoot"><section class="p2kw-panel"><header class="p2kw-head"><h1 id="p2kwTitle">Grinding the leaderboard</h1><span class="p2kw-status" id="p2kwStatus">Loading</span></header><div class="p2kw-content" id="p2kwContent"></div><footer class="p2kw-foot" id="p2kwFoot"></footer></section></main><script src="/assets/js/widgets/p2k-progress-chart-v2159.js" defer></script><script src="/assets/js/widgets/p2k-embed-v2153.js" defer></script></body></html>'
try:
    with sync_playwright() as pw:
        browser=pw.chromium.launch(executable_path=shutil.which('google-chrome') or shutil.which('chromium'),headless=True,args=['--no-sandbox'])
        for theme,touch,mode,window in [('dark',False,'lppm','90d'),('light',True,'lppm','90d'),('dark',False,'lppm','30d'),('dark',False,'lppm','7d'),('dark',False,'lppm','6m'),('dark',False,'manual','90d'),('dark',False,'fallback','90d')]:
            page=browser.new_page(viewport={'width':390,'height':650},has_touch=touch,is_mobile=touch)
            page.clock.set_fixed_time(datetime(2026,11,30,12,tzinfo=timezone.utc))
            show_today=(theme=='dark' and window in ('90d','7d'))
            points_axis=theme=='dark' and window!='30d'
            month_axis=theme=='light' or window in ('90d','30d')
            errors=[];requests=[];page.on('pageerror',lambda e:errors.append(str(e)))
            def route(r):
                u=r.request.url
                if u.startswith('https://images.chesscomfiles.com/'):
                    return r.fulfill(content_type='image/webp',body=(ROOT/'assets/images/p2k-progress-logo.webp').read_bytes()) # fixture only, no network
                if not u.startswith(origin):return r.abort()
                if u.endswith('/frame-fixture'):return r.fulfill(content_type='text/html',body='<meta name="viewport" content="width=device-width,initial-scale=1"><iframe width="260" height="430" style="border:0" src="/widget-fixture"></iframe>')
                if u.endswith('/widget-fixture'):return r.fulfill(content_type='text/html',body=page_html(theme))
                if 'api.php?action=config' in u:return r.fulfill(json={'ok':True,'settings':{'enabled':True,'title':'Grinding the leaderboard','upperReferenceMode':'manual' if mode=='manual' else 'lppm','lppmWindow':window,'upperReferencePoints':'455000','upperReferenceLabel':'#9','showTodayLine':show_today,'showPointsAxis':points_axis,'showMonthlyAxis':month_axis}})
                if 'team-insights.php?section=progression' in u:return r.fulfill(json={'ok':True,'data':{'graphs':{'scoreProgression':{'actual':actual}}}})
                if 'lppm-data.php' in u:
                    requests.append(u)
                    if mode=='fallback':return r.fulfill(status=503,json={'ok':False})
                    return r.fulfill(json=models[window])
                return r.continue_()
            page.route('**/*',route);page.goto(origin+'/frame-fixture')
            frame=page.frame_locator('iframe');chart=frame.locator('svg.p2kw-progress-chart');expect(chart).to_be_visible()
            expect(frame.locator('#p2kwStatus')).to_have_text('Manual fallback' if mode=='fallback' else 'LIVE')
            box=chart.bounding_box();assert abs(box['width']-box['height'])<=1
            root=frame.locator('.p2kw-root').bounding_box();assert root['height']==430 and root['width']==260
            assert chart.locator('.p2kw-progress-today').count()==int(show_today)
            assert chart.locator('.p2kw-points-axis').count()==int(points_axis)
            assert chart.locator('.p2kw-month-axis').count()==int(month_axis)
            if points_axis:
                ticks=[int(el.get_attribute('data-points-tick')) for el in chart.locator('[data-points-tick]').all()]
                assert all(v%10000==0 for v in ticks) and all(b-a==10000 for a,b in zip(ticks,ticks[1:]))
            if month_axis:
                assert all(el.get_attribute('data-month-tick').endswith('-01') for el in chart.locator('[data-month-tick]').all())
            for label in chart.locator('[data-month-label],[data-points-label]').all():
                lb=label.bounding_box();assert lb['x']>=box['x']-1 and lb['x']+lb['width']<=box['x']+box['width']+1,(box,lb)
            if mode=='lppm':
                below=[c['slug'] for c in models[window]['clubs'] if c['rank']>models[window]['own']['rank']]
                for slug in below:assert not chart.locator('[data-lppm-club="'+slug+'"]').count()
                for el in chart.locator('[data-lppm-phase="reconstructed"],[data-lppm-phase="observed"]').all():assert el.get_attribute('stroke-dasharray') is None
                for el in chart.locator('[data-lppm-phase="forecast"]').all():assert el.get_attribute('stroke-dasharray')=='5 4'
                assert requests and requests[0].endswith('window='+window)
                target=models[window]['next'];assert target
                avatar=frame.locator('a[data-lppm-club="'+target['slug']+'"]')
                assert avatar.get_attribute('href')=='https://www.chess.com/club/'+target['slug'] and avatar.get_attribute('target')=='_blank'
                assert avatar.locator('image').count()==1 and avatar.locator('image').get_attribute('href').startswith('https://images.chesscomfiles.com/')
                if touch:frame.locator('circle[data-lppm-club="'+target['slug']+'"]').last.tap(force=True)
                else:avatar.hover()
                tip=frame.locator('.p2kw-lppm-tooltip');expect(tip).to_be_visible()
                lines=tip.inner_text().splitlines();assert len(lines)==3 and lines[0]==target['name'] and lines[1]=='Current rank: #'+str(target['rank']) and lines[2].startswith('Est. overtake: '),lines
                tb=tip.bounding_box();assert tb['x']>=box['x']-1 and tb['x']+tb['width']<=box['x']+box['width']+1 and tb['y']>=box['y']-1 and tb['y']+tb['height']<=box['y']+box['height']+1,(box,tb)
                frame.locator('#p2kwTitle').tap() if touch else frame.locator('#p2kwTitle').click()
                expect(tip).to_be_hidden()
                assert chart.locator('text:not([data-month-label]):not([data-points-label])').count()<15 # no permanent competitor labels
            else:
                assert not frame.locator('.p2kw-lppm-tooltip').count()
                assert not frame.locator('[data-lppm-club]').count()
                assert len(requests)==(1 if mode=='fallback' else 0)
            assert not errors,errors
            page.close()
        browser.close()
    print('PASS fixed 260x430 embed, original square graph, real avatar URLs/links, four windows, three-line tooltip, mobile tap, edge bounds, legacy manual and fallback')
finally:server.shutdown()
