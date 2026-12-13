#!/usr/bin/env python3
"""Standalone video renderer using the cache-only public snapshot contract."""
import argparse, html, importlib.util, io, json, os, re, subprocess, tempfile, time
from pathlib import Path
from datetime import datetime, timezone
from urllib.parse import urlsplit
from PIL import Image
from playwright.sync_api import sync_playwright

ROOT=Path(__file__).resolve().parents[1]
BASE="https://www.promotetoking.org"
CLUBS={"team-france-events":("TeamFrance","team-france",True),"tgp-events":("TGP","the-golden-phoenix",False)}
IDS=[*CLUBS,"team-france-leaderboards"]
spec=importlib.util.spec_from_file_location("anim",ROOT/"tools/generate-club-progress-video.py")
anim=importlib.util.module_from_spec(spec);spec.loader.exec_module(anim)
spec=importlib.util.spec_from_file_location("sources",ROOT/"tools/vwe-sources.py")
sources=importlib.util.module_from_spec(spec);spec.loader.exec_module(sources)

def require(condition,message):
    if not condition:raise ValueError(message)
def escape(x):return html.escape(str(x),quote=True)
def source(context,path):
    r=context.request.get(BASE+path,timeout=60000,max_redirects=0)
    require(r.ok,"Source HTTP "+str(r.status)+" "+path)
    data=r.json()
    require(isinstance(data,dict) and data.get("ok") is True,"Unqualified source "+path)
    return data

CSS="""
html,body{background:#191714!important;width:260px;margin:0;padding:0;color:#eee8df;font-family:Arial,sans-serif}
html.fr,html.fr body{background:#141c2b!important;color:#eef4ff}
body{padding:5px!important;box-sizing:border-box}
.widget-shell,.tgp-grid{width:250px!important;max-width:100%}
.widget-shell{gap:7px}
.video-header{text-align:center;font-size:15px;font-weight:800;padding:7px 2px;color:#e9c678;border-top:3px solid #c59c48}
.fr .video-header{color:#eef4ff;border-image:linear-gradient(90deg,#2454a2 0 33.333%,#fff 33.333% 66.667%,#df3f53 66.667%) 1}
.fr .tgp-card{background:#202d43;border-color:#455d82}
.fr .tgp-visual{background:#182438}
.fr .tgp-info{color:#eef4ff}
.fr .tgp-badge:not(.friendly):not(.registration):not(.ongoing){color:#7fb1ff}
.fr .tgp-priority,.fr .league-48h .tgp-badge:not(.friendly){color:#ef8d9d}
.fr .league-48h{border-color:#ef8d9d}
.tgp-card{cursor:default}
.tgp-visual{height:82px!important}
.tgp-info{min-height:44px;padding:4px 2px!important}
.tgp-line{gap:3px}
.tgp-primary,.tgp-secondary,.arena-meta-line,.arena-start-line{font-size:10px!important}
.tgp-start,.tgp-need,.tgp-time,.tgp-rating{overflow:visible!important;text-overflow:clip!important}
.tgp-badge,.tgp-priority{font-size:9px;padding:3px 4px}
.tgp-card:has(.tgp-priority) .tgp-badge{max-width:calc(100% - 51px)}
.tgp-card .tgp-line{white-space:normal;flex-wrap:wrap}
.video-date{display:block;text-align:center;font-size:10px;font-weight:800;line-height:1.2}
.video-footer{text-align:center;color:#c0ac95;font-size:10px;padding:4px 0}
.fr .video-footer{color:#b7c9e4}
.video-empty{text-align:center;padding:12px 5px;font-size:12px}
[hidden]{display:none!important}
"""
BOARD_CSS="""
.widget main{gap:7px}
.widget .panel{padding:7px;gap:4px;background:#202d43}
.widget .rank-row{min-height:32px;padding:3px 0;grid-template-columns:19px 24px minmax(0,1fr) auto;gap:5px}
.widget .avatar{width:24px;height:24px}
.widget .rank-row .name{font-size:11.5px;line-height:1.15;overflow-wrap:anywhere}
.widget .rank-row .points{font-size:14px;white-space:nowrap}
.widget .event-count{font-size:10px}
.season{text-align:center;color:#7fb1ff;font-size:12px;font-weight:600;overflow-wrap:anywhere}
"""

def shell(fr,inner,styles):
    title="Team France" if fr else "The Golden Phoenix"
    return '<!doctype html><html class="'+("fr" if fr else "")+'"><head><meta charset="utf-8"><style>'+styles+'</style></head><body><header class="video-header">'+title+'</header>'+inner+'</body></html>'

