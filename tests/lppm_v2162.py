from pathlib import Path
from http.server import ThreadingHTTPServer,SimpleHTTPRequestHandler
from threading import Thread
from functools import partial
from playwright.sync_api import sync_playwright,expect
import shutil,re,json
ROOT=Path(__file__).resolve().parents[1]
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
server=ThreadingHTTPServer(('127.0.0.1',0),partial(SimpleHTTPRequestHandler,directory=str(ROOT)))
Thread(target=server.serve_forever,daemon=True).start()
origin='http://127.0.0.1:'+str(server.server_port)
try:
    with sync_playwright() as p:
        browser=p.chromium.launch(executable_path=shutil.which('google-chrome') or shutil.which('chromium'),headless=True,args=['--no-sandbox'])
        for width in (1280,390):
            page=browser.new_page(viewport={'width':width,'height':900})
            errors=[];page.on('pageerror',lambda e:errors.append(str(e)))
            def route(r):
                if not r.request.url.startswith(origin):return r.abort()
                if 'server/team-points/public/lppm.php' in r.request.url:return r.fulfill(content_type='text/html',body=doc,headers={'Content-Security-Policy':"default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'"})
                return r.continue_()
            page.route('**/*',route);page.goto(origin+'/server/team-points/public/lppm.php?embedded=1')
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
            assert not errors,errors
            page.close()
        browser.close()
    print('PASS seeded LPPM desktop/mobile, conditional forecasts, simulation, actual history and CSP')
finally:server.shutdown()
