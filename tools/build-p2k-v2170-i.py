#!/usr/bin/env python3
"""Cumulative I: ongoing Open Match Analyzer, preserving H1 recovery."""
import importlib.util,json,re,subprocess,sys,zipfile
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location('e1',ROOT/'tools/build-p2k-v2170-e1.py')
e1=importlib.util.module_from_spec(spec);spec.loader.exec_module(e1)
sha,load,stamp,MANIFESTS=e1.sha,e1.load,e1.stamp,e1.MANIFESTS
BASE='410c3182dbd0c64c3fa2eba14659d1e0307f77e5'
BASE_SHA='cd7fd12d5ab273752c7aa113d498a876c23a4de0305bbad67e895faa086220fc'
SHELL='AnalyzeMatch.html'
OVERLAYS={'assets/js/pages/analyze-match.js','assets/css/analyze-match.css','assets/js/shared/ongoing-match-projection.js','server/team-points/public/analyzer-green-ratings.php'}
PATTERN=rb'((?:analyze-match\.css|analyze-match\.js)\?v=)[^"\s<>]+'
def rewrite(data,key):
    result,n=re.subn(PATTERN,lambda m:m.group(1)+key.encode(),data)
    assert n==2,n
    marker=b'<script src="assets/js/pages/analyze-match.js?v='+key.encode()+b'">'
    assert result.count(marker)==1
    return result.replace(marker,b'<script src="assets/js/shared/ongoing-match-projection.js?v='+key.encode()+b'"></script>'+marker)
def verify(base,candidate):
    orig,old,oldpaths=load(base);new,meta,paths=load(candidate)
    assert old['version']==meta['version']=='2.17.0' and old['source_head']==BASE
    assert meta['accepted_public_builds'][0]=={'version':'2.17.0','source_head':BASE}
    payload,recovery=paths.values()
    assert payload==oldpaths[MANIFESTS[0]]|OVERLAYS
    assert recovery==oldpaths[MANIFESTS[1]]
    for p in recovery:assert orig['payload/'+p]==new['payload/'+p],p
    for p in payload:
        expected=(ROOT/p).read_bytes() if p in OVERLAYS else orig['payload/'+p]
        if p==SHELL:expected=rewrite(expected,meta['cache_key'])
        assert new['payload/'+p]==stamp(expected,p,old['cache_key'],meta['cache_key']),p
    print('PASS I: H1 exact predecessor, only analyzer files added/changed; other payload differs solely by cache identity; recovery byte-identical')
def main():
    source=Path(sys.argv[1]);assert sha(source.read_bytes())==BASE_SHA
    files,old,manifests=load(source)
    assert old['source_head']==BASE and old['version']=='2.17.0'
    head=subprocess.check_output(['git','rev-parse','HEAD'],cwd=ROOT,text=True).strip()
    subprocess.check_call(['git','merge-base','--is-ancestor',BASE,head],cwd=ROOT)
    assert (ROOT/'VERSION').read_text().strip()=='2.17.0'
    payload,recovery=manifests.values()
    key=f'p2k-2.17.0-{head[:12]}-{sha((head+"|2170-i").encode())[:16]}'
    previous=subprocess.check_output(['git','show',BASE+':'+SHELL],cwd=ROOT)
    assert rewrite(previous,'p2k-2.17.0-i-1')==(ROOT/SHELL).read_bytes()
    files['payload/'+SHELL]=rewrite(files['payload/'+SHELL],key)
    for p in OVERLAYS:files['payload/'+p]=(ROOT/p).read_bytes()
    payload.update(OVERLAYS)
    for p in payload:files['payload/'+p]=stamp(files['payload/'+p],p,old['cache_key'],key)
    for manifest,pp in manifests.items():
        files[manifest]=''.join(sha(files['payload/'+p])+'  ./'+p+'\n' for p in sorted(pp)).encode()
    meta={**old,'source_head':head,'cache_key':key,'build_id':old['build_id']+'-v2170-i-'+head[:12],
          'qualification_workflow':'p2k-v2170-i.yml','payload_manifest_sha256':sha(files[MANIFESTS[0]]),
          'accepted_public_builds':[{'version':'2.17.0','source_head':BASE}]+old['accepted_public_builds']}
    files['CANDIDATE_RELEASE.json']=(json.dumps(meta,indent=2)+'\n').encode()
    files['README.txt']+=b'\n'+(ROOT/'docs/v2170-i.md').read_bytes()
    out=ROOT/'dist';out.mkdir(exist_ok=True)
    label='P2K_2.17.0_I_RC';archive=out/(label+'_'+head[:12]+'.zip')
    with zipfile.ZipFile(archive,'w',zipfile.ZIP_DEFLATED,compresslevel=9) as z:
        for p,data in sorted(files.items()):z.writestr(label+'/'+p,data)
    verify(source,archive)
    (out/'P2K_2170_I_SHA256SUMS.txt').write_text(sha(archive.read_bytes())+'  '+archive.name+'\n')
    print('PACKAGE',archive.name,'SHA256',sha(archive.read_bytes()),flush=True)
if __name__=='__main__':main()