def fixture_events(slug):
    now=int(time.time())
    def match(i,live=False):
        return {"matchId":str(i),"startTime":now+7200+i*60,"status":"registered","name":"Fixture","category":"league" if i%2 else "friendly","leagueAcronyms":["1WL"] if i%2 else [],"opponentName":"Fixture opponent "+str(i),"opponentLogo":"","urgent":i%2==1,"time_control":"5+3" if live else "1/259200","settings":{"min_rating":0,"max_rating":1800,"min_team_players":2},"ourTeam":{"players":[{"rating":1500}]},"opponentTeam":{"players":[{"rating":1500},{"rating":1400}]}}
    return {"ok":True,"videoSourceVersion":1,"selectionRevision":1,"teamSlug":slug,"layout":{"arenaRows":2,"liveRows":2,"dailyRows":3},"cards":[match(i) for i in range(1,7)],"liveCards":[match(i,True) for i in range(11,15)],"arenas":[{"active":True,"name":"Fixture arena","link":"https://www.chess.com/tournament/live/arena/fixture"+str(i),"startAt":datetime.fromtimestamp(now+1800+i*3600,timezone.utc).isoformat(),"durationMinutes":60,"duration":"60 min","timeControl":"5+0"} for i in range(4)]}

def event_snapshot(context,widget,fixture,now):
    folder,slug,fr=CLUBS[widget]
    data=fixture_events(slug) if fixture else source(context,"/"+folder+"/Widget/api.php?action=video-source")
    project,phase,boundary=sources.standalone_event_projection(data,slug,now)
    require(type(data.get("selectionRevision")) is int and data["selectionRevision"]>=0,"Missing snapshot revision")
    return data,sources.digest(project)

