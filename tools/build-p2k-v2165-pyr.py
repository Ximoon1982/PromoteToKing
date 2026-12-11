#!/usr/bin/env python3
"""Build a guarded PYR and RFRI revision 2 Release Control overlay; never deploy."""
import hashlib,json,re,subprocess,zipfile
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
def git(*args):return subprocess.check_output(["git",*args],cwd=ROOT,text=True).strip()
def sha(b):return hashlib.sha256(b).hexdigest()
def get(path):return subprocess.check_output(["curl","--fail","--silent","--show-error","--max-time","40","-A","Mozilla/5.0","https://www.promotetoking.org/"+path])
head=git("rev-parse","HEAD")
base="9c82d5bf2dad0142e67805adb312bc551d302bf0"
assert subprocess.run(["git","merge-base","--is-ancestor",base,head],cwd=ROOT).returncode==0
live=get("ui-v2.html")
m=re.search(rb'p2k-(2\.16\.[45])-([0-9a-f]{12})-([0-9a-f]{16})',live)
if not m:raise SystemExit("Expected installed stamped 2.16.4 or RFRI 2.16.5 build.")
liveversion=m.group(1).decode()
livehead=git("rev-parse",m.group(2).decode()+"^{commit}")
prior="6b70c3fc896d50b386585e722a7b4a81cc073049"
pyr1="84d9bdbaadec1beee89f53b721e40b826877a3b4"
pyr2="ce04b5de5978e3ecefa3b91ba382100ef5f227dd"
pyr3="5aa5749a65b9f92a70b550223f9896c51c514729"
pyr4="96aec241cc1e8883d0676c700e6b6d3a3e177df4"
auth1="eeed5a22662379bed90dcb8d5fe3ad4414e330e2"
pyr5="63b2ca40ebd4776fa531df610ca339de16be53ad"
pyr6="e2b8e8cdcfe0982dffb55ce59b1f50e9c4f34511"
pyr7="7c92c93dc4ef364db480b6305c1667f794451482"
pyr8="7aff564faa417f4e4d2654e9860f2648cf1ad8a8"
if livehead not in {base,prior,pyr1,pyr2,pyr3,pyr4,auth1,pyr5,pyr6,pyr7,pyr8}:raise SystemExit("Unexpected live build; refusing unsafe overlay.")
# Preserve production HTML and all unrelated source versions. Validate modified
# JS/CSS against the exact audited main baseline before overlaying the new files.
existing=["assets/js/pages/analyze-match.js","assets/js/pages/match-creation-analyzer.js","assets/js/pages/match-creation-charts.js","assets/css/match-creation-analyzer.css","assets/js/admin/admin-shell.js","assets/js/admin/tool-registry.js"]
for p in existing:
    baseline=subprocess.check_output(["git","show",livehead+":"+p],cwd=ROOT)
    if get(p+"?v="+livehead)!=baseline:raise SystemExit("Installed source differs from audited baseline: "+p)
key=f"p2k-2.16.5-{head[:12]}-{sha((head+'|pyr9-auth1-rfri2').encode())[:16]}"
live=live.replace(m.group(0),key.encode())
for path in [b"assets/js/admin/admin-shell.js",b"assets/js/admin/tool-registry.js"]:
    live,n=re.subn(re.escape(path)+rb'(?:\?v=[^"\s<>]*)?',lambda _:path+b'?v='+key.encode(),live);assert n==1,path
# Patch only the exact existing script/style references in the live HTML.
patched={}
for p,page in [("AnalyzeMatch.html","analyze-match"),("MatchCreationAnalyzer.htm","match-creation-analyzer")]:
    html=get(p+"?v="+livehead)
    for dependency in [b"match-lineup-model",b"registration-forecast"]:
        html=re.sub(rb'<script src="assets/js/shared/'+dependency+rb'\.js(?:\?v=[^"]*)?"></script>',b'',html)
    pattern=rb'<script src="assets/js/pages/'+page.encode()+rb'\.js(?:\?v=[^"]*)?"></script>'
    insertion=b'<script src="assets/js/shared/match-lineup-model.js?v='+key.encode()+b'"></script>'
    if page!="analyze-match":insertion+=b'<script src="assets/js/shared/registration-forecast.js?v='+key.encode()+b'"></script>'
    insertion+=b'<script src="assets/js/pages/'+page.encode()+b'.js?v='+key.encode()+b'"></script>'
    html,n=re.subn(pattern,lambda _:insertion,html);assert n==1,p
    if page!="analyze-match":
        for path in [b"assets/js/pages/match-creation-charts.js",b"assets/css/match-creation-analyzer.css"]:
            html,n=re.subn(re.escape(path)+rb'(?:\?v=[^"]*)?',lambda _:path+b'?v='+key.encode(),html);assert n==1,path
    patched[p]=html
