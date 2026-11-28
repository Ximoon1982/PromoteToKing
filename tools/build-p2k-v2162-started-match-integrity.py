#!/usr/bin/env python3
"""Minimal Release Control overlay for the confirmed installed 2.16.2 increment 5A."""
from pathlib import Path
from hashlib import sha256
import json,re,subprocess,zipfile
ROOT=Path(__file__).resolve().parents[1]
HEAD=subprocess.check_output(['git','rev-parse','HEAD'],cwd=ROOT,text=True).strip()
BASE='c9830533c52ef2ffec11138923a10ac5061b8f43'
PREVIOUS='02e4247723bf5ab73464854aaffb08b6d8369d68'
assert subprocess.check_output(['git','merge-base',BASE,HEAD],cwd=ROOT,text=True).strip()==BASE
sha=lambda b:sha256(b).hexdigest()
version='2.16.2'
out=ROOT/'dist'; out.mkdir(exist_ok=True)
directory=out/'P2K_2.16.2_Started_Match_Integrity_RC'
payload=directory/'payload'; payload.mkdir(parents=True,exist_ok=True)
previous=ROOT/'release-packages/v2.16.0/P2K_2.16.0_GAB_Verified_Alias_Games_RC.zip'
with zipfile.ZipFile(previous) as z:
    assert z.testzip() is None
    meta_path=next(n for n in z.namelist() if n.endswith('CANDIDATE_RELEASE.json'))
    prefix=meta_path[:-len('CANDIDATE_RELEASE.json')]
    m=json.loads(z.read(meta_path))
    assert m['source_head']==PREVIOUS and m['version']=='2.16.0'
    recovery=z.read(prefix+'RECOVERY_PLANE.sha256')
    for line in recovery.decode().splitlines():
        if not line.strip():continue
        digest,path=line.split(None,1);path=path.strip().removeprefix('./')
        data=z.read(prefix+'payload/'+path)
        assert sha(data)==digest and data==(ROOT/path).read_bytes(),path
        p=payload/path;p.parent.mkdir(parents=True,exist_ok=True);p.write_bytes(data)
    (directory/'RECOVERY_PLANE.sha256').write_bytes(recovery)
    ui=z.read(prefix+'payload/ui-v2.html')
# Reproduce the active increment-5A UI from the exact previous builder inputs.
# Keep all already-installed browser asset identities; only the RC build key changes.
old_key=m['cache_key'].encode()
new_key=('p2k-'+version+'-'+HEAD[:12]+'-'+sha((HEAD+'|started-match-integrity').encode())[:16]).encode()
assert old_key in ui
ui=ui.replace(old_key,new_key)
assert b'assets/js/site-config.js?v=p2k-2.15.10-traffic-activity-1' in ui
ui=ui.replace(b'assets/js/site-config.js?v=p2k-2.15.10-traffic-activity-1',b'assets/js/site-config.js?v=p2k-2.16.2-recruitment-2')
pattern=re.compile(rb'(assets/js/shared/api-(?:request-semantics|oauth-context|transport|request-coordinator|client)\.js)(?:\?v=[^"\'\s<>]*)?')
other=re.compile(rb'(assets/js/(?:site-config|shared/green-accelerator|pages/recruit-match-v2121-bootstrap)\.js)(?:\?v=[^"\'\s<>]*)?')
assert len({x.group(1) for x in pattern.finditer(ui)})==5
suffix=b'?v=2.16.2-oauth-inc5a-'+BASE[:12].encode()
ui=other.sub(lambda m:m.group(1)+suffix,pattern.sub(lambda m:m.group(1)+suffix,ui))
paths=['server/team-points-green/src/GreenRepository.php','server/team-points-green/src/GreenWorker.php','server/team-points-green/public/observe.php','VERSION','ui-v2.html']
for path in paths[:3]:
    p=payload/path;p.parent.mkdir(parents=True,exist_ok=True);p.write_bytes((ROOT/path).read_bytes())
(payload/'VERSION').write_text(version+'\n')
(payload/'ui-v2.html').write_bytes(ui)
manifest=''.join(sha((payload/path).read_bytes())+'  ./'+path+'\n' for path in sorted(paths))
(directory/'CANDIDATE_PAYLOAD.sha256').write_text(manifest)
meta={'schema_version':1,'version':version,'source_head':HEAD,'cache_key':new_key.decode(),'build_id':'p2k-v2162-started-match-integrity-'+HEAD[:12],'qualification_workflow':'p2k-v2162-started-match-integrity.yml','payload_manifest_sha256':sha(manifest.encode()),'accepted_public_builds':[{'version':version,'source_head':BASE}]}
(directory/'CANDIDATE_RELEASE.json').write_text(json.dumps(meta,indent=2)+'\n')
(directory/'README.txt').write_text('P2K 2.16.2 Started Match Integrity. Accepted installed build: 2.16.2-c9830533c52e only. Drain old acquisition processes, upload in Release Control, preview, explicitly promote. Protects verified started Daily matches from 404/410, malformed or regressive parent responses and partial completed-board responses. Retains retry obligations. No schema migration, historical deletion or direct data restoration. Previously purged rows can reacquire normally when their upstream detail is available. Existing OAuth and standalone assets are unchanged.\n')
archive=out/('P2K_2.16.2_Started_Match_Integrity_RC_'+HEAD[:12]+'.zip')
with zipfile.ZipFile(archive,'w',zipfile.ZIP_DEFLATED,compresslevel=9) as z:
    for f in sorted(directory.rglob('*')):
        if f.is_file():z.write(f,f.relative_to(directory))
with zipfile.ZipFile(archive) as z:
    assert z.testzip() is None
    for manifest_name in ['CANDIDATE_PAYLOAD.sha256','RECOVERY_PLANE.sha256']:
        for line in z.read(manifest_name).decode().splitlines():
            if not line.strip():continue
            digest,path=line.split(None,1)
            assert sha(z.read('payload/'+path.strip().removeprefix('./')))==digest
(out/'SHA256SUMS').write_text(sha(archive.read_bytes())+'  '+archive.name+'\n')
print(archive,archive.stat().st_size,sha(archive.read_bytes()))