def event_page(page,context,widget,fixture):
    folder,slug,fr=CLUBS[widget]
    now=time.time()
    data,projection_sha=event_snapshot(context,widget,fixture,now)
    for key in ("cards","liveCards","arenas"):
        require(isinstance(data.get(key),list),"Missing "+key)
    require(isinstance(data.get("layout"),dict),"Missing layout")
    ended={"in_progress","finished","completed","started","in progress","cancelled","canceled"}
    for kind in ("cards","liveCards"):
        selected=[]
        for m in data[kind]:
            require(isinstance(m,dict) and m.get("matchId") and m.get("opponentName") and m.get("category") in ("league","friendly") and m.get("time_control"),"Incomplete selected "+kind+" card")
            if str(m.get("status","")).lower() in ended:continue
            if m.get("startTime") and float(m["startTime"])<=now:continue
            require(m.get("startTime") and float(m["startTime"])>0,"Unknown start in selected "+kind)
            if kind=="cards":
                require(isinstance(m.get("settings"),dict) and all(isinstance(m.get(t),dict) and isinstance(m[t].get("players"),list) for t in ("ourTeam","opponentTeam")),"Incomplete Daily roster")
            selected.append(m)
        data[kind]=selected
    labels=["Arènes multiclubs","Matchs en direct","Matchs en différé"] if fr else ["Multi-club arenas","Live matches","Daily matches"]
    inner='<main class="widget-shell">'
    for sid,gid,label in zip(("arenaSection","liveSection","dailySection"),("arenaShowcase","liveShowcase","tgpGrid"),labels):
        inner+='<section id="'+sid+'" class="widget-section"><header class="widget-section-head"><div class="widget-section-title">'+label+'</div></header><div id="'+gid+'" class="tgp-grid"></div></section>'
    inner+='</main><div class="video-footer">'+("Heure de métropole" if fr else "All times UTC")+'</div>'
    styles=(ROOT/folder/"Widget/assets/widget.css").read_text()
    if fr:styles+=(ROOT/"TeamFrance/assets/widget-theme.css").read_text()
    page.set_content(shell(fr,inner,styles+CSS))
    # Reuse actual club card and recruitment functions; no live JS polling.
    js=(ROOT/folder/"Widget/assets/widget.js").read_text()
    old="void load();window.setInterval(load,60000);window.setInterval(()=>{tickArenaClock();tickLiveClock()},1000);"
    require(js.count(old)==1,"Widget source contract changed")
    js=js.replace(old,"window.vweRender=(p)=>{applyLayout(p.layout);grid.innerHTML=p.cards.slice(0,dailyRows*2).map(card).join('');renderArenas(p.arenas);renderLive(p.liveCards)};")
    # Fix null recruitment before numeric coercion, in rendering copy only.
    js=js.replace("Number.isFinite(Number(rec?.count))?Number(rec.count):null","rec?.count!=null&&Number.isFinite(Number(rec.count))?Number(rec.count):null")
    # The browser is frozen to UTC/Paris; replace explicit legacy zones.
    js=js.replace('Europe/Luxembourg','Europe/Paris' if fr else 'UTC')
    js=js.replace('timeZone:"UTC"','timeZone:"Europe/Paris"' if fr else 'timeZone:"UTC"')
    # Browser routes below prevent original media from loading until verified.
    page.evaluate("(t)=>{Date.now=()=>t}",int(now*1000))
    page.add_script_tag(content=js)
    page.evaluate("(p)=>window.vweRender(p)",data)
    result=page.evaluate("""({data,fr})=>{
      const zone=fr?'Europe/Paris':'UTC',locale=fr?'fr-FR':'en-GB';
      const day=t=>new Intl.DateTimeFormat(locale,{timeZone:zone,day:'numeric',month:'short'}).format(new Date(t));
      const clock=t=>new Intl.DateTimeFormat('en-GB',{timeZone:zone,hour:'2-digit',minute:'2-digit',hourCycle:'h23'}).format(new Date(t)).replace(':',fr?'h':':');
      const date=t=>day(t)+' · '+clock(t);
      const replace=(e,s)=>{if(e)e.textContent=s};
      const makeDate=(card,s)=>{const d=document.createElement('div');d.className='video-date';d.textContent=s;card.querySelector('.tgp-info').prepend(d)};
      document.querySelectorAll('#tgpGrid .tgp-card').forEach((card,i)=>{
        const m=data.cards[i];const t=Number(m.startTime)*1000;
        makeDate(card,date(t));card.querySelector('.tgp-start')?.remove();
        card.querySelector('.tgp-primary .tgp-separator')?.remove();
      });
      document.querySelectorAll('.live-card').forEach(card=>{
        const t=Number(card.dataset.liveStart)*1000;
        const register=t-Date.now()<=3600000;
        replace(card.querySelector('[data-live-timing]'),date(t));
        if(register){const b=document.createElement('div');b.className='video-date green';b.textContent=fr?'Inscriptions':'Registration';card.querySelector('.tgp-info').append(b)}
      });
      document.querySelectorAll('.arena-card').forEach(card=>{
        const t=Number(card.dataset.arenaStart),end=Number(card.dataset.arenaEnd);
        replace(card.querySelector('[data-arena-live]'),card.dataset.arenaPhase==='ongoing'?(fr?'Fin ':'Ends ')+clock(end):date(t));
        if(!fr&&card.dataset.arenaPhase==='ongoing')replace(card.querySelector('.tgp-badge'),'Ongoing');
      });
      const sections={};for(const id of ['arenaSection','liveSection','dailySection']){
        const node=document.getElementById(id);const count=node.querySelectorAll('.tgp-card').length;node.hidden=!count;sections[id]=count;
      }
      if(!Object.values(sections).some(Boolean)){const e=document.createElement('div');e.className='video-empty';e.textContent=fr?'Aucun événement à venir':'No upcoming events';document.querySelector('main').append(e)}
      document.querySelectorAll('.tgp-card').forEach(a=>a.removeAttribute('href'));
      return sections;
    }""",{"data":data,"fr":fr})
    return {"source":"fixture" if fixture else "public video snapshot API","source_projection_sha256":projection_sha,"video_source_version":1,"selection_revision":data["selectionRevision"],"sections":result,"timezone":"Europe/Paris" if fr else "UTC","snapshot_utc":datetime.fromtimestamp(now,timezone.utc).isoformat()}

def fixture_board():
    return {"ok":True,"sections":{k:{"season":{"name":"Saison de test","id":i+1},"page":1,"total":10,"rows":[{"rank":n,"username":"FixtureLongUsername"+str(n),"events":20-n,"points":100-n/2,"avatar":""} for n in range(1,11)]} for i,k in enumerate(("daily","arena"))}}

