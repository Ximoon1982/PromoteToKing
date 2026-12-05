from pathlib import Path
import re
page="/assets/admin/video-widget-engine.html"
rules=[l.split()[2] for l in Path(".htaccess").read_text().splitlines() if l.strip().startswith("RewriteCond %{REQUEST_URI} ^/(?:$|")]
assert len(rules)==2
assert all(re.search(rule,page,re.I) for rule in rules)
assert all(re.search(rule,"/server/widgets/public/video-queue.php",re.I) for rule in rules)
html=Path(page.lstrip("/")).read_text()
assert all(x.startswith("/") for x in re.findall(r'(?:src|href)="([^"]+)"',html))
assert 'const endpoint="/server/widgets/public/video-queue.php"' in Path("assets/js/admin/vwe-admin.js").read_text()
for url in re.findall(r'(?:src|href)="([^"]+)"',html):
    assert Path(url.split("?")[0].lstrip("/")).is_file(),url
print("PASS: existing preview/public rewrite surface, nested page assets and API path")
