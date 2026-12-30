#!/usr/bin/env python3
"""Cumulative H: unrated registrations unaligned; dedicated favicon."""
import importlib.util,json,re,subprocess,sys,zipfile
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location('e1',ROOT/'tools/build-p2k-v2170-e1.py')
e1=importlib.util.module_from_spec(spec);spec.loader.exec_module(e1)
sha,load,stamp,MANIFESTS=e1.sha,e1.load,e1.stamp,e1.MANIFESTS
BASE='f8855b8db68b71a2b6abd67f9a42c4245f8f7322'
BASE_SHA='d7e1d300717513e3e832f8e642636cabe79a1fe9082792596ccaee94ec75f3bb'
MODELS=('assets/js/shared/match-lineup-model.js','assets/js/shared/registration-forecast.js','assets/js/shared/recruitment-lineup-core.js','assets/js/pages/site-tabs.js')
ICONS=('favicon.ico','assets/images/p2k-favicon-32.png','assets/images/p2k-apple-touch-icon.png')
SHELLS=('MatchCreationAnalyzer.htm','AnalyzeMatch.html','OAuthPerformanceLab.html','ui-v2.html','api/guides/index.php','assets/recap/index.html','AnalyzeMatches.htm','matchassistant/index.html','RecruitMatch.html','app/index.html','index.html','FindMatch.htm','server/team-points/public/detailed-match-analysis.php')
ADDED=('api/emailalerts/index.php','trophies/index.html')
pattern=rb'<link\b(?=[^>]*\brel="icon")(?=[^>]*\bhref="/?assets/images/p2k-logo\.jpg")[^>]*>'
links=b'\n'.join(re.findall(rb'<link\b[^>]*\brel="(?:icon|apple-touch-icon)"[^>]*>',(ROOT/'ui-v2.html').read_bytes()))
assert links.count(b'<link')==3
def transform(b,p):
    if p in SHELLS:
        b,n=re.subn(pattern,links,b);assert n==1,(p,n)
    elif p in ADDED:
        assert b.count(b'<head>')==1
        b=b.replace(b'<head>',b'<head>'+links)
    return b
def verify(base,candidate):
    orig,old,oldpaths=load(base);new,meta,paths=load(candidate)
    assert old['version']==meta['version']=='2.17.0' and old['source_head']==BASE
    assert meta['accepted_public_builds'][0]=={'version':'2.17.0','source_head':BASE}
    payload,recovery=paths.values();oldpayload,oldrecovery=oldpaths.values()
    assert payload==oldpayload|set(ICONS) and recovery==oldrecovery
    for p in recovery:assert orig['payload/'+p]==new['payload/'+p],p
    for p in payload:
        expected=(ROOT/p).read_bytes() if p in MODELS+ICONS else transform(orig['payload/'+p],p)
        assert new['payload/'+p]==stamp(expected,p,old['cache_key'],meta['cache_key']),p
    assert new['payload/app/default-homepage.txt']==b'official-app-v1\n'
    assert new['payload/app/index.html']==e1.render(new['payload/ui-v2.html'].decode()).encode()
    for p in SHELLS+ADDED:
        assert links in new['payload/'+p],p
    print('PASS H: exact G predecessor, scoped lineup/icon changes, all unrelated payload bytes apart from cache stamps, recovery plane and official homepage marker unchanged')
def main():
    source=Path(sys.argv[1]);assert sha(source.read_bytes())==BASE_SHA
    files,old,manifests=load(source)
    assert old['version']=='2.17.0' and old['source_head']==BASE
    head=subprocess.check_output(['git','rev-parse','HEAD'],cwd=ROOT,text=True).strip()
    subprocess.check_call(['git','merge-base','--is-ancestor',BASE,head],cwd=ROOT)
    assert (ROOT/'VERSION').read_text().strip()=='2.17.0'
    payload,recovery=manifests.values()
    for p in SHELLS+ADDED:
        previous=subprocess.check_output(['git','show',BASE+':'+p],cwd=ROOT)
        assert transform(previous,p)==(ROOT/p).read_bytes(),p
        files['payload/'+p]=transform(files['payload/'+p],p)
    for p in MODELS+ICONS:
        files['payload/'+p]=(ROOT/p).read_bytes();payload.add(p)
    key=f'p2k-2.17.0-{head[:12]}-{sha((head+"|2170-h").encode())[:16]}'
    for p in payload:files['payload/'+p]=stamp(files['payload/'+p],p,old['cache_key'],key)
    for manifest,pp in manifests.items():
        files[manifest]=''.join(sha(files['payload/'+p])+'  ./'+p+'\n' for p in sorted(pp)).encode()
    meta={**old,'source_head':head,'cache_key':key,'build_id':old['build_id']+'-v2170-h-'+head[:12],
          'qualification_workflow':'p2k-v2170-h.yml','payload_manifest_sha256':sha(files[MANIFESTS[0]]),
          'accepted_public_builds':[{'version':'2.17.0','source_head':BASE}]+old['accepted_public_builds']}
    files['CANDIDATE_RELEASE.json']=(json.dumps(meta,indent=2)+'\n').encode()
    files['README.txt']+=b'\n'+(ROOT/'docs/v2170-h.md').read_bytes()
    out=ROOT/'dist';out.mkdir(exist_ok=True)
    label='P2K_2.17.0_H_RC';archive=out/(label+'_'+head[:12]+'.zip')
    with zipfile.ZipFile(archive,'w',zipfile.ZIP_DEFLATED,compresslevel=9) as z:
        for p,data in sorted(files.items()):z.writestr(label+'/'+p,data)
    verify(source,archive)
    (out/'P2K_2170_H_SHA256SUMS.txt').write_text(sha(archive.read_bytes())+'  '+archive.name+'\n')
    print('PACKAGE',archive.name,'SHA256',sha(archive.read_bytes()),flush=True)
if __name__=='__main__':main()
