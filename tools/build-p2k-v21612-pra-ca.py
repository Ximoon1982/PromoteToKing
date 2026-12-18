#!/usr/bin/env python3
"""Cumulative PRA-CA candidate from the installed, hash-verified PRA-DO installer."""
import hashlib
import json
import subprocess
import sys
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
BASE = '7dc5a47bd190da2a29efc0d6de2fde9333d2e7a8'
BASE_SHA = 'fb5189c935a628afc4653f2c88c2c7234a4481239400bbdd2790f5246f6e4cf0'
FILES = (
    'server/emailalerts/src/MemberReason.php', 'server/emailalerts/src/Simulation.php', 'server/emailalerts/src/MessageRenderer.php',
)

def sha(data): return hashlib.sha256(data).hexdigest()

def main():
    source=Path(sys.argv[1]); head=subprocess.check_output(['git','rev-parse','HEAD'],cwd=ROOT,text=True).strip()
    subprocess.check_call(['git','merge-base','--is-ancestor',BASE,head],cwd=ROOT)
    assert sha(source.read_bytes())==BASE_SHA
    with zipfile.ZipFile(source) as z:
        assert z.testzip() is None
        name,=[n for n in z.namelist() if n.endswith('/CANDIDATE_RELEASE.json')]
        prefix=name[:-len('CANDIDATE_RELEASE.json')]
        assert all(n.startswith(prefix) for n in z.namelist())
        files={n[len(prefix):]:z.read(n) for n in z.namelist() if not n.endswith('/')}
    old=json.loads(files['CANDIDATE_RELEASE.json'])
    assert old['version']=='2.16.12' and old['source_head']==BASE
    assert sha(files['CANDIDATE_PAYLOAD.sha256'])==old['payload_manifest_sha256']
    manifests={}
    for manifest in ('CANDIDATE_PAYLOAD.sha256','RECOVERY_PLANE.sha256'):
        paths=set()
        for line in files[manifest].decode().splitlines():
            if not line.strip(): continue
            digest,p=line.split(None,1);p=p.strip().removeprefix('./')
            assert sha(files['payload/'+p])==digest and p not in paths,p
            paths.add(p)
        manifests[manifest]=paths
    payload,recovery=manifests.values()
    assert len(recovery)==8 and not (set(FILES)&recovery)
    assert set(FILES)<=payload
    for p in FILES:
        files['payload/'+p]=(ROOT/p).read_bytes();payload.add(p)
    key=f'p2k-2.16.12-{head[:12]}-{sha((head+"|pra-ca").encode())[:16]}'
    for p in payload:
        if p.lower().endswith(('.html','.htm','.js')):
            files['payload/'+p]=files['payload/'+p].replace(old['cache_key'].encode(),key.encode())
    assert key.encode() in files['payload/ui-v2.html']
    for manifest,paths in manifests.items():
        files[manifest]=''.join(sha(files['payload/'+p])+'  ./'+p+'\n' for p in sorted(paths)).encode()
    meta={**old,'source_head':head,'cache_key':key,'build_id':'p2k-pra-g3-6-gao2-rcp1-pra-do-pra-ca-'+head[:12],
          'qualification_workflow':'p2k-v21612-pra-ca.yml','payload_manifest_sha256':sha(files['CANDIDATE_PAYLOAD.sha256']),
          'accepted_public_builds':[{'version':'2.16.12','source_head':BASE}]+old['accepted_public_builds']}
    files['CANDIDATE_RELEASE.json']=(json.dumps(meta,indent=2)+'\n').encode()
    files['README.txt']+=b'\n'+(ROOT/'docs/v21612-pra-ca.md').read_bytes()
    out=ROOT/'dist';out.mkdir(exist_ok=True)
    label='P2K_2.16.12_PRA_CA_RC'; archive=out/(label+'_'+head[:12]+'.zip')
    with zipfile.ZipFile(archive,'w',zipfile.ZIP_DEFLATED,compresslevel=9) as z:
        for p,data in sorted(files.items()):z.writestr(label+'/'+p,data)
    with zipfile.ZipFile(archive) as z:assert z.testzip() is None
    (out/'P2K_PRA_CA_SHA256SUMS.txt').write_text(sha(archive.read_bytes())+'  '+archive.name+'\n')
    print('PACKAGE',archive.name,'SHA256',sha(archive.read_bytes()),'payload',len(payload),'recovery',len(recovery),flush=True)

if __name__=='__main__':main()
