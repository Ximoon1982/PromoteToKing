#!/usr/bin/env python3
"""Actual admin page, mock status response; no live data or mutations."""
import os,re
from pathlib import Path
from playwright.sync_api import sync_playwright
ROOT=Path(__file__).resolve().parents[1]
SCRIPT="/assets/js/admin/personal-recap.js"
CSS="/assets/css/personal-recap.css"
HTML="/assets/admin/personal-recap.html"
fixture={"generation_open":True,"status":{"total":3,"completed":3,"failed":0,"remaining":0,"published":True},"views":{"long-member-name-with-many-characters": {"views":52,"owner":12,"other_authenticated":8,"anonymous":26,"historical_signed_in":6,"first":"2026-12-13T10:20:00+00:00","last":"2026-12-13T16:22:30+00:00"},"another": {"views":12,"owner":4,"other_authenticated":3,"anonymous":5,"historical_signed_in":0,"first":"2026-12-12T10:20:00+00:00","last":"2026-12-13T12:22:30+00:00"}}}
import json
with sync_playwright() as pw:
    with pw.chromium.launch(args=["--no-sandbox"],**({"executable_path":os.environ["VWE_CHROMIUM_EXECUTABLE"]} if os.environ.get("VWE_CHROMIUM_EXECUTABLE") else {})) as browser:
        for width,theme in [(320,"light"),(360,"dark"),(390,"light"),(600,"dark"),(1024,"light")]:
            page=browser.new_page(viewport={"width":width,"height":800},color_scheme=theme)
            html=(ROOT/HTML[1:]).read_text()
            html=re.sub(r'<script\b[^>]*>.*?</script>','',html,flags=re.S|re.I)
            html=re.sub(r'<link\b[^>]*>','',html,flags=re.I)
            html=html.replace('</head>','<style>'+(ROOT/CSS[1:]).read_text()+'</style></head>')
            page.route("**/*",lambda r:r.abort())
            page.set_content(html)
            page.evaluate("data=>{window.P2K_TEAM_POINTS_CLIENT={endpointRequest:async()=>data}}",fixture)
            page.add_script_tag(content=(ROOT/SCRIPT[1:]).read_text())
            page.locator("#visits tr").first.wait_for()
            assert page.locator("#visits tr").count()==2
            row=page.locator("#visits tr").first
            assert row.locator("td").all_text_contents()==["long-member-name-with-many-characters","52","12","8","26","6","2026-12-13T10:20:00+00:00","2026-12-13T16:22:30+00:00"]
            result=page.evaluate("""()=>{
                const t=document.querySelector('#tracking .pyr-scroll'),r=document.querySelector('#visits tr'),c=[...r.cells];
                const bounds=e=>e.getBoundingClientRect();
                return {overflow:t.scrollWidth-t.clientWidth,display:getComputedStyle(r).display,
                    font:parseFloat(getComputedStyle(c[2]).fontSize),
                    label:getComputedStyle(c[2],'::before').content,
                    sameRow:Math.abs(bounds(c[2]).top-bounds(c[3]).top)<1,
                    datesFull:bounds(c[6]).width>bounds(c[2]).width*1.5,
                    clipped:c.some(e=>e.scrollWidth>e.clientWidth+1),
                    pageOverflow:document.documentElement.scrollWidth-document.documentElement.clientWidth};
            }""")
            if width<=820:
                assert result["overflow"]<=1 and result["pageOverflow"]<=1 and not result["clipped"],(width,result)
                assert result["display"]=="grid" and result["font"]>=16 and result["sameRow"] and result["datesFull"],(width,result)
                assert result["label"]=='"Owner (signed in)"',(width,result)
            else:assert result["display"]=="table-row",(width,result)
            print("PASS responsive analytics",width,theme,result,flush=True)
            page.close()
