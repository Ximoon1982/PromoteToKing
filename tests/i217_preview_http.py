#!/usr/bin/env python3
"""I candidate install, signed preview, analyzer asset identity, promotion and rollback.
PHP's built-in server ignores .htaccess. The fixture dispatches the SAME
entry paths as the tested Apache rules to the actual PHP routers; it does
not substitute the preview authorization, slot or Release Control code.
"""
import http.client,json,os,re,socket,subprocess,sys,tempfile,time
from pathlib import Path
from urllib.parse import urlencode
from http.cookies import SimpleCookie
ROOT=Path(__file__).resolve().parents[1]
def main():
    with tempfile.TemporaryDirectory(prefix='p2k-f217-') as tmp:
        tmp=Path(tmp);root=tmp/'public';root.mkdir();sessions=tmp/'sessions';sessions.mkdir()
        result=subprocess.check_output(['php',str(ROOT/'tests/i217_prepare_fixture.php'),sys.argv[1],sys.argv[2],str(root)],text=True)
        ids=json.loads(result.strip().splitlines()[-1]);old=ids['public_release'];new=ids['candidate_release']
        for token,name in (('x'*26,'ximoon'),('z'*26,'ordinary-user')):
            (sessions/('sess_'+token)).write_text(f'p2k_tp_admin_username|s:{len(name)}:"{name}";p2k_tp_expires|i:{int(time.time())+600};p2k_tp_csrf|s:4:"csrf";')
        route=tmp/'router.php'
        route.write_text('''<?php
$root=__DIR__.'/public';$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
if ($path==='/ReleaseControl.php') require $root.'/ReleaseControl.php';
elseif (!empty($_COOKIE['P2KRC_PREVIEW'])) require $root.'/PreviewRouter.php';
else require $root.'/PublicRouter.php';
''')
        with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
        log=(tmp/'php.log').open('w+')
        server=subprocess.Popen(['php','-d',f'session.save_path={sessions}','-S',f'127.0.0.1:{port}','-t',str(root),str(route)],env=dict(os.environ,P2K_RELEASE_CONTROL_ADMINS='ximoon'),stdout=log,stderr=log)
        def request(path,cookie='',data=None,binary=False):
            h={'Cookie':cookie} if cookie else {}
            if 'analyzer-green-ratings.php' in path:h['Referer']=f'http://127.0.0.1:{port}/AnalyzeMatch.html'
            if data is not None:h['Content-Type']='application/x-www-form-urlencoded'
            c=http.client.HTTPConnection('127.0.0.1',port,timeout=15)
            try:
                c.request('POST' if data is not None else 'GET',path,body=urlencode(data) if data is not None else None,headers=h)
                r=c.getresponse(); body=r.read();body=body if binary else body.decode('utf-8','replace')
                return r.status,dict(r.getheaders()),body
            finally:c.close()
        def csrf(html):
            match=re.search(r'name="csrf" value="([^"]+)"',html);assert match,'Missing control CSRF'
            return match.group(1)
        def require_page(path,marker,release,preview=False,cookie=''):
            status,headers,html=request(path,cookie)
            key='X-P2K-Candidate-Preview' if preview else 'X-P2K-Public-Release'
            assert status==200 and marker in html and headers.get(key)==release,(path,status,headers,html[:150])
            if preview:assert 'no-store' in headers.get('Cache-Control','')
            return html
        def require_icons(release,cookie='',preview=False):
            pages=('/', '/app/', '/matchassistant/', '/guides/', '/recap2026/', '/trophies/', '/FindMatch.htm', '/AnalyzeMatch.html')
            assets=(('/favicon.ico?v=p2k-2170-h-1','image/x-icon',b'\x00\x00\x01\x00\x03\x00'),
                    ('/assets/images/p2k-favicon-32.png?v=p2k-2170-h-1','image/png',b'\x89PNG\r\n\x1a\n'),
                    ('/assets/images/p2k-apple-touch-icon.png?v=p2k-2170-h-1','image/png',b'\x89PNG\r\n\x1a\n'))
            key='X-P2K-Candidate-Preview' if preview else 'X-P2K-Public-Release'
            for path in pages:
                for url,_,_ in assets:
                    require_page(path,url,release,preview,cookie)
            for url,mime,signature in assets:
                status,headers,body=request(url,cookie,binary=True)
                assert status==200 and headers.get(key)==release and headers.get('Content-Type')==mime and body.startswith(signature),(url,status,headers)
                if mime=='image/png':
                    size=32 if '32.png' in url else 180
                    assert int.from_bytes(body[16:20],'big')==int.from_bytes(body[20:24],'big')==size
                if preview:assert 'no-store' in headers.get('Cache-Control','')
            assert request('/favicon.ico',cookie,binary=True)[0]==200
        def require_models(release,cookie='',preview=False):
            html=require_page('/MatchCreationAnalyzer.htm','p2kCreationAnalyzer',release,preview,cookie)
            refs=re.findall(r'<script[^>]+src="([^"]*(?:match-lineup-model|registration-forecast|match-creation-analyzer)\.js\?v=[^"]+)"',html)
            assert len(refs)==3,refs
            key,=set(x.split('?v=')[1] for x in refs)
            assert key.startswith('p2k-2.17.0-'+new.split('-')[-1]+'-'),key
            key_header='X-P2K-Candidate-Preview' if preview else 'X-P2K-Public-Release'
            for ref,marker in zip(refs,('ratingValue','model.ratingValue','forecastFailureItems')):
                status,headers,body=request('/'+ref.lstrip('/'),cookie)
                assert status==200 and headers.get(key_header)==release and marker in body,(ref,status,headers)
            assert key in require_page('/AnalyzeMatch.html','match-lineup-model.js?v='+key,release,preview,cookie)
        def require_ongoing(release,cookie='',preview=False):
            html=require_page('/AnalyzeMatch.html','ongoing-match-projection.js?v=',release,preview,cookie)
            refs=re.findall(r'(?:src|href)="([^"]*(?:ongoing-match-projection\.js|analyze-match\.js|analyze-match\.css)\?v=[^"]+)"',html)
            assert len(refs)==3,refs
            key,=set(x.split('?v=')[1] for x in refs)
            assert key.startswith('p2k-2.17.0-'+new.split('-')[-1]+'-')
            for ref in refs:
                require_page('/'+ref,'Ongoing score' if '.css?' in ref else ('P2K_ONGOING_MATCH'),release,preview,cookie)
            # Auth-gated endpoint must not return any stats to unauthenticated callers.
            endpoint='/server/team-points/public/analyzer-green-ratings.php?names=ximoon&variant=chess'
            status,headers,body=request(endpoint,cookie)
            # A preview signed in as admin may lack Green database credentials in
            # this fixture; 503 is the intentional acquisition fallback.
            assert status in (401,403,503,200), (status,body)
            if not cookie:assert status in (401,403), (status,body)
            else:assert status in (503,200), (status,body)
            assert headers.get('X-P2K-Candidate-Preview' if preview else 'X-P2K-Public-Release')==release
        admin='P2KTPSESSID='+'x'*26;member='P2KTPSESSID='+'z'*26
        try:
            for _ in range(60):
                try:
                    status,_,_=request('/ReleaseControl.php')
                    assert status==401,status
                    break
                except (ConnectionError,OSError):time.sleep(.1)
            else:raise RuntimeError('HTTP fixture failed to start')
            assert request('/ReleaseControl.php',member)[0]==403
            status,_,html=request('/ReleaseControl.php',admin);assert status==200
            assert 'Preview candidate for me' in html and 'Open candidate website' not in html
            assert status==200
            require_page('/','data-p2k-app-entry="official"',old)
            require_page('/app/','data-p2k-app-entry="official"',old)
            require_page('/matchassistant/','p2k-assistant-shell',old)
            status,h,_=request('/ReleaseControl.php',admin,{'action':'enable-preview','csrf':csrf(html),'preview_user':'ximoon'})
            assert status==303 and 'preview_result=enabled' in h.get('Location',''),(status,h)
            c=SimpleCookie();c.load(h['Set-Cookie']);preview=c['P2KRC_PREVIEW'].value
            assert preview and c['P2KRC_PREVIEW']['httponly'] and c['P2KRC_PREVIEW']['secure']
            pc=admin+'; P2KRC_PREVIEW='+preview
            status,_,html=request('/ReleaseControl.php',pc);assert status==200
            for link,label in (('/app/','Open candidate website'),('/','Open candidate homepage'),('/matchassistant/','Open candidate Match Assistant')):
                assert f'href="{link}">{label}</a>' in html,(link,label)
            assert 'Stop preview' in html
            for url,marker in (('/app/','data-p2k-app-entry="official"'),('/app?view=admin','data-p2k-app-entry="official"'),('/app/index.html','data-p2k-app-entry="official"'),('/matchassistant/','p2k-assistant-shell'),('/matchassistant','p2k-assistant-shell'),('/matchassistant/index.html','p2k-assistant-shell'),('/','data-p2k-app-entry="official"'),('/index.html','Loading Match Assistant'),('/?ui=v3','data-p2k-app-entry="official"'),('/?page=hall&hall=live','data-p2k-app-entry="official"'),('/ui-v2.html?ui=v3','Promote to King'),('/FindMatch.htm','p2kMatchAssistant'),('/recap2026/','pyr'),('/assets/css/match-assistant-standalone.css','.p2k-assistant-shell'),('/assets/css/site.css','.site-header')):
                require_page(url,marker,new,preview=True,cookie=pc)
            assert 'p2k-assistant-shell' not in require_page('/FindMatch.htm','p2kMatchAssistant',new,True,pc)
            # The root is exactly the same document, not a redirect or duplicate.
            assert require_page('/','data-p2k-app-entry="official"',new,True,pc)==require_page('/app/','data-p2k-app-entry="official"',new,True,pc)
            # Real guide and recap routes use the new collector only in G.
            for path,marker in (('/guides/','data-p2k-traffic-page="/guides/"'),('/guides/?guide=concept','data-p2k-traffic-page="/guides/concept"'),('/recap2026/','data-p2k-traffic-page="/recap2026/"'),('/trophies/','data-p2k-traffic-page="/trophies/"')):
                require_page(path,marker,new,True,pc)
            assert '/favicon.ico?v=p2k-2170-h-1' in require_page('/','data-p2k-app-entry="official"',old)
            require_icons(new,pc,True)
            require_models(new,pc,True)
            require_ongoing(new,pc,True)
            require_page("/MatchCreationAnalyzer.htm","match-lineup-model.js?v=p2k-2.17.0-"+old.split("-")[-1]+"-",old)
            # Same requests from a separate browser continue serving F.
            require_page('/','data-p2k-app-entry="official"',old)
            require_page('/matchassistant/','p2k-assistant-shell',old)
            # Real preview blocks mutation even after direct navigation links are available.
            assert request('/api/member-preferences/',pc,{'timezone':'UTC'})[0]==409
            assert request('/',member+'; P2KRC_PREVIEW='+preview)[0]==302
            assert request('/',admin+'; P2KRC_PREVIEW=invalid.cookie')[0]==302
            status,h,_=request('/ReleaseControl.php',pc,{'action':'promote-candidate','csrf':csrf(html),'confirm':'yes'})
            assert status==303 and 'deployment_result=promoted' in h.get('Location',''),(status,h)
            require_page('/matchassistant/','p2k-assistant-shell',new)
            require_page('/app/','data-p2k-app-entry="official"',new)
            assert require_page('/','data-p2k-app-entry="official"',new)==require_page('/app/','data-p2k-app-entry="official"',new)
            assert 'data-p2k-app-entry' not in require_page('/index.html','Loading Match Assistant',new)
            require_page('/FindMatch.htm','p2kMatchAssistant',new)
            require_icons(new)
            require_models(new)
            require_ongoing(new)
            state,_,html=request('/ReleaseControl.php',admin)
            assert state==200 and 'Open candidate website' not in html
            status,h,_=request('/ReleaseControl.php',admin,{'action':'rollback','csrf':csrf(html),'confirm':'yes'})
            assert status==303 and 'deployment_result=rolled-back' in h.get('Location',''),(status,h)
            require_page('/matchassistant/','p2k-assistant-shell',old)
            require_page('/app/','data-p2k-app-entry="official"',old)
            require_page('/','data-p2k-app-entry="official"',old)
            # The recovery-plane update remains installed after slot rollback.
            assert 'default-homepage.txt' in (root/'PublicRouter.php').read_text()
            assert 'default-homepage.txt' in (root/'PreviewRouter.php').read_text()
            print('PASS I actual H1/I installer, isolated preview and promoted analyzer assets, icons, promotion and rollback')
        except Exception:
            log.flush();log.seek(0);print(log.read()[-18000:]);raise
        finally:
            server.terminate();server.wait(timeout=10);log.close()
if __name__=='__main__':main()
