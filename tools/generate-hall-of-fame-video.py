#!/usr/bin/env python3
"""Compact video export using the live Hall of Fame ranking DOM and canonical podium."""
import json, os, subprocess, tempfile, time
from pathlib import Path
from playwright.sync_api import sync_playwright
ROOT="https://www.promotetoking.org"
URL=ROOT+"/server/widgets/public/embed.php?widget=hall-of-fame&theme=dark"
API=ROOT+"/server/widgets/public/api.php?action=tournament-highlights&completed_page=1&page=1"
W,H=260,510
OUT=Path(os.environ.get("VWE_OUTPUT","dist/hall-of-fame.mp4"))
CSS="""
html{background:#262421}
#p2kwStatus,.p2kw-hof-tabs,#p2kwPlayerForm,.p2kw-hof-more,#p2kwFoot{display:none!important}
#p2kwContent{display:flex;flex-direction:column;overflow:hidden!important}
#p2kwContent>*{flex:0 0 auto}
.p2kw-widget-panel .p2kw-hof-subhead{min-height:16px;margin:6px 0 2px}
.p2kw-widget-panel .p2kw-hof-list .p2kw-entry{min-height:22px;padding:2px 0}
.p2kw-widget-panel .p2kw-player-link{cursor:default}
.p2kw-video-tournament{margin-top:7px;border-top:1px solid var(--border);padding-top:5px}
.p2kw-video-tournament h2{font-size:11px;color:var(--text);margin:0 0 3px;line-height:1.25}
.p2kw-video-tournament h3{font-size:11px;line-height:1.25;color:var(--gold);margin:0 0 4px;overflow-wrap:anywhere}
.p2kw-video-medal{display:flex;align-items:center;gap:6px;min-height:23px;border-top:1px solid var(--border);padding:3px 0}
.p2kw-video-medal .p2kw-medal-symbol{width:24px;font-size:18px;line-height:1.2}
.p2kw-video-names{flex:1;min-width:0;font:800 11.5px/14px Arial;overflow-wrap:normal}
.p2kw-video-name{white-space:nowrap;display:inline}
.p2kw-video-summary{font-size:10px;color:var(--muted);margin:4px 0}
"""
RENDER=r"""
(t)=>{
 const main=document.querySelector('#p2kwContent');
 const sel=main.querySelector('#p2kwHofPeriod');
 if(!sel||sel.value!=='all')throw Error('Expected all-time leaderboard');
 const label=document.createElement('span');label.className='p2kw-small';label.textContent='All time';sel.replaceWith(label);
 document.querySelectorAll('.p2kw-hof-list .p2kw-player-link').forEach(b=>{const s=document.createElement('span');s.className=b.className;s.textContent=b.textContent;b.replaceWith(s)});
 const section=document.createElement('section');section.className='p2kw-video-tournament';
 const heading=document.createElement('h2');heading.textContent='Latest tournament results';section.append(heading);main.append(section);
 const title=document.createElement('h3');title.textContent=t?.name||'No finished tournament';section.append(title);
 const groups=[];
 const fit=(box,names)=>{
    // Atomic username spans; permit breaks between names, not within a username.
    // First fit all names at readable sizes, then abbreviate only by whole names.
    const draw=(n,more)=>{
      box.replaceChildren();
      for(let i=0;i<n;i++){
        const span=document.createElement('span');span.className='p2kw-video-name';span.textContent=names[i]+(i<n-1||more?',':'');box.append(span);
        if(i<n-1||more)box.append(document.createTextNode(' '));
      }
      if(more){const span=document.createElement('span');span.className='p2kw-video-name';span.textContent='+'+more+' more';box.append(span)}
    };
    const fits=()=>box.scrollHeight<=28&&box.scrollWidth<=box.clientWidth;
    for(const size of [11.5,11,10.5,10]){
      box.style.fontSize=size+'px';draw(names.length,0);if(fits())return 0;
    }
    for(let n=names.length-1;n>=0;n--){draw(n,names.length-n);if(fits())return names.length-n}
    throw Error('Cannot fit medalists');
 };
 const drawGroups=(podium)=>{
    section.querySelectorAll('.p2kw-video-medal,.p2kw-video-summary').forEach(e=>e.remove());
    const results=[];
    for(const [metal,symbol] of [['gold','🥇'],['silver','🥈'],['bronze','🥉']]){
      const names=(Array.isArray(podium?.[metal])?podium[metal]:[]).map(x=>typeof x==='string'?x:String(x?.username||x?.name||'')).filter(x=>x.trim());
      if(!names.length)continue;
      const row=document.createElement('div');row.className='p2kw-video-medal';row.dataset.metal=metal;
      const medal=document.createElement('span');medal.className='p2kw-medal-symbol';medal.textContent=symbol;
      const box=document.createElement('div');box.className='p2kw-video-names';row.append(medal,box);section.append(row);
      const omitted=fit(box,names);results.push({metal,names,omitted,lines:Math.round(box.clientHeight/14),text:box.textContent});
    }
    if(!results.length){const p=document.createElement('p');p.className='p2kw-video-summary';p.textContent='No published medalists.';section.append(p)}
    return results;
 };
 window.vweDrawGroups=drawGroups;
 return drawGroups(t?.podium);
}
"""
def run():
    started=time.monotonic();OUT.parent.mkdir(parents=True,exist_ok=True)
    with sync_playwright() as pw:
        browser=pw.chromium.launch(args=["--no-sandbox"], **({"executable_path": os.environ["VWE_CHROMIUM_EXECUTABLE"]} if os.environ.get("VWE_CHROMIUM_EXECUTABLE") else {}))
        context=browser.new_context(viewport={"width":W,"height":H},device_scale_factor=2,color_scheme="dark",reduced_motion="reduce")
        page=context.new_page()
        page.route("**/traffic-analytics.js*",lambda route:route.abort())
        page.goto(URL,wait_until="domcontentloaded",timeout=60000)
        page.wait_for_function("""()=>document.querySelector('#p2kwStatus')?.textContent.trim()==='LIVE'&&document.querySelectorAll('.p2kw-hof-list').length===2""",timeout=60000)
        page.evaluate("document.fonts.ready")
        ranking=page.locator(".p2kw-hof-list").evaluate_all("""lists=>lists.map(e=>Array.from(e.querySelectorAll('.p2kw-entry')).map(row=>({rank:row.querySelector('.p2kw-leader-position').textContent,username:row.querySelector('.p2kw-player-link').textContent,points:row.querySelector('.p2kw-leader-score').textContent})))""")
        if len(ranking)!=2 or any(len(rows)!=5 for rows in ranking):raise RuntimeError("Expected five players in both published leaderboards")
        response=context.request.get(API,timeout=30000)
        if not response.ok:raise RuntimeError("Tournament highlights unavailable")
        data=response.json()
        if not data.get("ok"):raise RuntimeError("Invalid tournament highlights")
        tournament=data.get("completed")
        page.add_style_tag(content=CSS)
        medals=page.evaluate(RENDER,tournament)
        def layout():
            return page.locator("#p2kwContent").evaluate("""e=>({height:e.clientHeight,scroll:e.scrollHeight,last:e.lastElementChild.getBoundingClientRect().bottom,bottom:e.getBoundingClientRect().bottom})""")
        def check(l):
            if l["scroll"]>l["height"]+1 or l["last"]>l["bottom"]+1:raise RuntimeError("Clipped widget: "+str(l))
        actual=layout();check(actual)
        # Stress test: all three medal groups wrap onto two lines and overflow
        # groups omit complete usernames only. Restore actual data afterwards.
        test_names=["LongMedalistOne","LongMedalistTwo","LongMedalistThree","LongMedalistFour","LongMedalistFive","LongMedalistSix","LongMedalistSeven"]
        stress=page.evaluate("(n)=>window.vweDrawGroups({gold:n,silver:n,bronze:n})",test_names)
        assert len(stress)==3 and all(1<=x["lines"]<=2 and x["omitted"]>0 for x in stress),stress
        stress_layout=layout();check(stress_layout)
        medals=page.evaluate("(p)=>window.vweDrawGroups(p)",(tournament or {}).get("podium"))
        assert all(1<=x["lines"]<=2 for x in medals),medals
        # Fill some remaining vertical space with the existing leaderboard row
        # spacing, retaining a small bottom margin and never exceeding 29px.
        extra=max(0,layout()["bottom"]-layout()["last"]-4)
        height=min(29,22+int(extra/10))
        page.add_style_tag(content=f".p2kw-widget-panel .p2kw-hof-list .p2kw-entry{{min-height:{height}px}}")
        actual=layout();check(actual)
        assert page.locator("#p2kwContent button,#p2kwContent select,#p2kwContent form").count()==0 or page.locator("#p2kwContent button:visible,#p2kwContent select:visible,#p2kwContent form:visible").count()==0
        png=OUT.with_suffix(".png");page.screenshot(path=str(png),animations="disabled")
        browser.close()
    with tempfile.TemporaryDirectory() as tmp:
        target=Path(tmp)/"video.mp4"
        subprocess.run(["ffmpeg","-v","error","-y","-loop","1","-framerate","25","-i",str(png),"-t","2","-vf","scale=out_color_matrix=bt709:out_range=tv,format=yuv420p,setparams=range=limited:color_primaries=bt709:color_trc=bt709:colorspace=bt709","-colorspace","bt709","-color_primaries","bt709","-color_trc","bt709","-color_range","tv","-c:v","libx264","-preset","medium","-crf","18","-pix_fmt","yuv420p","-an","-movflags","+faststart",str(target)],check=True)
        info=json.loads(subprocess.check_output(["ffprobe","-v","error","-show_streams","-show_format","-of","json",str(target)]))
        streams=info["streams"];assert len(streams)==1 and streams[0]["codec_name"]=="h264" and (streams[0]["width"],streams[0]["height"])==(W*2,H*2)
        assert abs(float(info["format"]["duration"])-2)<.05 and target.stat().st_size<=2_000_000
        OUT.write_bytes(target.read_bytes())
    meta={"bytes":OUT.stat().st_size,"duration_seconds":2,"width":W*2,"height":H*2,"rankings":dict(zip(["daily","arena"],ranking)),"tournament":(tournament or {}).get("name"),"medals":medals,"layout":actual,"stress_layout":stress_layout,"stress_medals":stress,"generation_seconds":round(time.monotonic()-started,2),"theme":"dark","generated_at_utc":time.strftime("%Y-%m-%dT%H:%M:%SZ",time.gmtime())}
    OUT.with_suffix(".json").write_text(json.dumps(meta,indent=2,ensure_ascii=False)+"\n")
    print(json.dumps(meta,ensure_ascii=False),flush=True)
if __name__=="__main__":run()