def board_page(page,context,fixture):
    data=fixture_board() if fixture else source(context,"/TeamFrance/Leaderboard/api.php?action=public&daily_expanded=1&arena_expanded=1")
    projection_sha=sources.digest(sources.standalone_board_projection(data))
    inner='<main id="widget">'
    counts={}
    for k,title,unit in (("daily","Matchs en différé","match"),("arena","Arènes multiclubs","arène")):
        s=data["sections"][k];rows=s["rows"];total=int(s["total"])
        require(s["page"]==1 and isinstance(rows,list) and len(rows)>=min(10,total),"Incomplete ranking "+k)
        rows=rows[:10];counts[k]=len(rows)
        season=s.get("season")
        require(not rows or isinstance(season,dict) and season.get("name"),"Missing season")
        inner+='<section class="panel"><h2>'+title+'</h2><div class="season">'+escape((season or {}).get("name","Aucune saison"))+'</div><div class="ranking">'
        for r in rows:
            rank=int(r["rank"]);name=str(r["username"]);events=int(r["events"]);points=float(r["points"])
            require(rank>0 and name and events>=0 and points>=0,"Invalid ranking row")
            formatted=("{:.2f}".format(points)).rstrip("0").rstrip(".").replace(".",",")
            avatar=r.get("avatar") or ""
            img='<img src="'+escape(avatar)+'" alt="">' if avatar else ""
            inner+='<div class="rank-row"><span class="rank medal'+str(rank)+'">'+str(rank)+'</span><span class="avatar"><span class="avatar-fallback">'+escape(name[0].upper())+'</span>'+img+'</span><div class="player-info"><span class="name">'+escape(name)+'</span><span class="event-count">'+str(events)+' '+unit+('s' if events!=1 else '')+'</span></div><span class="points">'+formatted+'</span></div>'
        if not rows:inner+='<div class="video-empty">Aucun point enregistré.</div>'
        inner+='</div></section>'
    inner+='</main>'
    style=(ROOT/"TeamFrance/Leaderboard/assets/style.css").read_text()
    page.set_content(shell(True,'<div class="widget">'+inner+'</div>',style+CSS+BOARD_CSS))
    return {"source":"fixture" if fixture else "public standings API","source_projection_sha256":projection_sha,"rows":counts,"source_updated":data.get("updated")}

