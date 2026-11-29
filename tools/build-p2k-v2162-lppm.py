#!/usr/bin/env python3
"""Increment 6B overlay on the verified started-match integrity release."""
from pathlib import Path
from hashlib import sha256
import json,re,subprocess,zipfile
ROOT=Path(__file__).resolve().parents[1]
HEAD=subprocess.check_output(['git','rev-parse','HEAD'],cwd=ROOT,text=True).strip()
BASE='43a03539d900e93e4b92cec887f3e4dfb5d59385'
ASSET_BASE='c9830533c52ef2ffec11138923a10ac5061b8f43'
PREVIOUS='02e4247723bf5ab73464854aaffb08b6d8369d68'
assert subprocess.check_output(['git','merge-base',BASE,HEAD],cwd=ROOT,text=True).strip()==BASE
sha=lambda b:sha256(b).hexdigest()
version='2.16.2'
out=ROOT/'dist'; out.mkdir(exist_ok=True)
directory=out/'P2K_2.16.2_LPPM_RC'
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
new_key=('p2k-'+version+'-'+HEAD[:12]+'-'+sha((HEAD+'|lppm').encode())[:16]).encode()
assert old_key in ui
ui=ui.replace(old_key,new_key)
assert b'assets/js/site-config.js?v=p2k-2.15.10-traffic-activity-1' in ui
ui=ui.replace(b'assets/js/site-config.js?v=p2k-2.15.10-traffic-activity-1',b'assets/js/site-config.js?v=p2k-2.16.2-recruitment-2')
pattern=re.compile(rb'(assets/js/shared/api-(?:request-semantics|oauth-context|transport|request-coordinator|client)\.js)(?:\?v=[^"\'\s<>]*)?')
other=re.compile(rb'(assets/js/(?:site-config|shared/green-accelerator|pages/recruit-match-v2121-bootstrap)\.js)(?:\?v=[^"\'\s<>]*)?')
assert len({x.group(1) for x in pattern.finditer(ui)})==5
suffix=b'?v=2.16.2-oauth-inc5a-'+ASSET_BASE[:12].encode()
ui=other.sub(lambda m:m.group(1)+suffix,pattern.sub(lambda m:m.group(1)+suffix,ui))
assert ui.count(b'assets/js/admin/admin-shell.js?v=p2k-2.15.11-mca-derived-safe-1')==1
ui=ui.replace(b'assets/js/admin/admin-shell.js?v=p2k-2.15.11-mca-derived-safe-1',b'assets/js/admin/admin-shell.js?v=p2k-2.16.2-lppm-'+HEAD[:12].encode())
paths=["OAuthPerformanceLab.html","assets/js/pages/oauth-performance-lab.js","assets/js/admin/admin-shell.js","server/team-points/public/lppm.php","assets/js/admin/lppm.js","assets/css/lppm.css","VERSION","ui-v2.html"]
for path in paths[:-2]:
    data=(ROOT/path).read_bytes()
    if path.endswith(('.htm','.html','.php')):
        data=other.sub(lambda m:m.group(1)+suffix,pattern.sub(lambda m:m.group(1)+suffix,data))
    p=payload/path;p.parent.mkdir(parents=True,exist_ok=True);p.write_bytes(data)
(payload/'VERSION').write_text(version+'\n')
(payload/'ui-v2.html').write_bytes(ui)
manifest=''.join(sha((payload/path).read_bytes())+'  ./'+path+'\n' for path in sorted(paths))
(directory/'CANDIDATE_PAYLOAD.sha256').write_text(manifest)
meta={'schema_version':1,'version':version,'source_head':HEAD,'cache_key':new_key.decode(),'build_id':'p2k-v2162-lppm-'+HEAD[:12],'qualification_workflow':'p2k-v2162-lppm.yml','payload_manifest_sha256':sha(manifest.encode()),'accepted_public_builds':[{'version':version,'source_head':BASE},{'version':version,'source_head':'67e50e101ff3ba19ad06a24984f220f8bb30bf7b'},{'version':version,'source_head':'07577109db0209967b28ec25c968b4a653f9541f'}]}
(directory/'CANDIDATE_RELEASE.json').write_text(json.dumps(meta,indent=2)+'\n')
(directory/'README.txt').write_text('P2K 2.16.2 LPPM seeded administration release. Upload, preview, promote. Accepts installed LPPM seed, 5B.3 or 6B. Corrects LPPM theme and embedded mobile natural-height scrolling. Includes cumulative Performance Lab revision 11, without changing production rate policy. Team administration card and authenticated detail, actual DMA six-month seed, conditional rank milestones and manual simulation. No widget changes, database writes, or scheduled acquisition. Do not use prior physical-root overlay.\n')
archive=out/('P2K_2.16.2_LPPM_RC_'+HEAD[:12]+'.zip')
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
