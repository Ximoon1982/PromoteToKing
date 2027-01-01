#!/usr/bin/env python3
"""Cumulative ACH-D from exact ACH-B archive contents, no recovery-plane changes."""
import argparse,hashlib,importlib.util,json,re,subprocess,zipfile
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location('e1',ROOT/'tools/build-p2k-v2170-e1.py')
e1=importlib.util.module_from_spec(spec);spec.loader.exec_module(e1)
sha,load,stamp,MANIFESTS=e1.sha,e1.load,e1.stamp,e1.MANIFESTS
BASE='9169785f83cb15ef331be3e360bb01ae8a5b306d'
BASE_CONTENT_SHA='b7c0bbcb0bbc5daace3aac83002a78ebc45e90023f986267d3b052659b7bf64d'
OVERLAYS={'server/team-points/src/'+name+'.php' for name in ('AnalyticsBuilder','CareerProgression','ClubIntelligenceService','Repository')}
def content_digest(files):
    h=hashlib.sha256()
    for p,b in sorted(files.items()):h.update(p.encode()+b'\0'+hashlib.sha256(b).digest())
    return h.hexdigest()
def verify(base,candidate):
    orig,old,oldpaths=load(base);new,meta,paths=load(candidate)
    assert content_digest(orig)==BASE_CONTENT_SHA
    assert old['version']==meta['version']=='2.17.0' and old['source_head']==BASE
    assert meta['accepted_public_builds'][0]=={'version':'2.17.0','source_head':BASE}
    assert oldpaths==paths and set(orig)==set(new)
    payload,recovery=paths.values()
    for p in recovery:assert orig['payload/'+p]==new['payload/'+p],p
    for p in payload:
        expected=(ROOT/p).read_bytes() if p in OVERLAYS else orig['payload/'+p]
        assert new['payload/'+p]==stamp(expected,p,old['cache_key'],meta['cache_key']),p
    print('PASS ACH-D: exact ACH-B content; unchanged recovery plane; only current-roster/meta chronology PHP overlays and cache stamps changed')
def main():
    parser=argparse.ArgumentParser()
    parser.add_argument('base',type=Path)
    parser.add_argument('--verified-connector-head')
    opts=parser.parse_args()
    files,old,manifests=load(opts.base)
    assert content_digest(files)==BASE_CONTENT_SHA
    assert old['source_head']==BASE and old['version']=='2.17.0'
    if opts.verified_connector_head:
        head=opts.verified_connector_head
        assert re.fullmatch('[a-f0-9]{40}',head) and head!=BASE
    else:
        head=subprocess.check_output(['git','rev-parse','HEAD'],cwd=ROOT,text=True).strip()
        subprocess.check_call(['git','merge-base','--is-ancestor',BASE,head],cwd=ROOT)
        assert (ROOT/'VERSION').read_text().strip()=='2.17.0'
        for p in OVERLAYS:
            assert subprocess.check_output(['git','show',BASE+':'+p],cwd=ROOT)==files['payload/'+p],p
    payload,recovery=manifests.values()
    key=f'p2k-2.17.0-{head[:12]}-{sha((head+"|2170-ach-d").encode())[:16]}'
    for p in OVERLAYS:
        assert p in payload
        files['payload/'+p]=(ROOT/p).read_bytes()
    for p in payload:files['payload/'+p]=stamp(files['payload/'+p],p,old['cache_key'],key)
    for manifest,pp in manifests.items():
        files[manifest]=''.join(sha(files['payload/'+p])+'  ./'+p+'\n' for p in sorted(pp)).encode()
    meta={**old,'source_head':head,'cache_key':key,'build_id':old['build_id']+'-v2170-ach-d-'+head[:12],
          'qualification_workflow':'p2k-v2170-ach-d.yml','payload_manifest_sha256':sha(files[MANIFESTS[0]]),
          'accepted_public_builds':[{'version':'2.17.0','source_head':BASE}]+old['accepted_public_builds']}
    files['CANDIDATE_RELEASE.json']=(json.dumps(meta,indent=2)+'\n').encode()
    files['README.txt']+=b'\n'+(ROOT/'docs/v2170-ach-d.md').read_bytes()
    out=ROOT/'dist';out.mkdir(exist_ok=True)
    label='P2K_2.17.0_ACH_D_RC';archive=out/(label+'_'+head[:12]+'.zip')
    with zipfile.ZipFile(archive,'w',zipfile.ZIP_DEFLATED,compresslevel=9) as z:
        for p,data in sorted(files.items()):
            # Fixed ZIP metadata makes CI and local rebuilds byte-reproducible.
            info=zipfile.ZipInfo(label+'/'+p,(2027,1,1,0,0,0))
            info.compress_type=zipfile.ZIP_DEFLATED
            z.writestr(info,data,compress_type=zipfile.ZIP_DEFLATED,compresslevel=9)
    verify(opts.base,archive)
    (out/'P2K_2170_ACH_D_SHA256SUMS.txt').write_text(sha(archive.read_bytes())+'  '+archive.name+'\n')
    print('PACKAGE',archive.name,'SHA256',sha(archive.read_bytes()),flush=True)
if __name__=='__main__':main()
