#!/usr/bin/env python3
"""Build a cumulative D candidate from the exact qualified C ZIP."""
import hashlib,importlib.util,json,re,subprocess,sys,zipfile
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
BASE='6f6f987f3ff3c46ebcaf7b0c4b9f82149bab6590'
BASE_SHA='40500c7f37be3328d8bde001b35f5fa3a13f62b1ea95525dae6edda34101869a'
MANIFESTS=('CANDIDATE_PAYLOAD.sha256','RECOVERY_PLANE.sha256')
RECOVERY=()
OVERLAY=(
    'ClubIntelligence.html',
    'OAuthPerformanceLab.html',
    'VideoWidgetEngine.html',
    'api/emailalerts/index.php',
    'assets/admin/club-reports.html',
    'assets/admin/personal-recap.html',
    'assets/admin/video-widget-engine.html',
    'assets/js/admin/tool-registry.js',
    'assets/js/dashboard/match-assistant.js',
    'assets/js/pages/club-intelligence.js',
    'assets/js/pages/dashboard-v2.js',
    'assets/js/pages/emailalerts-frame.js',
    'assets/js/pages/personal-recap.js',
    'assets/js/shared/real-oauth.js',
    'assets/js/shared/traffic-analytics.js',
    'assets/js/site-config.js',
    'assets/js/widgets/p2k-administrator-v21510.js',
    'assets/js/widgets/p2k-competition-v2159.js',
    'server/events-showcase/public/embed-card.php',
    'server/events-showcase/public/embed.php',
    'server/guides/src/achievements.php',
    'server/guides/src/arenas-tournaments.php',
    'server/guides/src/concept.php',
    'server/guides/src/dashboard.php',
    'server/guides/src/hall-profile.php',
    'server/guides/src/match-assistant.php',
    'server/guides/src/points-ranks.php',
    'server/guides/src/team-matches.php',
    'server/guides/src/welcome.php',
    'server/shared/TrafficAnalytics.php',
    'server/team-points/public/detailed-match-analysis.php',
    'server/team-points/public/lppm.php',
    'server/team-points/public/oauth.php',
    'server/team-points/src/OAuthSession.php',
    'server/widgets/public/embed.php',
)
GENERATED=('app/index.html','matchassistant/index.html')
def sha(data):return hashlib.sha256(data).hexdigest()
def load(path):
    with zipfile.ZipFile(path) as z:
        assert z.testzip() is None
        name,=[n for n in z.namelist() if n.endswith('/CANDIDATE_RELEASE.json')]
        prefix=name[:-len('CANDIDATE_RELEASE.json')]
        assert all(n.startswith(prefix) for n in z.namelist())
        files={n[len(prefix):]:z.read(n) for n in z.namelist() if not n.endswith('/')}
    meta=json.loads(files['CANDIDATE_RELEASE.json']);assert sha(files[MANIFESTS[0]])==meta['payload_manifest_sha256']
    manifests={}
    for manifest in MANIFESTS:
        paths=set()
        for line in files[manifest].decode().splitlines():
            if not line.strip():continue
            digest,p=line.split(None,1);p=p.strip().removeprefix('./')
            assert sha(files['payload/'+p])==digest and p not in paths,p
            paths.add(p)
        manifests[manifest]=paths
    assert len(manifests[MANIFESTS[1]])==8
    return files,meta,manifests
def renderer(name):
    spec=importlib.util.spec_from_file_location('shell',ROOT/'tools'/name)
    module=importlib.util.module_from_spec(spec);spec.loader.exec_module(module);return module.render
def cache(data,p,oldkey,key):
    if p.lower().endswith(('.html','.htm','.js','.php','.css')):
        for v in (oldkey,'p2k-2.17.0-b-route-1','p2k-2.17.0-c-route-1','p2k-2.17.0-d-route-1'):data=data.replace(v.encode(),key.encode())
        names=b'|'.join(re.escape(Path(n).name.encode()) for n in OVERLAY if n.endswith(('.js','.css')))
        data=re.sub(rb'(\b(?:'+names+rb')\?v=)[^"\'\s<>]+',lambda m:m.group(1)+key.encode(),data)
        # Overlaid files from the exact source may have older historical asset stamps.
        # Keep every versioned shell asset coherent with the candidate build.
        if p in OVERLAY:
            data=re.sub(rb'((?:assets/[^"\'\s<>?]+\.(?:js|css))\?v=)[^"\'\s<>]+',lambda m:m.group(1)+key.encode(),data)
    return data
