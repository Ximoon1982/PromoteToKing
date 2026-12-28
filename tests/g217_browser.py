#!/usr/bin/env python3
"""Actual promoted F slot at root via the real public router; deterministic external APIs."""
import json,os,shutil,socket,subprocess,sys,tempfile,time,urllib.request,zipfile
from pathlib import Path
from urllib.parse import urlparse,parse_qs
from playwright.sync_api import sync_playwright,expect
ROOT=Path(__file__).resolve().parents[1]
def wait_traffic(page,path):
    # Playwright's string wait_for_function retries with eval, which the
    # actual production CSP forbids. Evaluate an explicit function via CDP.
    for _ in range(100):
        if page.evaluate('() => window.P2K_TRAFFIC_VIEW')==path:return
        page.wait_for_timeout(100)
    raise AssertionError((path,page.evaluate('() => ({view:window.P2K_TRAFFIC_VIEW,frame:document.getElementById("mySpaceGuidesFrame")?.contentDocument?.body?.outerHTML?.slice(0,200),src:document.getElementById("mySpaceGuidesFrame")?.src})')))
def write(path,data):path.parent.mkdir(parents=True,exist_ok=True);path.write_bytes(data)
with tempfile.TemporaryDirectory() as work:
    app=Path(work)/'site';app.mkdir()
    # Seed the base slot with inherited exact checkout assets, then use the
    # actual Release Control installer and promotion to select candidate F.
    for name in ('assets','config'):
        shutil.copytree(ROOT/name,app/name)
    output=subprocess.check_output(['php',str(ROOT/'tests/g217_prepare_fixture.php'),sys.argv[1],sys.argv[2],str(app),'browser'],text=True)
    ids=json.loads(output.strip().splitlines()[-1])
    with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
    origin=f'http://127.0.0.1:{port}'
    log=(Path(work)/'php.log').open('w+')
    proc=subprocess.Popen(['php','-S',f'127.0.0.1:{port}','-t',str(app),str(app/'PublicRouter.php')],cwd=app,stdout=log,stderr=log)
    try:
        for i in range(60):
            try:
                with urllib.request.urlopen(origin+'/',timeout=1) as r:assert r.status==200 and r.headers['X-P2K-Public-Release']==ids['candidate_release']
                break
            except OSError:time.sleep(.1)
        else:raise RuntimeError('router did not start')
        proof=ROOT/'g217-proofs';proof.mkdir(exist_ok=True)
        with sync_playwright() as pw:
            exe=os.environ.get('CHROMIUM') or shutil.which('chromium') or shutil.which('google-chrome')
            browser=pw.chromium.launch(executable_path=exe,headless=True,args=['--no-sandbox'])
            for mode in ('guest','member','admin'):
                ctx=browser.new_context(viewport={'width':1360,'height':1000})
                page=ctx.new_page();requests=[];nested=[];errors=[];logins=[]
                fixture='testpromoter'; traffic=[]
                def route(r):
                    u=urlparse(r.request.url);p=u.path;q=parse_qs(u.query)
                    if u.netloc!=urlparse(origin).netloc:
                        if u.hostname=='api.chess.com':r.fulfill(json={'username':fixture,'matches':[],'registered':[],'in_progress':[],'finished':[],'admins':[]})
                        else:r.abort()
                        return
                    requests.append(p)
                    if p=='/api/traffic/':
                        traffic.append(r.request.post_data_json)
                        r.fulfill(json={'ok':True});return
                    if p=='/guides/':r.continue_();return
                    if p.startswith('/app/') and p not in ('/app/','/app/index.html'):
                        nested.append(p);r.abort();return
                    if p=='/server/team-points/public/oauth.php':
                        action=q.get('action',['session'])[0]
                        if action=='login':
                            logins.append(q.get('return',[''])[0]);r.fulfill(content_type='text/html',body='<h1>OAuth fixture login</h1>');return
                        if action=='session':
                            r.fulfill(json={'ok':True,'enabled':True,'authenticated':mode!='guest','profile':{'username':fixture,'isAdmin':mode=='admin'} if mode!='guest' else None,'csrf':'fixture-csrf','admin_bootstrap':'fixture-assertion' if mode=='admin' else ''});return
                        r.fulfill(json={'ok':True,'results':[]});return
                    if p=='/server/team-points/public/session.php':
                        if mode=='admin':r.fulfill(json={'ok':True,'username':fixture,'csrf':'fixture-admin-csrf'})
                        else:r.fulfill(status=403,json={'ok':False,'error':{'code':'ADMIN_AUTH_FAILED'}})
                        return
                    if p=='/api/member-preferences/':
                        r.fulfill(json={'ok':True,'username':fixture,'revision':0,'preferences':{'timezone':'automatic','variant':'all','category':'all','duration':'all','eligibility':'eligible'}});return
                    if p.startswith('/server/') and p.endswith('.php') or p.startswith('/api/'):
                        if r.request.is_navigation_request():r.fulfill(content_type='text/html',body='<h1>Embedded fixture</h1>')
                        else:r.fulfill(json={'ok':True,'rows':[],'members':[],'matches':[],'players':[],'results':[]})
                        return
                    # Keep expensive embedded assistant/standalone tools isolated;
                    # check the real iframe URL, not a second model implementation.
                    if r.request.is_navigation_request() and p.endswith(('.html','.htm')) and p not in ('/index.html','/ui-v2.html','/app/index.html'):
                        if p=='/FindMatch.htm' or p not in ('/index.html','/ui-v2.html'):r.fulfill(content_type='text/html',body='<h1>Tool fixture</h1>');return
                    r.continue_()
                ctx.route('**/*',route)
                page.on('pageerror',lambda e: errors.append(str(e)))
                response=page.goto(origin+'/');assert response.status==200 and response.headers['x-p2k-public-release']==ids['candidate_release']
                page.wait_for_function('window.P2K_APP_ENTRY?.ui === "v3" && window.P2K_APP_ENTRY?.path === "/"')
                page.wait_for_function('document.documentElement.dataset.p2kDashboardAccess === '+json.dumps('guest' if mode=='guest' else 'member'))
                page.wait_for_function('document.querySelector("#dashboardMySpaceTab").hidden === false')
                assert urlparse(page.url).path=='/' and 'ui=' not in page.url
                assert page.evaluate('document.baseURI')==origin+'/'
                expect(page.locator('.pdr-shell')).to_be_visible(timeout=15000)
                expect(page.locator('.pdr-frame')).to_have_count(2 if mode=='guest' else 4)
                frames=page.locator('.pdr-frame').evaluate_all('(fs)=>fs.map(f=>f.dataset.pdrSrc)')
                assert frames and all(urlparse(s).path.startswith('/server/') for s in frames),frames
                assert len(frames)==(2 if mode=='guest' else 4),frames
                page.screenshot(path=str(proof/(mode+'-dashboard.png')))
                page.locator('#dashboardMySpaceTab').click()
                assert urlparse(page.url).path=='/' and 'page=my-space' in page.url and 'ui=' not in page.url
                if mode=='guest':
                    expect(page.locator('#mySpaceGuest')).to_be_visible()
                    expect(page.locator('#mySpaceMember')).to_be_hidden()
                    expect(page.locator('#dashboardAdministrationTab')).to_be_hidden()
                    # Actual OAuth adapter must return to the exact app path/query.
                    page.locator('#mySpaceSignIn').click()
                    expect(page.locator('h1')).to_have_text('OAuth fixture login')
                    assert logins and logins[-1]=='/?page=my-space',logins
                else:
                    expect(page.locator('#mySpaceMember')).to_be_visible()
                    expect(page.locator('.my-space-card')).to_have_count(4)
                    page.locator('[data-my-space-subtab="preferences"]').click()
                    expect(page.locator('#mySpacePreferencesSave')).to_be_enabled()
                    assert urlparse(page.url).path=='/' and 'tab=preferences' in page.url
                    page.go_back()
                    expect(page.locator('[data-my-space-panel="home"]')).to_be_visible()
                    page.go_forward()
                    expect(page.locator('[data-my-space-panel="preferences"]')).to_be_visible()
                    page.reload()
                    expect(page.locator('[data-my-space-panel="preferences"]')).to_be_visible()
                    page.locator('[data-public-page="insights"]').click()
                    page.locator('[data-insights-subtab="matches"]').click()
                    page.wait_for_function('typeof window.P2K_CREATE_DASHBOARD_INSIGHTS === "function"')
                    assert 'page=insights' in page.url and 'insights=matches' in page.url
                    page.locator('[data-public-page="dashboard"]').click()
                    if mode=='member':
                        wait_traffic(page,'/app/dashboard/daily')
                        page.locator('#dashboardMySpaceTab').click()
                        page.locator('[data-my-space-subtab="guides"]').click()
                        expect(page.frame_locator('#mySpaceGuidesFrame').locator('h1')).to_have_text('Guides & Resources')
                        wait_traffic(page,'/guides/')
                        page.frame_locator('#mySpaceGuidesFrame').locator('a[href*="guide=concept"]').click()
                        expect(page.frame_locator('#mySpaceGuidesFrame').locator('h1')).to_have_text('The Promote to King Concept')
                        wait_traffic(page,'/guides/concept')
                        page.wait_for_timeout(500)
                        views=[r["path"] for r in traffic if r["event"]=="pageview"]
                        assert views.count('/guides/')==1 and views.count('/guides/concept')==1,views
                        assert '/app/insights/matches' in views,views
                        page.locator('[data-public-page="dashboard"]').click()
                    with page.expect_request(lambda r: '/server/team-points/public/player-profile.php' in r.url):
                        page.locator('#openUnifiedProfile').click()
                    expect(page.locator('#insightsDetailModal')).to_be_visible()
                    assert any('/server/team-points/public/player-profile.php'==p for p in requests)
                    page.locator('#insightsDetailClose').click()
                    if mode=='admin':
                        expect(page.locator('#dashboardAdministrationTab')).to_be_visible(timeout=15000)
                        page.locator('#dashboardAdministrationTab').click()
                        expect(page.locator('#adminDashboardHost')).to_be_visible()
                        links=page.locator('[data-admin-shell-route]').evaluate_all('(xs)=>xs.map(x=>x.href)')
                        assert links and all(urlparse(s).path=='/' for s in links),links
                    else:expect(page.locator('#dashboardAdministrationTab')).to_be_hidden()
                assert not nested,(mode,nested)
                # No application JS should terminate because of nested-path or mode changes.
                assert not errors,(mode,errors)
                ctx.close()
                print('PASS actual F root shell',mode,'root-based requests:',len(requests),flush=True)
            ctx=browser.new_context(viewport={'width':390,'height':860});page=ctx.new_page()
            def mobile_route(r):
                u=urlparse(r.request.url)
                if u.netloc!=urlparse(origin).netloc:r.abort()
                elif u.path=='/server/team-points/public/oauth.php':r.fulfill(json={'ok':True,'enabled':True,'authenticated':False,'csrf':'fixture'})
                elif u.path.startswith(('/server/','/api/')):r.fulfill(content_type='text/html' if r.request.is_navigation_request() else 'application/json',body='<h1>Widget</h1>' if r.request.is_navigation_request() else '{"ok":true}')
                else:r.continue_()
            ctx.route('**/*',mobile_route)
            page.goto(origin+'/');expect(page.locator('#dashboardMySpaceTab')).to_be_visible()
            assert urlparse(page.url).path=='/' and 'ui=' not in page.url
            page.screenshot(path=str(proof/'mobile.png'))
            assert page.locator('body').evaluate('(b)=>b.scrollWidth <= window.innerWidth')
            # The current official alias remains supported, and the historical
            # explicit UI and classic fragment URLs still resolve correctly.
            page.goto(origin+'/app?ui=v3');expect(page.locator('#dashboardMySpaceTab')).to_be_visible()
            assert urlparse(page.url).path=='/app/' and 'ui=' not in page.url
            for query,expected_path,expected_ui in [
                ('?ui=v1','/index.html','v1'),('?ui=v2','/ui-v2.html','v2'),('?ui=v4','/ui-v2.html','v4'),
                ('?ui=v3&adminDetail=widgets-v3','/ui-v2.html','v4'),
                ('#find','/index.html',None),('?adminTab=logs','/index.html',None),
                ('?ui=v3','/',None),
            ]:
                page.goto(origin+'/'+query,wait_until='commit')
                page.wait_for_function('([p,u])=>location.pathname===p && new URLSearchParams(location.search).get("ui")===u',arg=[expected_path,expected_ui])
                assert parse_qs(urlparse(page.url).query).get('ui',[None])[0]==expected_ui,(query,page.url)
            page.goto(origin+'/?page=hall&hall=live')
            page.wait_for_function('document.documentElement.dataset.p2kDashboardAccess === "guest"')
            assert page.url==origin+'/?page=hall&hall=live',page.url
            expect(page.locator('#dashboardAdministrationTab')).to_be_hidden()
            page.goto(origin+'/index.html');expect(page.locator('#tab-find')).to_be_visible()
            page.goto(origin+'/matchassistant/');expect(page.locator('#p2kUsername')).to_be_visible()
            ctx.close();browser.close()
            print('PASS F mobile root, app alias, classic fragments and explicit UI choices, guest deep-link protection')
    except Exception:
        log.seek(0);print(log.read()[-5000:],file=sys.stderr);raise
    finally:
        proc.terminate();proc.wait(timeout=10);log.close()
