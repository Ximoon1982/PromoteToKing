#!/usr/bin/env python3
"""Increment 5B.2 overlay on the verified started-match integrity release."""
from pathlib import Path
from hashlib import sha256
import json,re,subprocess,zipfile
ROOT=Path(__file__).resolve().parents[1]
HEAD=subprocess.check_output(['git','rev-parse','HEAD'],cwd=ROOT,text=True).strip()
BASE='cee8763aca9698197ab9ee97cb5f849a358b0685'
PRIOR='d547e3c1749a0fde2b641c2163d3f0b54497c9e6'
ASSET_BASE='c9830533c52ef2ffec11138923a10ac5061b8f43'
PREVIOUS='02e4247723bf5ab73464854aaffb08b6d8369d68'
assert subprocess.check_output(['git','merge-base',BASE,HEAD],cwd=ROOT,text=True).strip()==BASE
sha=lambda b:sha256(b).hexdigest()
version='2.16.2'
out=ROOT/'dist'; out.mkdir(exist_ok=True)
directory=out/'P2K_2.16.2_OAuth_Inc5B2_RC'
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
new_key=('p2k-'+version+'-'+HEAD[:12]+'-'+sha((HEAD+'|oauth-inc5b2').encode())[:16]).encode()
assert old_key in ui
ui=ui.replace(old_key,new_key)
assert b'assets/js/site-config.js?v=p2k-2.15.10-traffic-activity-1' in ui
ui=ui.replace(b'assets/js/site-config.js?v=p2k-2.15.10-traffic-activity-1',b'assets/js/site-config.js?v=p2k-2.16.2-recruitment-2')
pattern=re.compile(rb'(assets/js/shared/api-(?:request-semantics|oauth-context|transport|request-coordinator|client)\.js)(?:\?v=[^"\'\s<>]*)?')
other=re.compile(rb'(assets/js/(?:site-config|shared/green-accelerator|pages/recruit-match-v2121-bootstrap)\.js)(?:\?v=[^"\'\s<>]*)?')
assert len({x.group(1) for x in pattern.finditer(ui)})==5
suffix=b'?v=2.16.2-oauth-inc5a-'+ASSET_BASE[:12].encode()
ui=other.sub(lambda m:m.group(1)+suffix,pattern.sub(lambda m:m.group(1)+suffix,ui))
paths=['assets/js/shared/upcoming-analysis-core.js','assets/js/pages/match-creation-analyzer.js','AnalyzeMatches.htm','MatchCreationAnalyzer.htm','assets/js/pages/challenge-list-assistant.js','assets/js/pages/find-match.js','ChallengeListAssistant.html','FindMatch.htm','VERSION','ui-v2.html']
for path in paths[:-2]:
    data=(ROOT/path).read_bytes()
    if path.endswith(('.htm','.html')):
        data=other.sub(lambda m:m.group(1)+suffix,pattern.sub(lambda m:m.group(1)+suffix,data))
    p=payload/path;p.parent.mkdir(parents=True,exist_ok=True);p.write_bytes(data)
(payload/'VERSION').write_text(version+'\n')
(payload/'ui-v2.html').write_bytes(ui)
manifest=''.join(sha((payload/path).read_bytes())+'  ./'+path+'\n' for path in sorted(paths))
(directory/'CANDIDATE_PAYLOAD.sha256').write_text(manifest)
meta={'schema_version':1,'version':version,'source_head':HEAD,'cache_key':new_key.decode(),'build_id':'p2k-v2162-oauth-inc5b2-'+HEAD[:12],'qualification_workflow':'p2k-v2162-oauth-inc5b2.yml','payload_manifest_sha256':sha(manifest.encode()),'accepted_public_builds':[{'version':version,'source_head':BASE},{'version':version,'source_head':PRIOR}]}
(directory/'CANDIDATE_RELEASE.json').write_text(json.dumps(meta,indent=2)+'\n')
(directory/'README.txt').write_text('P2K 2.16.2 OAuth Increment 5B.2, cumulative with 5B.1. Accepted installed builds: 2.16.2-cee8763aca96 or 2.16.2-d547e3c1749a. Challenge Assistant: cheap ALL filters before board acquisition, index-first recommendations, profile only for qualified clubs, pending history retained. Match Assistant: membership gate, overlapping independent startup reads, deduplicated detail references, pending resume, partial results do not replace successful dashboard cache. No server, standalone, database, rate policy or cron changes. Close browser analyses before Release Control preview and promotion.\n')
archive=out/('P2K_2.16.2_OAuth_Inc5B2_RC_'+HEAD[:12]+'.zip')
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
