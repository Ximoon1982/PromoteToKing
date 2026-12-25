#!/usr/bin/env python3
"""Cumulative MAF5: scoped single-match upstream freshness verification."""
import importlib.util,json,subprocess,sys,zipfile
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location('e1',ROOT/'tools/build-p2k-v2170-e1.py')
e1=importlib.util.module_from_spec(spec);spec.loader.exec_module(e1)
sha,load,stamp,MANIFESTS=e1.sha,e1.load,e1.stamp,e1.MANIFESTS
BASE='8632c1b224a0156b01a2937190c1eebc569cca2c'
BASE_SHA='601c6f7a6d5182fb1707e3506e78c1f2859ed473f1b6368401ae25a2d8e305e7'
OVERLAY=('server/team-points/src/OAuthSession.php','assets/js/shared/api-transport.js','assets/js/shared/api-request-coordinator.js','assets/js/shared/match-history-ui.js','assets/js/pages/analyze-match.js')
def verify(base,candidate):
    orig,old,oldpaths=load(base);new,meta,paths=load(candidate)
    assert old['version']==meta['version']=='2.17.0' and old['source_head']==BASE
    assert meta['accepted_public_builds'][0]=={'version':'2.17.0','source_head':BASE}
    assert oldpaths==paths
    payload,recovery=paths.values()
    for p in recovery:assert orig['payload/'+p]==new['payload/'+p],p
    for p in payload:
        if p in OVERLAY:
            assert new['payload/'+p]==stamp((ROOT/p).read_bytes(),p,old['cache_key'],meta['cache_key']),p
            assert orig['payload/'+p]!=new['payload/'+p],p
        else:assert stamp(orig['payload/'+p],p,old['cache_key'],meta['cache_key'])==new['payload/'+p],p
    assert b'Loading Match Assistant' in new['payload/index.html']
    assert b'data-p2k-app-entry' not in new['payload/index.html']
    assert b'member-guide-link' not in new['payload/app/index.html']
    print('PASS MAF5 only scoped fresh-match gateway/client/history code changed, other payload differs solely by cache stamp, recovery unchanged')
def main():
    source=Path(sys.argv[1]);assert sha(source.read_bytes())==BASE_SHA
    files,old,manifests=load(source)
    assert old['version']=='2.17.0' and old['source_head']==BASE
    head=subprocess.check_output(['git','rev-parse','HEAD'],cwd=ROOT,text=True).strip()
    subprocess.check_call(['git','merge-base','--is-ancestor',BASE,head],cwd=ROOT)
    assert (ROOT/'VERSION').read_text().strip()=='2.17.0'
    payload,recovery=manifests.values()
    for p in OVERLAY:
        previous=subprocess.check_output(['git','show',BASE+':'+p],cwd=ROOT)
        assert files['payload/'+p]==previous
        files['payload/'+p]=(ROOT/p).read_bytes()
    key=f'p2k-2.17.0-{head[:12]}-{sha((head+"|2170-maf5").encode())[:16]}'
    for p in payload:files['payload/'+p]=stamp(files['payload/'+p],p,old['cache_key'],key)
    for manifest,pp in manifests.items():
        files[manifest]=''.join(sha(files['payload/'+p])+'  ./'+p+'\n' for p in sorted(pp)).encode()
    meta={**old,'source_head':head,'cache_key':key,'build_id':old['build_id']+'-v2170-maf5-'+head[:12],
          'qualification_workflow':'p2k-v2170-maf5.yml','payload_manifest_sha256':sha(files[MANIFESTS[0]]),
          'accepted_public_builds':[{'version':'2.17.0','source_head':BASE}]+old['accepted_public_builds']}
    files['CANDIDATE_RELEASE.json']=(json.dumps(meta,indent=2)+'\n').encode()
    files['README.txt']+=b'\n'+(ROOT/'docs/v2170-maf5.md').read_bytes()
    out=ROOT/'dist';out.mkdir(exist_ok=True)
    label='P2K_2.17.0_MAF5_RC';archive=out/(label+'_'+head[:12]+'.zip')
    with zipfile.ZipFile(archive,'w',zipfile.ZIP_DEFLATED,compresslevel=9) as z:
        for p,data in sorted(files.items()):z.writestr(label+'/'+p,data)
    verify(source,archive)
    (out/'P2K_2170_MAF5_SHA256SUMS.txt').write_text(sha(archive.read_bytes())+'  '+archive.name+'\n')
    print('PACKAGE',archive.name,'SHA256',sha(archive.read_bytes()),flush=True)
if __name__=='__main__':main()
