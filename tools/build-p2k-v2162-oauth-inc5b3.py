#!/usr/bin/env python3
"""Increment 5B.3 overlay on the verified started-match integrity release."""
from pathlib import Path
from hashlib import sha256
import json,re,subprocess,zipfile
ROOT=Path(__file__).resolve().parents[1]
HEAD=subprocess.check_output(['git','rev-parse','HEAD'],cwd=ROOT,text=True).strip()
BASE='43d5c6466b1b725aa95630f51af2072395f7ef58'
ASSET_BASE='c9830533c52ef2ffec11138923a10ac5061b8f43'
PREVIOUS='02e4247723bf5ab73464854aaffb08b6d8369d68'
assert subprocess.check_output(['git','merge-base',BASE,HEAD],cwd=ROOT,text=True).strip()==BASE
sha=lambda b:sha256(b).hexdigest()
version='2.16.2'
out=ROOT/'dist'; out.mkdir(exist_ok=True)
directory=out/'P2K_2.16.2_OAuth_Inc5B3_RC'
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
new_key=('p2k-'+version+'-'+HEAD[:12]+'-'+sha((HEAD+'|oauth-inc5b3').encode())[:16]).encode()
assert old_key in ui
ui=ui.replace(old_key,new_key)
assert b'assets/js/site-config.js?v=p2k-2.15.10-traffic-activity-1' in ui
ui=ui.replace(b'assets/js/site-config.js?v=p2k-2.15.10-traffic-activity-1',b'assets/js/site-config.js?v=p2k-2.16.2-recruitment-2')
pattern=re.compile(rb'(assets/js/shared/api-(?:request-semantics|oauth-context|transport|request-coordinator|client)\.js)(?:\?v=[^"\'\s<>]*)?')
other=re.compile(rb'(assets/js/(?:site-config|shared/green-accelerator|pages/recruit-match-v2121-bootstrap)\.js)(?:\?v=[^"\'\s<>]*)?')
assert len({x.group(1) for x in pattern.finditer(ui)})==5
suffix=b'?v=2.16.2-oauth-inc5a-'+ASSET_BASE[:12].encode()
ui=other.sub(lambda m:m.group(1)+suffix,pattern.sub(lambda m:m.group(1)+suffix,ui))
paths=["assets/js/pages/analyze-match.js","assets/js/shared/match-history-ui.js","assets/js/shared/upcoming-analysis-core.js","AnalyzeMatch.html","AnalyzeMatches.htm","server/team-points/public/detailed-match-analysis.php","TGP/MatchAnalyzer/assets/analyze-match.js","TGP/MatchAnalyzer/assets/match-history-ui.js","TGP/MatchAnalyzer/template.html","VERSION","ui-v2.html"]
for path in paths[:-2]:
    data=(ROOT/path).read_bytes()
    if path.endswith(('.htm','.html','.php')):
        data=other.sub(lambda m:m.group(1)+suffix,pattern.sub(lambda m:m.group(1)+suffix,data))
    p=payload/path;p.parent.mkdir(parents=True,exist_ok=True);p.write_bytes(data)
(payload/'VERSION').write_text(version+'\n')
(payload/'ui-v2.html').write_bytes(ui)
manifest=''.join(sha((payload/path).read_bytes())+'  ./'+path+'\n' for path in sorted(paths))
(directory/'CANDIDATE_PAYLOAD.sha256').write_text(manifest)
meta={'schema_version':1,'version':version,'source_head':HEAD,'cache_key':new_key.decode(),'build_id':'p2k-v2162-oauth-inc5b3-'+HEAD[:12],'qualification_workflow':'p2k-v2162-oauth-inc5b3.yml','payload_manifest_sha256':sha(manifest.encode()),'accepted_public_builds':[{'version':version,'source_head':BASE}]}
(directory/'CANDIDATE_RELEASE.json').write_text(json.dumps(meta,indent=2)+'\n')
(directory/'README.txt').write_text('P2K 2.16.2 OAuth Increment 5B.3. Accepted installed build: 2.16.2-43d5c6466b1b only. Upload, preview, promote. Reuses fresh primary match response for tracked history, skips live acquisition when no archive exists, avoids repeating archive reads on perspective change, and coalesces optional logo requests. Does not change authorization, match scoring, tracking writes or rate policy. TGP analyzer served by slots; install companion Team France physical-root update after promotion. Close browser analyses before promotion.\n')
archive=out/('P2K_2.16.2_OAuth_Inc5B3_RC_'+HEAD[:12]+'.zip')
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
standalone=out/('P2K_2.16.2_OAuth_Standalone_Inc5B3_'+HEAD[:12]+'.zip')
standalone_paths=['TeamFrance/MatchAnalyzer/template.html','TeamFrance/MatchAnalyzer/assets/analyze-match.js','TeamFrance/MatchAnalyzer/assets/match-history-ui.js']
def stamp_shared(content):
    return other.sub(lambda m:m.group(1)+suffix,pattern.sub(lambda m:m.group(1)+suffix,content))
with zipfile.ZipFile(standalone,'w',zipfile.ZIP_DEFLATED,compresslevel=9) as z:
    checks=[]; baselines=[]
    for path in sorted(standalone_paths):
        data=(ROOT/path).read_bytes()
        old=subprocess.check_output(['git','show',BASE+':'+path],cwd=ROOT)
        accepted={sha(old)}
        if path.endswith('template.html'):
            accepted.add(sha(stamp_shared(old)))
            data=stamp_shared(data)
        z.writestr('payload/'+path,data)
        checks.append(sha(data)+'  payload/'+path+'\n')
        baselines.append(':'.join(sorted(accepted))+'  '+path+'\n')
    z.writestr('STANDALONE_PAYLOAD.sha256',''.join(checks))
    z.writestr('STANDALONE_BASELINE.sha256',''.join(baselines))
    z.writestr('STANDALONE_RELEASE.txt',HEAD+'\n')
    z.write(ROOT/'tools/install-p2k-v2162-oauth-standalone-inc5b3.sh','install-standalone-increment5b3.sh')
    z.writestr('README.txt','First promote the exact matching core release. Close Team France Match Analyzer, extract the ZIP, run bash install-standalone-increment5b3.sh. Verifies existing files, backs them up and rolls back on installation failure. No data or authentication changes.\n')
with zipfile.ZipFile(standalone) as z:
    assert z.testzip() is None
    for line in z.read('STANDALONE_PAYLOAD.sha256').decode().splitlines():
        digest,path=line.split(None,1); assert sha(z.read(path))==digest
(out/'SHA256SUMS').write_text(''.join(sha(f.read_bytes())+'  '+f.name+'\n' for f in [archive,standalone]))
print(archive,archive.stat().st_size,sha(archive.read_bytes()))
print(standalone,standalone.stat().st_size,sha(standalone.read_bytes()))
