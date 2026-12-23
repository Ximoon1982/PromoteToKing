#!/usr/bin/env python3
"""Cumulative maintenance candidate from the hash-verified MS4 installer."""
import hashlib
import json
import re
import subprocess
import sys
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
BASE = '551282e5dec8da6048e9720cbc79efd013684c32'
BASE_SHA = 'fc6b6aeaaadd4ac49555dbe2edd949d5725dfda4dc9b20c8c6ecf76bf2ec2a4e'
FILES = ('ui-v2.html','api/guides/index.php','assets/css/guides.css','assets/js/dashboard/my-space.js','assets/guides/dashboard/01-dashboard.webp')+tuple('server/guides/src/'+g+'.php' for g in ('welcome','dashboard','concept','points-ranks','achievements','team-matches','arenas-tournaments','hall-profile','recruitment-alerts','match-assistant'))
ADDED_FILES = ('assets/guides/dashboard/04-live-points.webp',)
RECOVERY_FILES = ('.htaccess','PublicRouter.php','PreviewRouter.php')
SCRIPTS = ('api-cache','api-client','api-oauth-context','api-transport','api-request-coordinator','upcoming-analysis-core','match-history-ui','analyze-match','registration-forecast','match-creation-analyzer','match-creation-charts','find-match','dashboard-v2','dashboard-bootstrap','my-space','emailalerts-frame','member-preferences','preferences-panel','match-assistant')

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
    assert len(recovery)==8 and not (set(FILES+ADDED_FILES)&recovery)
    assert set(FILES)<=payload
    assert not (set(ADDED_FILES)&payload)
    assert 'assets/recap/index.html' in payload
    assert set(RECOVERY_FILES)<=recovery
    for p in RECOVERY_FILES: files['payload/'+p]=(ROOT/p).read_bytes()
    for p in FILES+ADDED_FILES:
        files['payload/'+p]=(ROOT/p).read_bytes();payload.add(p)
    key=f'p2k-2.16.12-{head[:12]}-{sha((head+"|ms5").encode())[:16]}'
    for p in payload:
        if p.lower().endswith(('.html','.htm','.js','.php')):
            data=files['payload/'+p].replace(old['cache_key'].encode(),key.encode())
            if p.lower().endswith(('.html','.htm','.php')):
                # Preserve the cumulative candidate's unrelated cache-busted dependencies.
                for name in SCRIPTS:
                    data=re.sub(rb'('+name.encode()+rb'\.js\?v=)[^\"\'\s<>]+',lambda m:m.group(1)+key.encode(),data)
                for name in ('dashboard-v2','emailalerts','guides'):
                    data=re.sub(rb'('+name.encode()+rb'\.css\?v=)[^"\'\s<>]+',lambda m:m.group(1)+key.encode(),data)
            files['payload/'+p]=data
    assert key.encode() in files['payload/ui-v2.html']
    assert files['payload/VERSION'].strip()==b'2.16.12'
    for name in ('dashboard-v2','dashboard-bootstrap','my-space','member-preferences','preferences-panel'):
        assert (name+'.js?v='+key).encode() in files['payload/ui-v2.html']
    assert ('member-preferences.js?v='+key).encode() in files['payload/FindMatch.htm']
    assert ('emailalerts-frame.js?v='+key).encode() in files['payload/api/emailalerts/index.php']
    assert ('guides.css?v='+key).encode() in files['payload/api/guides/index.php']
    for name in ('api-cache','api-request-coordinator','upcoming-analysis-core','api-transport'):
        assert (name+'.js?v='+key).encode() in files['payload/AnalyzeMatches.htm']
    for name in ('api-oauth-context','api-transport','api-request-coordinator','analyze-match'):
        assert (name+'.js?v='+key).encode() in files['payload/AnalyzeMatch.html']
    for manifest,paths in manifests.items():
        files[manifest]=''.join(sha(files['payload/'+p])+'  ./'+p+'\n' for p in sorted(paths)).encode()
    meta={**old,'source_head':head,'cache_key':key,'build_id':'p2k-pra-g3-6-gao2-rcp1-pra-do-pra-ca2-maf1-maint1-maf4-ms1-ms2-ms3-ms4-ms5-'+head[:12],
          'qualification_workflow':'p2k-v21612-ms5.yml','payload_manifest_sha256':sha(files['CANDIDATE_PAYLOAD.sha256']),
          'accepted_public_builds':[{'version':'2.16.12','source_head':h} for h in (BASE,)]+old['accepted_public_builds']}
    files['CANDIDATE_RELEASE.json']=(json.dumps(meta,indent=2)+'\n').encode()
    files['README.txt']+=b'\n'+(ROOT/'docs/v21612-ms5.md').read_bytes()
    out=ROOT/'dist';out.mkdir(exist_ok=True)
    label='P2K_2.16.12_MS5_RC'; archive=out/(label+'_'+head[:12]+'.zip')
    with zipfile.ZipFile(archive,'w',zipfile.ZIP_DEFLATED,compresslevel=9) as z:
        for p,data in sorted(files.items()):z.writestr(label+'/'+p,data)
    with zipfile.ZipFile(archive) as z:assert z.testzip() is None
    (out/'P2K_MS5_SHA256SUMS.txt').write_text(sha(archive.read_bytes())+'  '+archive.name+'\n')
    print('PACKAGE',archive.name,'SHA256',sha(archive.read_bytes()),'payload',len(payload),'recovery',len(recovery),flush=True)

if __name__=='__main__':main()
