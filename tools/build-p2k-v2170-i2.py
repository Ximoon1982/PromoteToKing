#!/usr/bin/env python3
"""Cumulative I2, derived from the exact promoted I1 package."""
import argparse,importlib.util,json,re,subprocess,zipfile
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location('e1',ROOT/'tools/build-p2k-v2170-e1.py')
e1=importlib.util.module_from_spec(spec);spec.loader.exec_module(e1)
sha,load,stamp,MANIFESTS=e1.sha,e1.load,e1.stamp,e1.MANIFESTS
BASE='52613b0e1a0f557bfeea62349f1ac27f8c52a81f'
BASE_SHA='a95997121b4fe3d9c9c43066362c94fd8009c3b8df80670a93a19d73178163ad'
SHELL='AnalyzeMatch.html'
OVERLAYS={'assets/js/pages/analyze-match.js','assets/js/shared/ongoing-match-projection.js'}
PATTERN=rb'((?:ongoing-match-projection\.js|analyze-match\.js)\?v=)[^"\s<>]+'
def rewrite(data,key):
    result,n=re.subn(PATTERN,lambda m:m.group(1)+key.encode(),data)
    assert n==2,n
    return result
def verify(base,candidate):
    orig,old,oldpaths=load(base);new,meta,paths=load(candidate)
    assert old['version']==meta['version']=='2.17.0' and old['source_head']==BASE
    assert meta['accepted_public_builds'][0]=={'version':'2.17.0','source_head':BASE}
    assert oldpaths==paths
    payload,recovery=paths.values()
    for p in recovery:assert orig['payload/'+p]==new['payload/'+p],p
    for p in payload:
        expected=(ROOT/p).read_bytes() if p in OVERLAYS else orig['payload/'+p]
        if p==SHELL:expected=rewrite(expected,meta['cache_key'])
        assert new['payload/'+p]==stamp(expected,p,old['cache_key'],meta['cache_key']),p
    print('PASS I2: exact I1 predecessor; unchanged recovery plane; only ongoing analyzer code and cache references changed')
def main():
    parser=argparse.ArgumentParser()
    parser.add_argument('base',type=Path)
    # For exact connector-recovered, independently verified source only; CI uses actual git HEAD.
    parser.add_argument('--verified-connector-head')
    opts=parser.parse_args()
    source=opts.base;assert sha(source.read_bytes())==BASE_SHA
    files,old,manifests=load(source)
    assert old['source_head']==BASE and old['version']=='2.17.0'
    if opts.verified_connector_head:
        head=opts.verified_connector_head
        assert re.fullmatch('[a-f0-9]{40}',head) and head!=BASE
    else:
        head=subprocess.check_output(['git','rev-parse','HEAD'],cwd=ROOT,text=True).strip()
        subprocess.check_call(['git','merge-base','--is-ancestor',BASE,head],cwd=ROOT)
        assert (ROOT/'VERSION').read_text().strip()=='2.17.0'
        previous=subprocess.check_output(['git','show',BASE+':'+SHELL],cwd=ROOT)
        assert rewrite(previous,'p2k-2.17.0-i2-fairplay-1')==(ROOT/SHELL).read_bytes()
    payload,recovery=manifests.values()
    key=f'p2k-2.17.0-{head[:12]}-{sha((head+"|2170-i2").encode())[:16]}'
    for p in OVERLAYS:
        assert p in payload
        files['payload/'+p]=(ROOT/p).read_bytes()
    files['payload/'+SHELL]=rewrite(files['payload/'+SHELL],key)
    for p in payload:files['payload/'+p]=stamp(files['payload/'+p],p,old['cache_key'],key)
    for manifest,pp in manifests.items():
        files[manifest]=''.join(sha(files['payload/'+p])+'  ./'+p+'\n' for p in sorted(pp)).encode()
    meta={**old,'source_head':head,'cache_key':key,'build_id':old['build_id']+'-v2170-i2-'+head[:12],
          'qualification_workflow':'p2k-v2170-i2.yml','payload_manifest_sha256':sha(files[MANIFESTS[0]]),
          'accepted_public_builds':[{'version':'2.17.0','source_head':BASE}]+old['accepted_public_builds']}
    files['CANDIDATE_RELEASE.json']=(json.dumps(meta,indent=2)+'\n').encode()
    files['README.txt']+=b'\n'+(ROOT/'docs/v2170-i2.md').read_bytes()
    out=ROOT/'dist';out.mkdir(exist_ok=True)
    label='P2K_2.17.0_I2_RC';archive=out/(label+'_'+head[:12]+'.zip')
    with zipfile.ZipFile(archive,'w',zipfile.ZIP_DEFLATED,compresslevel=9) as z:
        for p,data in sorted(files.items()):z.writestr(label+'/'+p,data)
    verify(source,archive)
    (out/'P2K_2170_I2_SHA256SUMS.txt').write_text(sha(archive.read_bytes())+'  '+archive.name+'\n')
    print('PACKAGE',archive.name,'SHA256',sha(archive.read_bytes()),flush=True)
if __name__=='__main__':main()
