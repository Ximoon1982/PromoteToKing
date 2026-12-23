#!/usr/bin/env python3
"""Line-level routing inventory from the exact checkout; no runtime or private data."""
import csv,re,subprocess,sys
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
PATTERNS={
 'legacy-shell':r'ui-v2\.html',
 'legacy-assistant':r'FindMatch\.htm',
 'explicit-ui':r'(?:[?&]|&amp;)ui=v[1-4]|[\x22\x27]ui[\x22\x27]',
 'index-entry':r'(?:^|[\x22\x27/])index\.html',
 'browser-path-base':r'(?:window\.)?location\.(?:href|pathname)|document\.baseURI',
 'relative-resource':r'(?:src|href)=[\x22\x27](?:assets|server|config|api)/',
 'oauth-return':r'(?:safeReturn|withOAuthResult|returnPath|return_to|returnTo|OAuthSession::login|auth/callback)',
 'navigation-state':r'(?:pushState|replaceState|popstate|navigationFromURL|writeNavigationState)',
 'route-plane':r'(?:RewriteRule|p2k_(?:public|preview)_relative_path|isReleaseOwnedPath|P2KRC_PREVIEW)',
}
def relevant(p):
    parts=p.split('/')
    ext=Path(p).suffix.lower()
    if p=='.htaccess':return True
    if ext not in ('.js','.cjs','.mjs','.php','.html','.htm','.css','.json','.py'):return False
    if len(parts)==1:return ext in ('.html','.htm','.php','.json') and not p.startswith(('site-manifest_','OAUTH_POC','RELEASE_'))
    if parts[0] not in ('assets','server','api','config','auth','tools'):return False
    if parts[0]=='assets' and parts[1] not in ('js','css','admin','recap'):return False
    if any(x in parts for x in ('vendor','node_modules','archive','archives','backup','backups')):return False
    if '.local.' in p or '.env' in p:return False
    return True
paths=subprocess.check_output(['git','ls-files','-z'],cwd=ROOT).decode().split('\0')
out=Path(sys.argv[1]);out.parent.mkdir(parents=True,exist_ok=True)
counts={k:0 for k in PATTERNS};files=set()
with out.open('w',newline='') as f:
    w=csv.writer(f,delimiter='\t');w.writerow(('path','line','dependency','matched_token'))
    for p in sorted(p for p in paths if p and relevant(p)):
        for i,line in enumerate((ROOT/p).read_text(errors='replace').splitlines(),1):
            for name,pattern in PATTERNS.items():
                m=re.search(pattern,line,re.I)
                if m:
                    w.writerow((p,i,name,m.group(0)));counts[name]+=1;files.add(p)
print('Inventory:',len(files),'source files;',sum(counts.values()),'line/category matches')
for k,v in counts.items():print(k,v)
