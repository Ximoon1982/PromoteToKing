#!/usr/bin/env python3
"""Cumulative E1: remove only redundant dashboard-context guide links."""
import hashlib,importlib.util,json,re,subprocess,sys,zipfile
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
BASE='500323a8460b559d8530aaa16a5692a277c68175'
BASE_SHA='5baebe26f4b91f974c9e44778ce96d9209615b539e10a0216e15959a977c47e4'
MANIFESTS=('CANDIDATE_PAYLOAD.sha256','RECOVERY_PLANE.sha256')
SHELLS=('ui-v2.html','app/index.html')
def sha(b):return hashlib.sha256(b).hexdigest()
def load(path):
    with zipfile.ZipFile(path) as z:
        assert z.testzip() is None
        name,=[n for n in z.namelist() if n.endswith('/CANDIDATE_RELEASE.json')]
        prefix=name[:-len('CANDIDATE_RELEASE.json')]
        assert all(n.startswith(prefix) for n in z.namelist())
        files={n[len(prefix):]:z.read(n) for n in z.namelist() if not n.endswith('/')}
    meta=json.loads(files['CANDIDATE_RELEASE.json'])
    assert sha(files[MANIFESTS[0]])==meta['payload_manifest_sha256']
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
def render(source):
    spec=importlib.util.spec_from_file_location('app_shell',ROOT/'tools/generate-p2k-app-shell.py')
    module=importlib.util.module_from_spec(spec);spec.loader.exec_module(module)
    return module.render(source)
def remove_links(b):
    out,n=re.subn(rb'(?m)^<div class="member-guide-links">[^\n]*</div>\n|^<a class="member-guide-link" hidden data-member-guide="dashboard" href="/guides/\?guide=match-assistant">Match Assistant guide</a>\n',b'',b)
    assert n==4 and b.count(b'class="member-guide-link"')==11
    assert b'member-guide-link' not in out
    # Public guest link, member card, guide index and standalone link survive.
    for marker in (b'id="mySpaceGuest"',b'data-open-guide="" href="/guides/"',b'data-my-space-subtab="guides"',b'id="mySpaceGuidesFrame"',b'href="/guides/" target="_blank"'):
        assert marker in out,marker
    return out
def stamp(b,p,old,new):
    return b.replace(old.encode(),new.encode()) if p.lower().endswith(('.html','.htm','.js','.php','.css')) else b
def verify(base,candidate):
    orig,old,oldpaths=load(base);new,meta,paths=load(candidate)
    assert old['version']==meta['version']=='2.17.0' and old['source_head']==BASE
    assert meta['accepted_public_builds'][0]=={'version':'2.17.0','source_head':BASE}
    assert oldpaths==paths
    payload,recovery=paths.values()
    for p in recovery:assert orig['payload/'+p]==new['payload/'+p],p
    for p in payload:
        expected=stamp(orig['payload/'+p],p,old['cache_key'],meta['cache_key'])
        if p in SHELLS:expected=remove_links(expected)
        assert expected==new['payload/'+p],p
    assert new['payload/app/index.html']==render(new['payload/ui-v2.html'].decode()).encode()
    assert b'Loading Match Assistant' in new['payload/index.html']
    assert b'data-p2k-app-entry' not in new['payload/index.html']
    assert b'p2k-assistant-shell' in new['payload/matchassistant/index.html']
    print('PASS E1 only eleven guide links removed from shared/generated shells; other payload differs solely by cache stamp; recovery unchanged')
def main():
    source=Path(sys.argv[1]);assert sha(source.read_bytes())==BASE_SHA
    files,old,manifests=load(source)
    assert old['version']=='2.17.0' and old['source_head']==BASE
    head=subprocess.check_output(['git','rev-parse','HEAD'],cwd=ROOT,text=True).strip()
    subprocess.check_call(['git','merge-base','--is-ancestor',BASE,head],cwd=ROOT)
    assert (ROOT/'VERSION').read_text().strip()=='2.17.0'
    assert (ROOT/'app/index.html').read_text()==render((ROOT/'ui-v2.html').read_text())
    # Prove the tracked source was modified only by the authorised removal.
    for p in SHELLS:
        previous=subprocess.check_output(['git','show',BASE+':'+p],cwd=ROOT)
        assert (ROOT/p).read_bytes()==remove_links(previous)
    key=f'p2k-2.17.0-{head[:12]}-{sha((head+"|2170-e1").encode())[:16]}'
    payload,recovery=manifests.values()
    for p in payload:
        b=stamp(files['payload/'+p],p,old['cache_key'],key)
        files['payload/'+p]=remove_links(b) if p in SHELLS else b
    for manifest,pp in manifests.items():
        files[manifest]=''.join(sha(files['payload/'+p])+'  ./'+p+'\n' for p in sorted(pp)).encode()
    meta={**old,'source_head':head,'cache_key':key,'build_id':old['build_id']+'-v2170-e1-'+head[:12],
          'qualification_workflow':'p2k-v2170-e1.yml','payload_manifest_sha256':sha(files[MANIFESTS[0]]),
          'accepted_public_builds':[{'version':'2.17.0','source_head':BASE}]+old['accepted_public_builds']}
    files['CANDIDATE_RELEASE.json']=(json.dumps(meta,indent=2)+'\n').encode()
    files['README.txt']+=b'\n'+(ROOT/'docs/v2170-e1.md').read_bytes()
    out=ROOT/'dist';out.mkdir(exist_ok=True)
    label='P2K_2.17.0_E1_RC';archive=out/(label+'_'+head[:12]+'.zip')
    with zipfile.ZipFile(archive,'w',zipfile.ZIP_DEFLATED,compresslevel=9) as z:
        for p,data in sorted(files.items()):z.writestr(label+'/'+p,data)
    verify(source,archive)
    (out/'P2K_2170_E1_SHA256SUMS.txt').write_text(sha(archive.read_bytes())+'  '+archive.name+'\n')
    print('PACKAGE',archive.name,'SHA256',sha(archive.read_bytes()),flush=True)
if __name__=='__main__':main()
