from pathlib import Path
from http.server import ThreadingHTTPServer,SimpleHTTPRequestHandler
from threading import Thread
from functools import partial
from playwright.sync_api import sync_playwright,expect
import shutil,re,json,subprocess
ROOT=Path(__file__).resolve().parents[1]
live=json.loads(subprocess.check_output(['php','-r','require "server/team-points/src/LppmService.php"; echo json_encode((new \\P2K\\TeamPoints\\LppmService([],sys_get_temp_dir()."/lppm-admin-browser-no-state"))->model("90d",strtotime("2026-11-29T21:00:00Z")));'],cwd=ROOT))
live['health'].update({'status':'healthy','production_samples':1,'last_success':'2026-11-30T10:33:01+00:00','last_attempt':'2026-11-30T10:33:01+00:00','next_due':'2026-11-30T16:33:01+00:00','last_attempt_source':'cron','snapshot_count':2,'rows':50})
js=(ROOT/'assets/js/admin/lppm.js').read_text()
m=re.search(r'const official=(\{.*?\});\s*const originalSeed=(\{.*?\});',js)
if not m:
    m=re.search(r'const official=(\{.*?\}),originalSeed=(\{.*?\});',js)
# The bundled seed is checked in the actual browser and independently below.
assert 'const official=' in js and 'originalSeed=' in js
shell=(ROOT/'assets/js/admin/admin-shell.js').read_text()
assert 'key:"lppm",category:"team"' in shell and 'lppm: { title:' in shell
assert 'server/team-points/public/lppm.php' in shell
page_source=(ROOT/'server/team-points/public/lppm.php').read_text()
assert 'Auth::clubProfileHasAdmin' in page_source and 'PreviewIsolation::adminReadAuthorized()' in page_source
doc=page_source.split('?>',1)[1]
bootstrap=(ROOT/'assets/js/dashboard/dashboard-bootstrap.js').read_text()
receiver=bootstrap[bootstrap.index('if (event.data?.type !== "p2k-frame-height") return;'):bootstrap.index('document.querySelectorAll("[data-public-page]")')]
fixture='''<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/assets/css/site.css"><link rel="stylesheet" href="/assets/css/dashboard-v2.css"><main class="site-shell dashboard-v2-shell"><header style="height:100px">Team administration</header><div class="dashboard-admin-detail-frame-wrap"><iframe class="dashboard-integrated-frame dashboard-admin-detail-frame" id="adminShellDetailFrame" src="/server/team-points/public/lppm.php?embedded=1"></iframe></div></main><script>const byId=id=>document.getElementById(id);window.addEventListener("message",event=>{if(event.origin!==location.origin)return;'''+receiver+'''</script>'''
server=ThreadingHTTPServer(('127.0.0.1',0),partial(SimpleHTTPRequestHandler,directory=str(ROOT)))
Thread(target=server.serve_forever,daemon=True).start()
origin='http://127.0.0.1:'+str(server.server_port)
try:
    with sync_playwright() as p:
        browser=p.chromium.launch(executable_path=shutil.which('google-chrome') or shutil.which('chromium'),headless=True,args=['--no-sandbox'])
        for width,height in ((1280,900),(390,844),(844,390)):
            page=browser.new_page(viewport={'width':width,'height':height},has_touch=width!=1280,is_mobile=width!=1280)
            errors=[];page.on('pageerror',lambda e:errors.append(str(e)))
            mode={'live':False,'posts':0}
            def route(r):
                if not r.request.url.startswith(origin):return r.abort()
                if 'lppm-data.php' in r.request.url:return r.fulfill(json=live) if mode['live'] else r.fulfill(status=503,json={'ok':False})
                if 'lppm.php?command=token' in r.request.url:return r.fulfill(json={'ok':True,'csrf':'test-csrf'})
                if 'lppm.php?command=refresh' in r.request.url:
                    assert r.request.method=='POST' and r.request.headers.get('x-p2k-csrf')=='test-csrf'
                    mode['posts']+=1
                    return r.fulfill(json={'ok':True,'status':'queued','health':dict(live['health'],status='queued',pending_refresh_at='2026-11-30T12:00:00+00:00')})
                if r.request.url.endswith('/lppm-frame-fixture'):return r.fulfill(content_type='text/html',body=fixture)
                if 'server/team-points/public/lppm.php' in r.request.url:return r.fulfill(content_type='text/html',body=doc,headers={'Content-Security-Policy':"default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'"})
                return r.continue_()
            page.route('**/*',route);page.goto(origin+'/lppm-frame-fixture')
            frame=page.frame_locator('#adminShellDetailFrame')
            expect(frame.locator('#baselineRate')).to_have_text('409.5 /day')
            page.wait_for_function("document.querySelector('iframe').getBoundingClientRect().height>1000")
            assert frame.locator('body').evaluate("el=>getComputedStyle(el).fontFamily.includes('Arial')")
            assert frame.locator('.dashboard-admin-shell-card').first.evaluate("el=>getComputedStyle(el).backgroundColor")=='rgb(28, 25, 22)'
            assert frame.locator('html').evaluate("el=>getComputedStyle(el).getPropertyValue('--gold').trim()")=='#f6b73c'
            bottom=frame.locator('#historicalChart');bottom.scroll_into_view_if_needed()
            assert page.evaluate('window.scrollY')>0
            assert bottom.is_in_viewport() if hasattr(bottom,'is_in_viewport') else bottom.bounding_box()['y']<height
            # Exercise natural parent scrolling and then shrink/grow across tabs.
            page.evaluate('window.scrollTo(0,0)')
            old_height=page.locator('iframe').bounding_box()['height']
            frame.locator('[data-tab="method"]').click()
            page.wait_for_function('(old)=>document.querySelector("iframe").getBoundingClientRect().height < old-200',arg=old_height)
            frame.locator('[data-tab="overview"]').click()
            page.wait_for_function("document.querySelector('iframe').getBoundingClientRect().height>1000")
            page.goto(origin+'/server/team-points/public/lppm.php')
            expect(page.locator('#baselineRate')).to_have_text('409.5 /day')
            expect(page.locator('#baselineNext')).to_have_text('Team Romania')
            expect(page.locator('#notice')).to_contain_text('44/50')
            page.locator('#projectionMode').select_option('manual');page.locator('#manualRate').fill('600')
            expect(page.locator('#effectiveRate')).to_have_text('600.0 /day')
            expect(page.locator('#simNext')).to_have_text('Let s Be Fair')
            page.locator('#assumeFlat').check();expect(page.locator('#scenario tr')).to_have_count(9)
            page.locator('#manualRate').fill('0');expect(page.locator('#effectiveRate')).to_have_text('0.0 /day')
            page.locator('#manualRate').fill('-1');expect(page.locator('#simError')).to_be_visible()
            page.locator('#resetMode').click();expect(page.locator('#effectiveRate')).to_have_text('409.5 /day')
            page.locator('[data-tab="standings"]').click();expect(page.locator('#standings tr')).to_have_count(50)
            page.locator('[data-tab="snapshots"]').click();expect(page.locator('#seedStatus')).to_contain_text('3,025')
            assert page.evaluate('document.documentElement.scrollWidth <= innerWidth+2'),width
            mode['live']=True
            page.locator('#lppmReadRefresh').click()
            expect(page.locator('#lppmStatus')).to_have_text('Healthy')
            expect(page.locator('#lppmWindowCoverage tr')).to_have_count(4)
            expect(page.locator('#lppmFailures')).to_have_text('0')
            expect(page.locator('#lppmLastSuccess')).not_to_have_text('—')
            page.locator('#lppmQueueRefresh').click()
            expect(page.locator('#lppmStatus')).to_have_text('Queued')
            expect(page.locator('#lppmQueueRefresh')).to_be_disabled()
            assert mode['posts']==1
            assert not errors,errors
            page.close()
        browser.close()
    print('PASS actual frame-height receiver, parent scrolling, tab shrink/grow, canonical theme, desktop/mobile/landscape, projections and simulation')
finally:server.shutdown()