paths=["VERSION","ui-v2.html",*patched,*existing,"assets/js/shared/match-lineup-model.js","assets/js/shared/registration-forecast.js","server/team-points/src/PersonalRecap/Metrics.php","server/team-points/src/PersonalRecap/Comparison.php","server/team-points/src/PersonalRecap/Reference.php","server/team-points/src/PersonalRecap/Store.php","server/team-points/public/personal-recap.php","assets/recap/index.html","assets/recap/p2k-watermark.webp","assets/css/personal-recap-story.css","assets/css/personal-recap.css","assets/js/pages/personal-recap.js","assets/admin/personal-recap.html","assets/js/admin/personal-recap.js"]
out=ROOT/"dist";directory=out/"P2K_2.16.5_PYR9_AUTH1_RFRI2_RC";payload=directory/"payload";payload.mkdir(parents=True,exist_ok=True)
def write(path,data):
    target=payload/path;target.parent.mkdir(parents=True,exist_ok=True);target.write_bytes(data)
for p in paths:write(p,b"2.16.5\n" if p=="VERSION" else live if p=="ui-v2.html" else patched[p] if p in patched else (ROOT/p).read_bytes())
previous=ROOT/"release-packages/v2.16.0/P2K_2.16.0_GAB_Verified_Alias_Games_RC.zip"
with zipfile.ZipFile(previous) as z:
    assert z.testzip() is None
    name=next(n for n in z.namelist() if n.endswith("RECOVERY_PLANE.sha256"));prefix=name[:-len("RECOVERY_PLANE.sha256")];manifest=z.read(name)
    for line in manifest.decode().splitlines():
        if not line.strip():continue
        digest,path=line.split(None,1);path=path.strip().removeprefix("./");data=z.read(prefix+"payload/"+path)
        assert sha(data)==digest and (ROOT/path).read_bytes()==data,"Recovery plane differs: "+path
        write(path,data)
    (directory/"RECOVERY_PLANE.sha256").write_bytes(manifest)
manifest="".join(sha((payload/p).read_bytes())+"  ./"+p+"\n" for p in sorted(paths))
(directory/"CANDIDATE_PAYLOAD.sha256").write_text(manifest)
meta={"schema_version":1,"version":"2.16.5","source_head":head,"cache_key":key,"build_id":"p2k-pyr9-auth1-rfri2-"+head[:12],"qualification_workflow":"p2k-v2165-pyr.yml","payload_manifest_sha256":sha(manifest.encode()),"accepted_public_builds":[{"version":liveversion,"source_head":livehead}]}
(directory/"CANDIDATE_RELEASE.json").write_text(json.dumps(meta,indent=2)+"\n")
(directory/"README.txt").write_text((ROOT/"docs/v2165-pyr.md").read_text())
archive=out/(directory.name+"_"+head[:12]+".zip")
with zipfile.ZipFile(archive,"w",zipfile.ZIP_DEFLATED,compresslevel=9) as z:
    for f in sorted(directory.rglob("*")):
        if f.is_file():z.write(f,Path(directory.name)/f.relative_to(directory))
with zipfile.ZipFile(archive) as z:
    assert z.testzip() is None
    roots={n.split('/')[0] for n in z.namelist()}
    assert roots=={directory.name} and directory.name+'/CANDIDATE_RELEASE.json' in z.namelist()
    assert sum(n.endswith('/CANDIDATE_RELEASE.json') for n in z.namelist())==1
route_helper=out/"install-pyr4-short-url.php"
route_helper.write_bytes((ROOT/"tools/install-pyr4-short-url.php").read_bytes())
(out/"SHA256SUMS").write_text(sha(archive.read_bytes())+"  "+archive.name+"\n"+sha(route_helper.read_bytes())+"  "+route_helper.name+"\n")
print(archive)
