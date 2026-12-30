#!/usr/bin/env python3
"""Cumulative H1: atomic registration model cache identity and result accounting."""
import importlib.util,json,re,subprocess,sys,zipfile
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location('e1',ROOT/'tools/build-p2k-v2170-e1.py')
e1=importlib.util.module_from_spec(spec);spec.loader.exec_module(e1)
sha,load,stamp,MANIFESTS=e1.sha,e1.load,e1.stamp,e1.MANIFESTS
BASE='e7ebb22b223441fdccba428f86b8fec0a44673aa'
BASE_SHA='064adfc614f0316745fe673f7ad1c632936438c5e8129b8a147fc9eb8829a5fa'
SHELLS=('MatchCreationAnalyzer.htm','AnalyzeMatch.html','api/emailalerts/index.php')
OVERLAY='assets/js/pages/match-creation-analyzer.js'
SOURCE_KEY='p2k-2.17.0-h1-lineup-1'
pattern=rb'((?:match-lineup-model|registration-forecast|match-creation-analyzer)\.js)\?v=[^"\s<>]+'
def rewrite(data,p,key):
    result,n=re.subn(pattern,lambda m:m.group(1)+b'?v='+key.encode(),data)
    assert n==(3 if p==SHELLS[0] else 1),(p,n)
    return result
def verify(base,candidate):
    orig,old,oldpaths=load(base);new,meta,paths=load(candidate)
    assert old['version']==meta['version']=='2.17.0' and old['source_head']==BASE
    assert meta['accepted_public_builds'][0]=={'version':'2.17.0','source_head':BASE}
    assert oldpaths==paths
    payload,recovery=paths.values()
    for p in recovery:assert orig['payload/'+p]==new['payload/'+p],p
    for p in payload:
        expected=(ROOT/p).read_bytes() if p==OVERLAY else orig['payload/'+p]
        if p in SHELLS:expected=rewrite(expected,p,meta['cache_key'])
        assert new['payload/'+p]==stamp(expected,p,old['cache_key'],meta['cache_key']),p
    for p in payload:
        if p.lower().endswith(('.html','.htm','.php')):
            for m in re.finditer(rb'match-lineup-model\.js\?v=([^"\s<>]+)',new['payload/'+p]):
                assert m.group(1)==meta['cache_key'].encode(),(p,m.group(1))
    # No transport, model, recovery, storage, or competing feature changes.
    assert new['payload/app/default-homepage.txt']==b'official-app-v1\n'
    assert new['payload/app/index.html']==e1.render(new['payload/ui-v2.html'].decode()).encode()
    print('PASS H1: exact H predecessor and identical manifests paths/recovery; every lineup-model URL uses candidate identity, unrelated payload bytes unchanged apart from cache stamps')
def main():
    source=Path(sys.argv[1]);assert sha(source.read_bytes())==BASE_SHA
    files,old,manifests=load(source)
    assert old['source_head']==BASE and old['version']=='2.17.0'
    head=subprocess.check_output(['git','rev-parse','HEAD'],cwd=ROOT,text=True).strip()
    subprocess.check_call(['git','merge-base','--is-ancestor',BASE,head],cwd=ROOT)
    assert (ROOT/'VERSION').read_text().strip()=='2.17.0'
    payload,recovery=manifests.values()
    key=f'p2k-2.17.0-{head[:12]}-{sha((head+"|2170-h1").encode())[:16]}'
    for p in SHELLS:
        previous=subprocess.check_output(['git','show',BASE+':'+p],cwd=ROOT)
        assert rewrite(previous,p,SOURCE_KEY)==(ROOT/p).read_bytes(),p
        files['payload/'+p]=rewrite(files['payload/'+p],p,key)
    files['payload/'+OVERLAY]=(ROOT/OVERLAY).read_bytes()
    for p in payload:files['payload/'+p]=stamp(files['payload/'+p],p,old['cache_key'],key)
    for manifest,pp in manifests.items():
        files[manifest]=''.join(sha(files['payload/'+p])+'  ./'+p+'\n' for p in sorted(pp)).encode()
    meta={**old,'source_head':head,'cache_key':key,'build_id':old['build_id']+'-v2170-h1-'+head[:12],
          'qualification_workflow':'p2k-v2170-h1.yml','payload_manifest_sha256':sha(files[MANIFESTS[0]]),
          'accepted_public_builds':[{'version':'2.17.0','source_head':BASE}]+old['accepted_public_builds']}
    files['CANDIDATE_RELEASE.json']=(json.dumps(meta,indent=2)+'\n').encode()
    files['README.txt']+=b'\n'+(ROOT/'docs/v2170-h1.md').read_bytes()
    out=ROOT/'dist';out.mkdir(exist_ok=True)
    label='P2K_2.17.0_H1_RC';archive=out/(label+'_'+head[:12]+'.zip')
    with zipfile.ZipFile(archive,'w',zipfile.ZIP_DEFLATED,compresslevel=9) as z:
        for p,data in sorted(files.items()):z.writestr(label+'/'+p,data)
    verify(source,archive)
    (out/'P2K_2170_H1_SHA256SUMS.txt').write_text(sha(archive.read_bytes())+'  '+archive.name+'\n')
    print('PACKAGE',archive.name,'SHA256',sha(archive.read_bytes()),flush=True)
if __name__=='__main__':main()
