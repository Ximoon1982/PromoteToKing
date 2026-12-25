#!/usr/bin/env python3
"""Cumulative F: release-owned default homepage choice, selected only by the routers."""
import importlib.util,json,subprocess,sys,zipfile
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location('e1',ROOT/'tools/build-p2k-v2170-e1.py')
e1=importlib.util.module_from_spec(spec);spec.loader.exec_module(e1)
sha,load,stamp,MANIFESTS=e1.sha,e1.load,e1.stamp,e1.MANIFESTS
BASE='96ac85eccf0ce3a34c059eb0b63508d8210e011f'
BASE_SHA='54eab6935e1c09dd01d41b84ea38c12b4c9749134dcce4c03d73866e25d9dca3'
RECOVERY=('PublicRouter.php','PreviewRouter.php')
OVERLAY=('assets/js/pages/ui-version-gate.js',)
MARKER='app/default-homepage.txt'
def verify(base,candidate):
    orig,old,oldpaths=load(base);new,meta,paths=load(candidate)
    assert old['version']==meta['version']=='2.17.0' and old['source_head']==BASE
    assert meta['accepted_public_builds'][0]=={'version':'2.17.0','source_head':BASE}
    payload,recovery=paths.values();oldpayload,oldrecovery=oldpaths.values()
    assert payload==oldpayload|{MARKER} and recovery==oldrecovery
    for p in recovery:
        if p in RECOVERY:
            assert new['payload/'+p]==(ROOT/p).read_bytes() and orig['payload/'+p]!=new['payload/'+p],p
        else: assert orig['payload/'+p]==new['payload/'+p],p
    for p in oldpayload:
        expected=(ROOT/p).read_bytes() if p in OVERLAY else orig['payload/'+p]
        assert new['payload/'+p]==stamp(expected,p,old['cache_key'],meta['cache_key']),p
    assert new['payload/'+MARKER]==b'official-app-v1\n'
    assert b'Loading Match Assistant' in new['payload/index.html']
    assert b'data-p2k-app-entry' not in new['payload/index.html']
    assert b'data-p2k-app-entry="official"' in new['payload/app/index.html']
    assert b'p2k-assistant-shell' in new['payload/matchassistant/index.html']
    assert b'member-guide-link' not in new['payload/app/index.html']
    assert b'function matchSourceCheck' in new['payload/assets/js/shared/api-transport.js']
    print('PASS F: one new slot marker, scoped gate, two guarded routers, unchanged legacy and official shells, all unrelated payload bytes apart from cache stamps')
def main():
    source=Path(sys.argv[1]);assert sha(source.read_bytes())==BASE_SHA
    files,old,manifests=load(source)
    assert old['version']=='2.17.0' and old['source_head']==BASE
    head=subprocess.check_output(['git','rev-parse','HEAD'],cwd=ROOT,text=True).strip()
    subprocess.check_call(['git','merge-base','--is-ancestor',BASE,head],cwd=ROOT)
    assert (ROOT/'VERSION').read_text().strip()=='2.17.0'
    payload,recovery=manifests.values()
    assert MARKER not in payload and set(RECOVERY)<=recovery
    for p in (*OVERLAY,*RECOVERY):
        previous=subprocess.check_output(['git','show',BASE+':'+p],cwd=ROOT)
        assert files['payload/'+p]==previous,p
        files['payload/'+p]=(ROOT/p).read_bytes()
    files['payload/'+MARKER]=(ROOT/MARKER).read_bytes();payload.add(MARKER)
    key=f'p2k-2.17.0-{head[:12]}-{sha((head+"|2170-f").encode())[:16]}'
    for p in payload:files['payload/'+p]=stamp(files['payload/'+p],p,old['cache_key'],key)
    for manifest,pp in manifests.items():
        files[manifest]=''.join(sha(files['payload/'+p])+'  ./'+p+'\n' for p in sorted(pp)).encode()
    meta={**old,'source_head':head,'cache_key':key,'build_id':old['build_id']+'-v2170-f-'+head[:12],
          'qualification_workflow':'p2k-v2170-f.yml','payload_manifest_sha256':sha(files[MANIFESTS[0]]),
          'accepted_public_builds':[{'version':'2.17.0','source_head':BASE}]+old['accepted_public_builds']}
    files['CANDIDATE_RELEASE.json']=(json.dumps(meta,indent=2)+'\n').encode()
    files['README.txt']+=b'\n'+(ROOT/'docs/v2170-f.md').read_bytes()
    out=ROOT/'dist';out.mkdir(exist_ok=True)
    label='P2K_2.17.0_F_RC';archive=out/(label+'_'+head[:12]+'.zip')
    with zipfile.ZipFile(archive,'w',zipfile.ZIP_DEFLATED,compresslevel=9) as z:
        for p,data in sorted(files.items()):z.writestr(label+'/'+p,data)
    verify(source,archive)
    (out/'P2K_2170_F_SHA256SUMS.txt').write_text(sha(archive.read_bytes())+'  '+archive.name+'\n')
    print('PACKAGE',archive.name,'SHA256',sha(archive.read_bytes()),flush=True)
if __name__=='__main__':main()