def encode(page,context,out,meta,started):
    # All media is decoded once from approved public hosts. No scripts,
    # credentials, or account sessions are loaded in this isolated browser.
    urls=page.locator("img[src]").evaluate_all("(els)=>els.map(e=>e.getAttribute('src'))")
    fixed={};animated={};missing=[]
    for url in dict.fromkeys(urls):
        p=urlsplit(url)
        require(p.scheme=="https" and p.hostname in ("www.promotetoking.org","images.chesscomfiles.com","www.chess.com","chess.com") and not p.username and not p.password and p.port in (None,443),"Unexpected image origin")
        try:
            r=context.request.get(url,timeout=15000,max_redirects=0)
            require(r.ok,"Image HTTP "+str(r.status))
            raw=r.body();require(len(raw)<=8_000_000,"Image too large")
            a=anim.decode(raw)
            if a:animated[url]=a
            else:fixed[url]=anim.png(Image.open(io.BytesIO(raw)).convert("RGBA"))
        except Exception:
            missing.append(url)
    page.locator("img[src]").evaluate_all("(els)=>els.forEach(e=>{e.dataset.source=e.getAttribute('src');e.removeAttribute('src');e.loading='eager'})")
    def apply(mapping):
        page.evaluate("""async mapping=>{
          const tasks=[];for(const img of document.querySelectorAll('img[data-source]')){
            const src=mapping[img.dataset.source];if(src){img.src=src;tasks.push(img.decode())}
          }await Promise.all(tasks);
        }""",mapping)
    page.evaluate("""urls=>{for(const img of document.querySelectorAll('img[data-source]'))if(urls.includes(img.dataset.source)){
       if(img.closest('.tgp-visual')){const f=document.createElement('div');f.className='tgp-logo-fallback';f.textContent=(img.alt||'?').slice(0,2).toUpperCase();img.replaceWith(f)}else img.remove();
    }}""",missing)
    apply(fixed);apply({u:a[0][0] for u,a in animated.items()})
    page.evaluate("document.fonts.ready")
    h=page.evaluate("Math.ceil(document.body.getBoundingClientRect().height)")
    require(50<=h<=1250,"Unexpected layout height "+str(h))
    page.set_viewport_size({"width":260,"height":h})
    layout=page.evaluate("""()=>({height:document.body.getBoundingClientRect().height,overflow:document.documentElement.scrollWidth>260,clipped:[...document.querySelectorAll('.tgp-line,.tgp-start,.tgp-need,.tgp-rating,.arena-meta-line,.arena-start-line,.rank-row,.player-info,.points')].filter(e=>e.clientWidth&&e.scrollWidth>e.clientWidth+1).map(e=>e.className)})""")
    require(not layout["overflow"] and not layout["clipped"],"Clipped layout "+str(layout))
    out.parent.mkdir(parents=True,exist_ok=True)
    page.screenshot(path=str(out.with_suffix(".png")))
    assets=list(animated.values());duration=max(2000,anim.cycle(assets)) if assets else 2000
    with tempfile.TemporaryDirectory() as tmp:
        d=Path(tmp);candidate=d/"video.mp4"
        for step in (40,80,160):
            times=anim.timeline(assets,duration,step)
            shots=[]
            for n,(t,indices) in enumerate(times):
                apply({url:a[0][i] for (url,a),i in zip(animated.items(),indices)})
                p=d/f"f{n:04d}.png";page.screenshot(path=str(p));shots.append(p)
                if n%20==0 or n+1==len(times):print(f"Frames {n+1}/{len(times)}",flush=True)
            with (d/"frames.txt").open("w") as f:
                for n,(t,_) in enumerate(times):
                    end=times[n+1][0] if n+1<len(times) else duration
                    f.write(f"file '{shots[n]}'\nduration {(end-t)/1000:.6f}\n")
                f.write(f"file '{shots[-1]}'\n")
            # One-frame concat input does not hold a static image for the
            # requested duration. Loop it explicitly; pad animated input only
            # enough to cover the final frame's display interval.
            args=["-loop","1","-framerate","25","-i",str(shots[0])] if len(shots)==1 else ["-f","concat","-safe","0","-i",str(d/"frames.txt")]
            # Match the Galactic Conflict RGB-to-video color correction.
            # Convert the actual samples, then signal the same matrix/range
            # in H.264 and the MP4 container; metadata alone is insufficient.
            color_filter="scale=out_color_matrix=bt709:out_range=tv,format=yuv420p,setparams=range=limited:color_primaries=bt709:color_trc=bt709:colorspace=bt709"
            if len(shots)>1:color_filter="fps=25,tpad=stop_mode=clone:stop_duration=0.20,"+color_filter
            subprocess.run(["ffmpeg","-v","error","-y",*args,"-vf",color_filter,"-t",str(duration/1000),"-r","25","-c:v","libx264","-preset","medium","-crf","19","-pix_fmt","yuv420p","-colorspace","bt709","-color_primaries","bt709","-color_trc","bt709","-color_range","tv","-an","-movflags","+faststart",str(candidate)],check=True)
            if candidate.stat().st_size<=2_000_000:break
        else:raise ValueError("Video exceeds 2 MB")
        info=json.loads(subprocess.check_output(["ffprobe","-v","error","-show_streams","-show_format","-of","json",str(candidate)]));streams=info["streams"];s=streams[0]
        require(len(streams)==1 and s["codec_name"]=="h264" and s["pix_fmt"]=="yuv420p" and s["r_frame_rate"]=="25/1" and (s["width"],s["height"])==(520,h*2) and 0<float(info["format"]["duration"])<=15.1,"Video qualification failed")
        require(abs(float(info["format"]["duration"])-duration/1000)<=0.081,"Encoded duration does not match planned scene")
        color={k:s.get(k) for k in ("color_space","color_primaries","color_transfer","color_range")}
        require(color=={"color_space":"bt709","color_primaries":"bt709","color_transfer":"bt709","color_range":"tv"},"Incorrect video color signaling "+str(color))
        raw=candidate.read_bytes();require(raw.find(b"moov")<raw.find(b"mdat") and raw.find(b"moov")>0,"Not faststart")
        out.write_bytes(raw)
    meta.update(generation_seconds=round(time.monotonic()-started,3),**color,width=520,height=h*2,bytes=out.stat().st_size,duration_seconds=float(info["format"]["duration"]),animated_assets=len(animated),image_fallbacks=len(missing),layout=layout,generated_at_utc=datetime.now(timezone.utc).isoformat())
    out.with_suffix(".json").write_text(json.dumps(meta,ensure_ascii=False,indent=2))
    print("QUALIFIED",json.dumps(meta,ensure_ascii=False),flush=True)

def main():
    p=argparse.ArgumentParser();p.add_argument("widget",choices=IDS);p.add_argument("--fixture",action="store_true");p.add_argument("--output",type=Path,required=True);a=p.parse_args()
    started=time.monotonic()
    with sync_playwright() as pw:
        with pw.chromium.launch(args=["--no-sandbox"],**({"executable_path":os.environ["VWE_CHROMIUM_EXECUTABLE"]} if os.environ.get("VWE_CHROMIUM_EXECUTABLE") else {})) as browser:
            fr=a.widget!="tgp-events"
            context=browser.new_context(viewport={"width":260,"height":1200},device_scale_factor=2,color_scheme="dark",timezone_id="Europe/Paris" if fr else "UTC",reduced_motion="reduce")
            page=context.new_page()
            page.route("**/*",lambda route:route.abort())
            meta=event_page(page,context,a.widget,a.fixture) if a.widget in CLUBS else board_page(page,context,a.fixture)
            encode(page,context,a.output,meta,started)

if __name__=="__main__":main()
