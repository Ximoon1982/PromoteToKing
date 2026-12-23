#!/usr/bin/env python3
"""Cumulative first candidate of 2.17.0, preserving MS5F runtime bytes except VERSION/cache key."""
import hashlib,json,subprocess,sys,zipfile
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
BASE='39192eb22633a92390425343d20cf4d7f39c8a2a'
BASE_SHA='2adc1bd459bbc4d669dc5deedfadb3e35b28651a2da4db38f24a0dbb6684d433'
VERSION='2.17.0'
MANIFESTS=('CANDIDATE_PAYLOAD.sha256','RECOVERY_PLANE.sha256')
def sha(data): return hashlib.sha256(data).hexdigest()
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
def expected(data,path,oldkey,newkey,version):
    if path=='VERSION':return version
    if path.lower().endswith(('.html','.htm','.js','.php')):return data.replace(oldkey.encode(),newkey.encode())
    return data
def verify(base,candidate):
    orig,old,oldpaths=load(base)
    new,meta,paths=load(candidate)
    assert oldpaths==paths and old['source_head']==BASE and old['version']=='2.16.12'
    assert meta['version']==VERSION and meta['accepted_public_builds'][0]=={'version':'2.16.12','source_head':BASE}
    assert meta['cache_key'].startswith('p2k-'+VERSION+'-'+meta['source_head'][:12]+'-')
    for p in paths[MANIFESTS[0]]:
        assert new['payload/'+p]==expected(orig['payload/'+p],p,old['cache_key'],meta['cache_key'],(VERSION+'\n').encode()),p
    for p in paths[MANIFESTS[1]]:
        assert new['payload/'+p]==orig['payload/'+p],p
    assert meta['cache_key'].encode() in new['payload/ui-v2.html']
    assert meta['cache_key'].encode() in new['payload/index.html']
    print('PASS byte-exact MS5F preservation (VERSION/cache key only),',len(paths[MANIFESTS[0]]),'payload files, 8 unchanged recovery files')
def main():
    source=Path(sys.argv[1])
    assert sha(source.read_bytes())==BASE_SHA
    files,old,manifests=load(source)
    assert old['version']=='2.16.12' and old['source_head']==BASE
    head=subprocess.check_output(['git','rev-parse','HEAD'],cwd=ROOT,text=True).strip()
    subprocess.check_call(['git','merge-base','--is-ancestor',BASE,head],cwd=ROOT)
    changes=set(subprocess.check_output(['git','diff','--name-only',BASE,head],cwd=ROOT,text=True).splitlines())
    assert changes=={'VERSION','docs/v2170-a-routing.md','tests/a217_route_contract.php','tests/a217_gate.cjs','tools/build-p2k-v2170-a.py','tools/a217_route_inventory.py','.github/workflows/p2k-v2170-a.yml'},changes
    version=(ROOT/'VERSION').read_bytes();assert version==(VERSION+'\n').encode()
    key=f'p2k-{VERSION}-{head[:12]}-{sha((head+"|2170-a").encode())[:16]}'
    payload,recovery=manifests.values()
    for p in payload:
        files['payload/'+p]=expected(files['payload/'+p],p,old['cache_key'],key,version)
    files[MANIFESTS[0]]=''.join(sha(files['payload/'+p])+'  ./'+p+'\n' for p in sorted(payload)).encode()
    meta={**old,'version':VERSION,'source_head':head,'cache_key':key,'build_id':old['build_id']+'-v2170-a-'+head[:12],
          'qualification_workflow':'p2k-v2170-a.yml','payload_manifest_sha256':sha(files[MANIFESTS[0]]),
          'accepted_public_builds':[{'version':'2.16.12','source_head':BASE}]+old['accepted_public_builds']}
    files['CANDIDATE_RELEASE.json']=(json.dumps(meta,indent=2)+'\n').encode()
    files['README.txt']+=b'\n'+(ROOT/'docs/v2170-a-routing.md').read_bytes()
    out=ROOT/'dist';out.mkdir(exist_ok=True)
    label='P2K_2.17.0_A_RC';archive=out/(label+'_'+head[:12]+'.zip')
    with zipfile.ZipFile(archive,'w',zipfile.ZIP_DEFLATED,compresslevel=9) as z:
        for p,data in sorted(files.items()):z.writestr(label+'/'+p,data)
    verify(source,archive)
    (out/'P2K_2170_A_SHA256SUMS.txt').write_text(sha(archive.read_bytes())+'  '+archive.name+'\n')
    print('PACKAGE',archive.name,'SHA256',sha(archive.read_bytes()),flush=True)
if __name__=='__main__':main()
