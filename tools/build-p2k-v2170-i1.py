#!/usr/bin/env python3
"""Cumulative I1: registration history after start and complete archive exports."""
import importlib.util,json,re,subprocess,sys,zipfile
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location('e1',ROOT/'tools/build-p2k-v2170-e1.py')
e1=importlib.util.module_from_spec(spec);spec.loader.exec_module(e1)
sha,load,stamp,MANIFESTS=e1.sha,e1.load,e1.stamp,e1.MANIFESTS
BASE='755303805d3f8c9ea90819e840560cdca0ae19e4'
BASE_SHA='d269b1a070e7b40f50405c0933eff301c1f0f676a9a9705a222abeff30cbb101'
SHELLS={'AnalyzeMatch.html','AnalyzeMatches.htm','server/team-points/public/detailed-match-analysis.php'}
OVERLAYS={'assets/js/pages/analyze-match.js','assets/js/shared/match-history-ui.js','assets/css/match-history.css'}
PATTERN=rb'((?:match-history-ui\.js|match-history\.css|analyze-match\.js)\?v=)[^"\s<>]+'
def rewrite(data,p,key):
    result,n=re.subn(PATTERN,lambda m:m.group(1)+key.encode(),data)
    assert n==(3 if p=='AnalyzeMatch.html' else 2),(p,n)
    return result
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
        if p in SHELLS:expected=rewrite(expected,p,meta['cache_key'])
        assert new['payload/'+p]==stamp(expected,p,old['cache_key'],meta['cache_key']),p
    print('PASS I1: exact I predecessor; unchanged recovery plane; only historical analysis, style and cache references changed')
def main():
    source=Path(sys.argv[1]);assert sha(source.read_bytes())==BASE_SHA
    files,old,manifests=load(source)
    assert old['source_head']==BASE and old['version']=='2.17.0'
    head=subprocess.check_output(['git','rev-parse','HEAD'],cwd=ROOT,text=True).strip()
    subprocess.check_call(['git','merge-base','--is-ancestor',BASE,head],cwd=ROOT)
    assert (ROOT/'VERSION').read_text().strip()=='2.17.0'
    payload,recovery=manifests.values()
    key=f'p2k-2.17.0-{head[:12]}-{sha((head+"|2170-i1").encode())[:16]}'
    for p in SHELLS:
        previous=subprocess.check_output(['git','show',BASE+':'+p],cwd=ROOT)
        assert rewrite(previous,p,'p2k-2.17.0-i1-history-1')==(ROOT/p).read_bytes(),p
        files['payload/'+p]=rewrite(files['payload/'+p],p,key)
    for p in OVERLAYS:files['payload/'+p]=(ROOT/p).read_bytes()
    payload.update(OVERLAYS)
    for p in payload:files['payload/'+p]=stamp(files['payload/'+p],p,old['cache_key'],key)
    for manifest,pp in manifests.items():
        files[manifest]=''.join(sha(files['payload/'+p])+'  ./'+p+'\n' for p in sorted(pp)).encode()
    meta={**old,'source_head':head,'cache_key':key,'build_id':old['build_id']+'-v2170-i1-'+head[:12],
          'qualification_workflow':'p2k-v2170-i1.yml','payload_manifest_sha256':sha(files[MANIFESTS[0]]),
          'accepted_public_builds':[{'version':'2.17.0','source_head':BASE}]+old['accepted_public_builds']}
    files['CANDIDATE_RELEASE.json']=(json.dumps(meta,indent=2)+'\n').encode()
    files['README.txt']+=b'\n'+(ROOT/'docs/v2170-i1.md').read_bytes()
    out=ROOT/'dist';out.mkdir(exist_ok=True)
    label='P2K_2.17.0_I1_RC';archive=out/(label+'_'+head[:12]+'.zip')
    with zipfile.ZipFile(archive,'w',zipfile.ZIP_DEFLATED,compresslevel=9) as z:
        for p,data in sorted(files.items()):z.writestr(label+'/'+p,data)
    verify(source,archive)
    (out/'P2K_2170_I1_SHA256SUMS.txt').write_text(sha(archive.read_bytes())+'  '+archive.name+'\n')
    print('PACKAGE',archive.name,'SHA256',sha(archive.read_bytes()),flush=True)
if __name__=='__main__':main()