def verify(base,candidate):
    orig,old,oldpaths=load(base);new,meta,paths=load(candidate)
    assert old['version']==meta['version']=='2.17.0' and old['source_head']==BASE
    assert meta['accepted_public_builds'][0]=={'version':'2.17.0','source_head':BASE}
    payload,recovery=paths.values();oldpayload,oldrecovery=oldpaths.values()
    assert payload==oldpayload|set(OVERLAY)|set(GENERATED)
    assert recovery==oldrecovery
    for p in recovery:
        if p not in RECOVERY:assert orig['payload/'+p]==new['payload/'+p],p
    for p in oldpayload-set(OVERLAY)-set(GENERATED):
        assert new['payload/'+p]==cache(orig['payload/'+p],p,old['cache_key'],meta['cache_key']),p
    assert new['payload/app/index.html']==renderer('generate-p2k-app-shell.py')(new['payload/ui-v2.html'].decode()).encode()
    assert new['payload/matchassistant/index.html']==renderer('generate-p2k-assistant-shell.py')(new['payload/FindMatch.htm'].decode(),meta['cache_key']).encode()
    assert b'data-p2k-assistant-entry' not in new['payload/FindMatch.htm']
    assert b'Loading Match Assistant' in new['payload/index.html']
    assert b'data-p2k-app-entry' not in new['payload/index.html']
    print('PASS cumulative D package, unchanged root and legacy assistant, shared generated shells, unrelated bytes unchanged:',len(payload),'payload,',len(recovery),'recovery')
def main():
    source=Path(sys.argv[1]);assert sha(source.read_bytes())==BASE_SHA
    files,old,manifests=load(source)
    assert old['version']=='2.17.0' and old['source_head']==BASE
    head=subprocess.check_output(['git','rev-parse','HEAD'],cwd=ROOT,text=True).strip()
    subprocess.check_call(['git','merge-base','--is-ancestor',BASE,head],cwd=ROOT)
    assert (ROOT/'VERSION').read_text().strip()=='2.17.0'
    app=renderer('generate-p2k-app-shell.py');assistant=renderer('generate-p2k-assistant-shell.py')
    assert (ROOT/'app/index.html').read_text()==app((ROOT/'ui-v2.html').read_text())
    assert (ROOT/'matchassistant/index.html').read_text()==assistant((ROOT/'FindMatch.htm').read_text())
    payload,recovery=manifests.values();assert set(RECOVERY)<=recovery
    key=f'p2k-2.17.0-{head[:12]}-{sha((head+"|2170-d").encode())[:16]}'
    for p in RECOVERY:files['payload/'+p]=(ROOT/p).read_bytes()
    for p in OVERLAY:files['payload/'+p]=(ROOT/p).read_bytes();payload.add(p)
    for p in payload:files['payload/'+p]=cache(files['payload/'+p],p,old['cache_key'],key)
    files['payload/app/index.html']=app(files['payload/ui-v2.html'].decode()).encode()
    files['payload/matchassistant/index.html']=assistant(files['payload/FindMatch.htm'].decode(),key).encode()
    payload.update(GENERATED)
    for manifest,pp in manifests.items():
        files[manifest]=''.join(sha(files['payload/'+p])+'  ./'+p+'\n' for p in sorted(pp)).encode()
    meta={**old,'source_head':head,'cache_key':key,'build_id':old['build_id']+'-v2170-d-'+head[:12],
          'qualification_workflow':'p2k-v2170-d.yml','payload_manifest_sha256':sha(files[MANIFESTS[0]]),
          'accepted_public_builds':[{'version':'2.17.0','source_head':BASE}]+old['accepted_public_builds']}
    files['CANDIDATE_RELEASE.json']=(json.dumps(meta,indent=2)+'\n').encode()
    files['README.txt']+=b'\n'+(ROOT/'docs/v2170-d.md').read_bytes()
    out=ROOT/'dist';out.mkdir(exist_ok=True)
    label='P2K_2.17.0_D_RC';archive=out/(label+'_'+head[:12]+'.zip')
    with zipfile.ZipFile(archive,'w',zipfile.ZIP_DEFLATED,compresslevel=9) as z:
        for p,data in sorted(files.items()):z.writestr(label+'/'+p,data)
    verify(source,archive)
    (out/'P2K_2170_D_SHA256SUMS.txt').write_text(sha(archive.read_bytes())+'  '+archive.name+'\n')
    print('PACKAGE',archive.name,'SHA256',sha(archive.read_bytes()),flush=True)
if __name__=='__main__':main()
