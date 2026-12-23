#!/usr/bin/env python3
"""Actual candidate header geometry at desktop, tablet and narrow mobile widths."""
import json,os,shutil,socket,subprocess,sys,tempfile,time,urllib.request,zipfile
from pathlib import Path
from urllib.parse import urlparse,parse_qs
from playwright.sync_api import sync_playwright,expect
ROOT=Path(__file__).resolve().parents[1]
def write(path,data):path.parent.mkdir(parents=True,exist_ok=True);path.write_bytes(data)
with tempfile.TemporaryDirectory() as work:
    app=Path(work)/'site';app.mkdir()
    # Unchanged assets and stable PHP libraries from the exact checkout; all
    # candidate-owned changes from the actual delivered archive.
    for name in ('assets','config','server/release-control/src'):
        shutil.copytree(ROOT/name,app/name)
    with zipfile.ZipFile(sys.argv[1]) as z:
        prefix,=[p.removesuffix('CANDIDATE_RELEASE.json')+'payload/' for p in z.namelist() if p.endswith('/CANDIDATE_RELEASE.json')]
        for p in z.namelist():
            if p.startswith(prefix) and not p.endswith('/'):write(app/p.removeprefix(prefix),z.read(p))
    with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
    origin=f'http://127.0.0.1:{port}'
    log=(Path(work)/'php.log').open('w+')
    proc=subprocess.Popen(['php','-S',f'127.0.0.1:{port}','-t',str(app),str(app/'PublicRouter.php')],cwd=app,stdout=log,stderr=log)
    try:
        for i in range(60):
            try:
                with urllib.request.urlopen(origin+'/app/',timeout=1) as r:assert r.status==200
                break
            except OSError:time.sleep(.1)
        else:raise RuntimeError('router did not start')
        proof=ROOT/'e217-proofs';proof.mkdir(exist_ok=True)
        with sync_playwright() as pw:
            exe=os.environ.get('CHROMIUM') or shutil.which('chromium') or shutil.which('google-chrome')
            browser=pw.chromium.launch(executable_path=exe,headless=True,args=['--no-sandbox'])
            for mode,width in [('guest',1440),('member',1440),('admin',1440),('member',768),('guest',390),('member',390),('guest',320),('admin',320)]:
                ctx=browser.new_context(viewport={'width':width,'height':900})
                page=ctx.new_page();requests=[];nested=[];errors=[];logins=[]
                fixture='testpromoter'
                def route(r):
                    u=urlparse(r.request.url);p=u.path;q=parse_qs(u.query)
                    if u.netloc!=urlparse(origin).netloc:
                        if u.hostname=='api.chess.com':r.fulfill(json={'username':fixture,'matches':[],'registered':[],'in_progress':[],'finished':[],'admins':[]})
                        else:r.abort()
                        return
                    requests.append(p)
                    if p.startswith('/app/') and p not in ('/app/','/app/index.html'):
                        nested.append(p);r.abort();return
                    if p=='/server/team-points/public/oauth.php':
                        action=q.get('action',['session'])[0]
                        if action=='login':
                            logins.append(q.get('return',[''])[0]);r.fulfill(content_type='text/html',body='<h1>OAuth fixture login</h1>');return
                        if action=='session':
                            r.fulfill(json={'ok':True,'enabled':True,'authenticated':mode!='guest','profile':{'username':fixture,'isAdmin':mode=='admin','avatar':'/assets/images/p2k-logo.jpg'} if mode!='guest' else None,'csrf':'fixture-csrf','admin_bootstrap':'fixture-assertion' if mode=='admin' else ''});return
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
                    if r.request.is_navigation_request() and p.endswith(('.html','.htm')) and p not in ('/index.html','/ui-v2.html','/app/index.html','/matchassistant/index.html'):
                        if p=='/FindMatch.htm' or p not in ('/index.html','/ui-v2.html'):r.fulfill(content_type='text/html',body='<h1>Tool fixture</h1>');return
                    r.continue_()
                ctx.route('**/*',route)
                page.on('pageerror',lambda e: errors.append(str(e)))
                target='/matchassistant/?variant=chess960'
                assert page.goto(origin+target).status==200
                expect(page.locator('.site-header')).to_be_visible()
                expect(page.locator('.site-header h1')).to_have_text('Promote to King')
                expect(page.locator('#p2kAssistantPageTitle')).to_have_text('Match Assistant')
                expect(page.locator('.site-header .site-logo-link')).to_be_visible()
                expect(page.locator('nav[aria-label="Website"] a')).to_have_attribute('href','/app/')
                expect(page.locator('#p2kMatchAssistant > .header')).to_be_hidden()
                assert page.locator('#p2kUserAvatar').count()==1
                assert page.locator('#p2kAuthHost').count()==1
                if mode=='guest':
                    expect(page.locator('#p2kAuthHost .p2k-auth-login-button')).to_be_enabled()
                    expect(page.locator('#p2kUsername')).to_be_visible()
                else:
                    expect(page.locator('#p2kAuthHost .p2k-auth-avatar-button')).to_be_visible()
                    expect(page.locator('.p2k-auth-assistant-user')).to_be_visible()
                    expect(page.locator('#p2kUsername')).to_be_hidden()
                expect(page.locator('#p2kSearchButton')).to_be_visible()
                box=page.evaluate("""() => {
                  const rect=s=>{let r=document.querySelector(s).getBoundingClientRect();return {x:r.x,y:r.y,width:r.width,height:r.height,right:r.right,bottom:r.bottom}};
                  return {logo:rect('.site-header .site-logo-link'),brand:rect('.p2k-assistant-brand'),auth:rect('#p2kAuthHost'),bar:rect('.p2k-assistant-pagebar'),finder:rect('#p2kMatchAssistant'),shell:rect('.site-shell'),scroll:document.documentElement.scrollWidth,client:document.documentElement.clientWidth}
                }""")
                assert box['scroll']<=box['client']+1,(mode,width,box)
                assert box['logo']['right']<=box['brand']['x']+1 and box['brand']['right']<=box['auth']['x']+1,(mode,width,box)
                assert box['auth']['right']<=box['shell']['right']+1,(mode,width,box)
                assert max(box['logo']['y'],box['auth']['y']) < min(box['logo']['bottom'],box['auth']['bottom']),(mode,width,box)
                assert abs(box['finder']['width']-box['bar']['width'])<=1 and abs(box['finder']['x']-box['bar']['x'])<=1,(mode,width,box)
                if width>=1360:assert box['finder']['width']>=1100,(mode,width,box)
                page.screenshot(path=str(proof/f'{mode}-{width}.png'))
                if mode=='guest':
                    page.locator('#p2kAuthHost .p2k-auth-login-button').click()
                    expect(page.locator('h1')).to_have_text('OAuth fixture login')
                    assert logins[-1]==target,logins
                else:
                    page.locator('#p2kAuthHost .p2k-auth-avatar-button').click()
                    expect(page.locator('#p2kAuthModal')).to_be_visible()
                    page.locator('.p2k-auth-close').click()
                    expect(page.locator('#p2kAuthModal')).to_be_hidden()
                assert not nested,nested
                assert not errors,errors
                ctx.close()
                print('PASS E actual standalone header',mode,width,flush=True)
            browser.close()
    finally:
        proc.terminate();proc.wait(timeout=10)
        log.close()
