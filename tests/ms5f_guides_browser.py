#!/usr/bin/env python3
"""Exercise the actual candidate guide pages and public router, including a warm MS3 image cache."""
import hashlib
import http.server
import threading
import html
import io
import os
import re
import shutil
import socket
import subprocess
import sys
import tempfile
import time
import urllib.request
import zipfile
from pathlib import Path
from PIL import Image
from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parents[1]
GUIDES = ('concept','welcome','dashboard','match-assistant','recruitment-alerts','points-ranks',
          'achievements','team-matches','arenas-tournaments','hall-profile')
OLD = 'assets/guides/dashboard/01-dashboard.webp'
OLD_HEAD = '3f589598a28c2828a19df8e811523805b9bb365d'
PROOFS = ROOT / 'ms5f-proofs'
PROOFS.mkdir(exist_ok=True)
def digest(b): return hashlib.sha256(b).hexdigest()

with tempfile.TemporaryDirectory() as work:
    app = Path(work)/'public'
    app.mkdir()
    # Supply the unchanged dependencies from the exact checkout; all changed files
    # and all guide screenshots must come from the delivered candidate.
    shutil.copytree(ROOT/'server/release-control/src', app/'server/release-control/src')
    for rel in ('server/team-points/src/AchievementArtwork.php',
                'server/team-points/src/AchievementCatalog.php','assets/images/p2k-logo.jpg'):
        dest=app/rel;dest.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(ROOT/rel,dest)
    with zipfile.ZipFile(sys.argv[1]) as z:
        prefix,=[p.removesuffix('CANDIDATE_RELEASE.json')+'payload/' for p in z.namelist() if p.endswith('/CANDIDATE_RELEASE.json')]
        entries={p.removeprefix(prefix):z.read(p) for p in z.namelist() if p.startswith(prefix) and not p.endswith('/')}
    assert 'PublicRouter.php' in entries
    for name in entries:
        if name.startswith(('assets/guides/','server/guides/','api/guides/','server/release-control/src/')) or name in ('assets/css/guides.css','VERSION','PublicRouter.php'):
            path=app/name;path.parent.mkdir(parents=True,exist_ok=True);path.write_bytes(entries[name])
    assert (app/'VERSION').read_text().strip()=='2.16.12'
    assert all(f'server/guides/src/{g}.php' in entries for g in GUIDES)
    old_bytes=subprocess.check_output(['git','show',f'{OLD_HEAD}:{OLD}'],cwd=ROOT)
    new_bytes=entries[OLD]
    assert old_bytes!=new_bytes
    assert Image.open(io.BytesIO(new_bytes)).size==(1550,947)
    dashboard_url='/assets/guides/illustrations/dashboard/01-dashboard-'+digest(new_bytes)[:16]+'.webp'
    assert entries[dashboard_url[1:]]==new_bytes
    (app/OLD).write_bytes(old_bytes)
    (app/'index.html').write_text('<html><body><img src="/'+OLD+'"></body></html>')
    with socket.socket() as sock:
        sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
    base=f'http://127.0.0.1:{port}'
    log=(Path(work)/'server.log').open('w+')
    proc=subprocess.Popen(['php','-S',f'127.0.0.1:{port}','-t',str(app),str(app/'PublicRouter.php')],cwd=app,stdout=log,stderr=log)
    try:
        for i in range(60):
            try:
                with urllib.request.urlopen(base,timeout=1) as r: assert r.status==200
                break
            except OSError: time.sleep(.1)
        else: raise RuntimeError('PHP public router never became ready')
        with sync_playwright() as pw:
            exe=os.environ.get('CHROMIUM') or shutil.which('chromium') or shutil.which('google-chrome')
            browser=pw.chromium.launch(executable_path=exe,headless=True,args=['--no-sandbox'])
            context=browser.new_context(viewport={'width':1360,'height':1000})
            page=context.new_page()
            def load_images():
                return page.locator('.guide-article img').evaluate_all("""async images => {
                  for (const i of images) i.loading='eager';
                  await Promise.all(images.map(i=>i.decode()));
                  return images.map(i=>({url:i.getAttribute('src'),width:i.naturalWidth,height:i.naturalHeight,alt:i.alt}));
                }""")
            # Prime real browser cache with the MS3 file at the previous URL. No
            # request interception, which would disable caching in Chromium.
            with page.expect_response(lambda r:r.url==base+'/'+OLD) as prime:
                assert page.goto(base).status==200
            assert digest(prime.value.body())==digest(old_bytes)
            assert 'max-age=2592000' in prime.value.headers.get('cache-control','')
            assert page.locator('img').evaluate('(i)=>i.naturalWidth')==Image.open(io.BytesIO(old_bytes)).width
            (app/OLD).write_bytes(new_bytes)
            cached=page.evaluate("""async u => Array.from(new Uint8Array(await (await fetch(u,{cache:'force-cache'})).arrayBuffer()))""",'/'+OLD)
            assert bytes(cached)==old_bytes,'Old image was not actually cached'
            assert page.goto(base+'/guides/').status==200
            assert page.locator('.guide-index-copy').count()==10
            assert not page.locator('.guide-index-copy').first.is_hidden()
            page.screenshot(path=str(PROOFS/'catalogue.png'),full_page=True)
            unique=set()
            for g in GUIDES:
                assert page.goto(base+'/guides/?guide='+g).status==200,g
                assert page.locator('.guide-article').count()==1
                assert not re.search(r'UI v[234]',page.locator('body').inner_text(),re.I),g
                imgs=load_images()
                for im in imgs:
                    url=im['url'];match=re.fullmatch(r'/assets/guides/illustrations/(.+)-([a-f0-9]{16})\.webp',url)
                    assert match and im['alt'] and im['width'] and im['height'],(g,im)
                    data=entries[url[1:]]
                    assert digest(data).startswith(match[2]),url
                    assert data==entries['assets/guides/'+match[1]+'.webp'],url
                    # Verify actual router response against exact installer bytes.
                    with urllib.request.urlopen(base+url) as r:
                        assert r.status==200 and r.headers['Content-Type']=='image/webp'
                        assert r.read()==data,url
                    assert (im['width'],im['height'])==Image.open(io.BytesIO(data)).size
                    unique.add(url)
                if g in ('welcome','dashboard','arenas-tournaments'):
                    assert dashboard_url in [i['url'] for i in imgs],g
                    page.locator('img[src="'+dashboard_url+'"]').screenshot(path=str(PROOFS/(g+'-dashboard.png')))
                if g=='points-ranks':
                    assert any('04-live-points-' in i['url'] for i in imgs)
                    assert 'three wins in a row bring you 9 points' in page.locator('body').inner_text()
                if g=='achievements':
                    assert page.locator('[data-achievement]').count()==200
                    assert page.locator('details.guide-achievement-family[open]').count()==0
                    page.locator('details.guide-achievement-family summary').first.click()
                    assert page.locator('details.guide-achievement-family[open]').count()==1
                if g in ('welcome','recruitment-alerts'):
                    assert any('02-chesscom-authorization-' in i['url'] for i in imgs)
                if g=='dashboard':
                    for label in ('Daily','Live','Arenas','Trophy Spotlight','Club Progress','Hall of Fame','Recommended matches','My Space'):
                        assert label in page.locator('body').inner_text(),label
                print('PASS public guide:',g,len(imgs),'images',flush=True)
            assert len(unique)==17,len(unique)
            assert page.goto(base+'/api/guides/?guide=dashboard').status==200
            # True cross-origin parent, without request interception.
            class Parent(http.server.BaseHTTPRequestHandler):
                def do_GET(self):
                    src=base+'/guides/?embed=1'
                    body=('<html><body style="margin:0"><iframe title="P2K" '
                          'style="width:100%;height:800px;border:0" src="'+html.escape(src)+'"></iframe></body></html>').encode()
                    self.send_response(200);self.send_header('Content-Type','text/html');self.end_headers();self.wfile.write(body)
            parent=http.server.ThreadingHTTPServer(('127.0.0.1',0),Parent)
            thread=threading.Thread(target=parent.serve_forever,daemon=True);thread.start()
            try:
                page.set_viewport_size({'width':390,'height':900})
                page.goto(f'http://127.0.0.1:{parent.server_port}/')
                frame=page.frame_locator('iframe')
                frame.locator('.guide-index-copy').first.wait_for()
                assert frame.locator('.guide-index-copy').count()==10
                assert frame.locator('header').count()==0
                for g in GUIDES:
                    frame.locator(f'a[href="/guides/?guide={g}&embed=1"]').click()
                    frame.locator('.guide-article').wait_for()
                    assert frame.locator('header').count()==0
                    assert len(context.pages)==1
                    assert frame.locator('body').evaluate('(b)=>b.scrollWidth <= window.innerWidth')
                    for link in frame.locator('.guide-article a[href]').evaluate_all('(links)=>links.map(a=>[a.getAttribute("href"),a.target,a.rel])'):
                        href,target,rel=link
                        if href.startswith('#'):
                            assert not target
                        elif href.startswith('/guides/'):
                            assert 'embed=1' in href and not target
                        else:
                            assert target=='_blank' and 'noopener' in rel and 'noreferrer' in rel
                    frame.locator('nav a[href="/guides/?embed=1"]').click()
                    frame.locator('.guide-index-copy').first.wait_for()
                frame.locator('a[href="/guides/?guide=welcome&embed=1"]').click()
                frame.locator('.guide-article').wait_for()
                frame.locator('.guide-article a[href="/guides/?guide=dashboard&embed=1"]').click()
                frame.locator('.guide-article').wait_for()
                assert frame.locator('h1').inner_text()=='Your P2K Dashboard'
                frame.locator('.guide-article a[href="#personal"]').click()
                assert frame.locator('#personal').is_visible()
                assert len(context.pages)==1
                page.screenshot(path=str(PROOFS/'embedded-mobile.png'))
                with page.expect_popup() as popup:
                    frame.locator('.guide-article a[href="/?ui=v3"]').first.click()
                popup.value.wait_for_load_state();popup.value.close()
                assert frame.locator('h1').inner_text()=='Your P2K Dashboard'
                for query,allowed in (('?embed=1',True),('?guide=welcome&embed=1',True),('?guide=welcome',False),('',False),('?embed[]=1',False)):
                    with urllib.request.urlopen(base+'/guides/'+query) as response:
                        assert ('frame-ancestors https: http:' in response.headers['Content-Security-Policy'])==allowed
                print('PASS cross-origin iframe, all 10 articles, in-frame guide cross-link, anchor, back, mobile width and outside-service popup')
            finally:
                parent.shutdown();parent.server_close()
            context.close();browser.close()
            print('PASS exact installer, actual public router, all 17 content-addressed illustrations, actual stale MS3 browser cache and current dashboard in all three affected articles')
    except Exception:
        log.seek(0)
        print(log.read()[-6000:],file=sys.stderr)
        raise
    finally:
        proc.terminate();proc.wait(timeout=10);log.close()
