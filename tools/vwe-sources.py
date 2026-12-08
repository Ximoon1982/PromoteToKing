#!/usr/bin/env python3
"""Read only existing public P2K sources; project inputs relevant to the video."""
import hashlib
import json
import math
import time
from datetime import datetime, timezone
from urllib.parse import urlencode, urlsplit
from urllib.request import Request, build_opener, HTTPRedirectHandler

BASE="https://www.promotetoking.org"
API="/server/widgets/public/api.php?"
MAX=8_000_000
HOSTS={"www.promotetoking.org","images.chesscomfiles.com","www.chess.com","chess.com"}
LEGACY={"owl-2024-swiss4all":"owl-2024-swiss4all.jpg","owl-2024-grand-prix-candidates":"owl-2024-grand-prix-candidates.png","owl-2024-vote-g1":"owl-2024-vote-g1.png","owl-2024-classic-u1700":"owl-2024-classic-u1700.png","pcl-super-bingo-2025":"pcl-super-bingo-2025.png","tcmac-centurion-s4":"tcmac-centurion-s4.png","club-wars-galactic-conflict":"club-wars-galactic-conflict.png"}

class SourceError(RuntimeError): pass
class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self,*args,**kwargs): return None

def require(ok,msg):
    if not ok: raise SourceError(msg)

def digest(value):
    return hashlib.sha256(json.dumps(value,ensure_ascii=False,sort_keys=True,separators=(",",":"),allow_nan=False).encode()).hexdigest()

def subset(row,keys): return {k:row.get(k) for k in keys}
def rows(data,key):
    v=data.get(key)
    require(isinstance(v,list),"Missing array "+key)
    return v

def epoch(v):
    try:
        if isinstance(v,(int,float)):return float(v)
        d=datetime.fromisoformat(str(v).replace("Z","+00:00"))
        return (d if d.tzinfo else d.replace(tzinfo=timezone.utc)).timestamp()
    except (ValueError,TypeError,OverflowError):return 0

def number(v):
    try:
        n=float(v)
        require(math.isfinite(n),"Nonfinite source number")
        return int(n) if n.is_integer() else n
    except (TypeError,ValueError,OverflowError):raise SourceError("Invalid source number") from None

def date_str(now):return datetime.fromtimestamp(now,timezone.utc).date().isoformat()

class Reader:
    def __init__(self,budget=20):
        self.deadline=time.monotonic()+budget
        self.opener=build_opener(NoRedirect())
        self.calls=0
    def raw(self,path,media=False):
        url=BASE+path if path.startswith("/") and not path.startswith("//") else path
        p=urlsplit(url)
        require(p.scheme=="https" and p.hostname in (HOSTS if media else {"www.promotetoking.org"})
                and not p.username and not p.password and p.port in (None,443),"Unapproved public source")
        remaining=self.deadline-time.monotonic()
        require(remaining>0.15,"Source check time budget exhausted")
        self.calls+=1
        try:
            with self.opener.open(Request(url,headers={"Accept":"image/*" if media else "application/json",
                    "User-Agent":"P2K-VWE-Scheduler/1"}),timeout=min(5,remaining)) as response:
                raw=response.read(MAX+1)
                require(0<len(raw)<=MAX,"Public source size outside limit")
                if media:require(response.headers.get_content_type().startswith("image/"),"Non-image trophy source")
                return raw
        except SourceError:raise
        except Exception as e:raise SourceError("Public source "+p.path+": "+type(e).__name__) from None
    def json(self,path):
        data=json.loads(self.raw(path))
        require(isinstance(data,dict) and data.get("ok") is not False,"Invalid public response")
        return data
    def media(self,url):return hashlib.sha256(self.raw(url,media=True)).hexdigest()

def settings(reader,w):
    s=reader.json(API+"action=config&widget="+w).get("settings")
    require(isinstance(s,dict) and isinstance(s.get("enabled"),bool),"Invalid public widget configuration")
    return s

STANDALONE_EVENTS={"team-france-events":("TeamFrance","team-france"),"tgp-events":("TGP","the-golden-phoenix")}
STANDALONE=set(STANDALONE_EVENTS)|{"team-france-leaderboards"}

def standalone_event_projection(data,slug,now):
    require(data.get("ok") is True and data.get("videoSourceVersion")==1 and data.get("teamSlug")==slug,"Wrong or unqualified standalone snapshot")
    layout=data.get("layout")
    require(isinstance(layout,dict),"Missing standalone layout")
    result={"layout":layout,"daily":[],"live":[],"arenas":[]}
    phases=[];boundaries=[]
    for name,key,rows_key in (("daily","cards","dailyRows"),("live","liveCards","liveRows")):
        limit=number(layout[rows_key])*2
        require(type(limit) is int and 2<=limit<=(6 if name=="daily" else 4),"Invalid standalone layout")
        for m in rows(data,key)[:limit]:
            start=number(m["startTime"])
            if start<=now:continue
            require(m.get("category") in ("league","friendly") and m.get("matchId") and m.get("time_control"),"Incomplete standalone card")
            row=subset(m,("matchId","name","opponentName","opponentLogo","category","leagueAcronyms","urgent","time_control","startTime"))
            if name=="daily":
                row["settings"]=m["settings"]
                for team in ("ourTeam","opponentTeam"):
                    t=m[team]
                    row[team]={"locked":t.get("locked") is True,"ratings":sorted(number(p["rating"]) for p in rows(t,"players"))}
                phase="red" if start-now<=21600 or (m["category"]=="league" and start-now<=172800) else "gold" if start-now<=259200 else "upcoming"
                boundaries.extend(t for t in (start-259200,start-172800,start-21600,start) if t>now)
            else:
                phase="registration" if start-now<=3600 else "upcoming"
                boundaries.extend(t for t in (start-3600,start) if t>now)
            row["phase"]=phase;result[name].append(row);phases.append([name,m["matchId"],phase])
    for a in rows(data,"arenas"):
        if a.get("active") is not True:continue
        start=epoch(a.get("startAt"));end=epoch(a.get("endAt")) or start+number(a.get("durationMinutes") or 0)*60
        require(start>0 and end>start and a.get("name") and a.get("link"),"Invalid standalone arena")
        if end<=now:continue
        phase="upcoming" if now<start-3600 else "registration" if now<start else "ongoing"
        result["arenas"].append({**subset(a,("name","link","timeControl","duration","urgent")),"start":start,"end":end,"phase":phase})
    result["arenas"].sort(key=lambda a:a["start"])
    result["arenas"]=result["arenas"][:int(layout["arenaRows"])*2]
    for a in result["arenas"]:
        phases.append(["arena",a["link"],a["phase"]]);boundaries.extend(t for t in (a["start"]-3600,a["start"],a["end"]) if t>now)
    return result, digest(phases), min(boundaries) if boundaries else None

def standalone_board_projection(data):
    require(data.get("ok") is True and isinstance(data.get("sections"),dict),"Invalid Team France standings")
    result={}
    for k in ("daily","arena"):
        section=data["sections"][k];total=number(section["total"]);ranked=rows(section,"rows")
        require(section["page"]==1 and total>=0 and len(ranked)>=min(10,total),"Incomplete Team France standings")
        season=section.get("season") or {}
        result[k]={"season":subset(season,("id","name")),"rows":[subset(r,("rank","username","points","events","avatar")) for r in ranked[:10]]}
    return result

def observe_standalone(reader,w,now,head):
    if w in STANDALONE_EVENTS:
        folder,slug=STANDALONE_EVENTS[w]
        data=reader.json("/"+folder+"/Widget/api.php?action=video-source")
        project,phase,boundary=standalone_event_projection(data,slug,now)
    else:
        data=reader.json("/TeamFrance/Leaderboard/api.php?action=public&daily_expanded=1&arena_expanded=1")
        project=standalone_board_projection(data);phase=boundary=None
    return {"available":True,"fingerprint":digest({"schema":1,"widget":w,"renderer":head,"projection":project}),
            "phase":phase,"next_phase_at":boundary,"confidence":"projected","note":""}

def observe(reader,w,now,head):
    if w in STANDALONE:return observe_standalone(reader,w,now,head)
    s=settings(reader,w)
    if not s["enabled"]:return {"available":False,"reason":"widget-disabled"}
    title=s.get("title") or w
    project={"schema":1,"widget":w,"renderer":head,"title":title}
    if w=="club-progress":
        raw=reader.json("/server/team-points/public/team-insights.php?section=progression")
        actual=rows(raw["data"]["graphs"]["scoreProgression"],"actual")
        lppm=reader.json("/server/team-points/public/lppm-data.php?"+urlencode({"window":s.get("lppmWindow") or "90d"})) if s.get("upperReferenceMode")=="lppm" else None
        project.update(club_projection(s,actual,lppm,now))
    elif w=="trophy-spotlight":
        project.update(trophy_projection(rows(reader.json("/server/trophy-gallery/public/api.php?action=list"),"records"),reader.media))
    elif w=="hall-of-fame":
        project.update(hall_projection(
            rows(reader.json(API+"action=hall-leaderboard&kind=daily&period=all&page=1"),"rows"),
            rows(reader.json(API+"action=hall-leaderboard&kind=arena&period=all&page=1"),"rows"),
            reader.json(API+"action=tournament-highlights&completed_page=1&page=1").get("completed")))
    elif w=="competition":
        state=reader.json("/server/events-showcase/public/api.php?action=state")
        radar=reader.json(API+"action=radar-catalog")
        project.update(competition_projection(state,rows(radar,"details"),now))
    else:raise SourceError("Unknown widget")
    phase=project.pop("phase_signature",None)
    boundary=project.pop("next_phase_at",None)
    note=project.pop("note","")
    return {"available":True,"fingerprint":digest(project),"phase":phase,
            "next_phase_at":boundary,"confidence":"conservative" if w=="competition" else "projected",
            "note":note}

def club_projection(s,actual,lppm,now):
    points={}
    for p in actual:
        try:
            d=str(p["date"])[:10];day=epoch(d+"T00:00:00Z")
            v=number(p["value"])
            if day>0 and v>=0:points[day]=v
        except (KeyError,SourceError,ValueError):continue
    require(len(points)>=2,"Club progress history unavailable")
    end=max(points);start=end-89*86400
    use_lppm=False
    model=None
    own=(lppm or {}).get("own")
    nxt=(lppm or {}).get("next")
    if isinstance(own,dict) and isinstance(nxt,dict) and own.get("rate") is not None and number(nxt.get("days"))>0:
        lstart=number(lppm["start"]);anchor=number(lppm["anchor"])
        lend=anchor+number(nxt["days"])*1.04*86400
        start_floor=math.floor(lstart/86400)*86400
        hist=[(t,v) for t,v in sorted(points.items()) if start_floor<=t<=lend]
        if len(hist)>=2:
            use_lppm=True
            start=start_floor
            model={"start":lstart,"anchor":anchor,"stale":bool(lppm.get("stale")),
                "own":subset(own,("rank","slug","name","points","avatar","rate")),
                "next":subset(nxt,("slug","days","points")),
                "clubs":[subset(c,("rank","slug","name","points","avatar","rate","reconstructed","observed"))
                         for c in rows(lppm,"clubs") if c.get("slug")!=own.get("slug") and number(c["rank"])<number(own["rank"])]}
    config=subset(s,("lowerReferencePoints","lowerReferenceLabel","showTodayLine","showPointsAxis","showMonthlyAxis"))
    if not use_lppm:config.update(subset(s,("upperReferencePoints","upperReferenceLabel")))
    return {"settings":config,"history":[[t,v] for t,v in sorted(points.items()) if t>=start],
            "chart_mode":"lppm" if use_lppm else "manual-fallback" if s.get("upperReferenceMode")=="lppm" else "manual",
            "model":model,"today":date_str(now) if s.get("showTodayLine") is True else None}

def trophy_projection(records,media):
    require(bool(records),"No published trophies")
    selected=[]
    for t in records[:3]:
        title=t.get("title") or t.get("competition") or "Trophy"
        league=t.get("league") or t.get("competition") or "Club achievement"
        urls=[]
        for key in ("vignette","modal"):
            if t.get(key+"_media_id"):urls.append(BASE+"/server/trophy-gallery/public/media.php?"+urlencode({"id":t[key+"_media_id"]}))
            if t.get(key+"_url"):urls.append(t[key+"_url"])
        if t.get("id") in LEGACY:urls.append(BASE+"/assets/trophy-gallery/legacy-r4/"+LEGACY[t["id"]])
        art=None
        for url in dict.fromkeys(urls):
            try:art=media(url);break
            except SourceError:continue
        require(art is not None,"Selected trophy artwork unavailable")
        selected.append({"id":t.get("id"),"title":title,"league":league,"award_date":t.get("award_date"),"art_sha256":art})
    return {"trophies":selected}

def hall_projection(daily,arena,completed):
    result={}
    for kind,values in (("daily",daily),("arena",arena)):
        require(len(values)>=5,"Expected five "+kind+" leaderboard rows")
        result[kind]=[{"rank":number(r.get("rank") or i+1),"username":str(r["username"]),
                       "points":number(r["points"])} for i,r in enumerate(values[:5])]
    podium={}
    if completed is not None:
        require(isinstance(completed,dict),"Invalid tournament podium")
        for metal in ("gold","silver","bronze"):
            names=(completed.get("podium") or {}).get(metal,[])
            require(isinstance(names,list),"Invalid medal group")
            podium[metal]=[n for n in (str(x if isinstance(x,str) else x.get("username") or x.get("name") or "") for x in names) if n.strip()]
    result["tournament"]={"name":(completed or {}).get("name") or "No finished tournament","podium":podium}
    return result

def competition_projection(state,details,now):
    arenas=[];boundaries=[]
    for a in rows(state,"arenas"):
        if a.get("active") is not True or not a.get("name") or not a.get("link"):continue
        start=epoch(a.get("startAt"));duration=number(a.get("durationMinutes") or 0)
        if start<=0 or duration<=0 or now>=start+duration*60:continue
        end=start+duration*60
        phase="upcoming" if now<start-3600 else "registration" if now<start else "ongoing"
        arenas.append({"link":a["link"],"start":start,"end":end,"phase":phase,
                       "duration":a.get("duration"),"timeControl":a.get("timeControl")})
    arenas.sort(key=lambda a:a["start"]);arenas=arenas[:4]
    for a in arenas:boundaries.extend(x for x in (a["start"]-3600,a["start"],a["end"]) if x>now)
    byid={str(d["matchId"]):d for d in details}
    catalog={str(m["matchId"]):m for m in rows(state,"catalog")}
    groups={"league":[],"friendly":[]};unknown=0
    for i in rows(state,"items"):
        m=catalog.get(str(i.get("matchId")))
        if i.get("enabled") is False or not m or m.get("category") not in groups:continue
        cat=m["category"];group=groups[cat];start=epoch(m.get("startTime"))
        if m.get("joinable") is False or (start and start<=now) or len(group)>=4:continue
        mid=str(m["matchId"]);d=byid.get(mid)
        # Match the existing renderer's authoritative Green fallback checks.
        verified=bool(d and d.get("verified") and d.get("rosterComplete") and d.get("maxRatingKnown")
                      and d.get("timeControl") and d.get("minimumPlayers") is not None
                      and d.get("locked") is not None and 0<=now-epoch(d.get("lastVerifiedAt"))<=21600
                      and len(d.get("oursRatings") or [])==d.get("oursCount")
                      and len(d.get("opponentRatings") or [])==d.get("opponentCount")
                      and (d.get("oursCount",0)+d.get("opponentCount",0)>0))
        data=None
        if d:
            data=subset(d,("timeControl","minimumPlayers","maximumPlayers","minRating","maxRating","locked","oursCount","opponentCount"))
            data["oursRatings"]=sorted(number(n) for n in d.get("oursRatings") or [])
            data["opponentRatings"]=sorted(number(n) for n in d.get("opponentRatings") or [])
            data["complete"]=verified
        if not verified:unknown+=1
        delta=start-now if start else float("inf")
        urgency="red" if delta<=6*3600 or (cat=="league" and delta<=48*3600) else "gold" if delta<=72*3600 else "muted"
        if start:boundaries.extend(b for b in (start-72*3600,start-48*3600,start-6*3600,start) if b>now)
        group.append({"id":mid,"opponentName":m.get("opponentName"),"opponentSlug":m.get("opponentSlug"),
            "logo":m.get("opponentLogo"),"league":m.get("leagueAcronyms") or [],"start":start,
            "timeControl":m.get("timeControl"),"ratingLabel":m.get("ratingLabel"),"urgent":bool(i.get("urgent")),
            "urgency":urgency,"registration_inputs":data})
    return {"arenas":arenas,"matches":groups,
            "phase_signature":digest([(a["link"],a["phase"]) for a in arenas]),
            "next_phase_at":min(boundaries) if boundaries else None,
            "note":f"{unknown} displayed match candidates lack complete fresh Green details; direct Chess.com changes may precede local acquisition. Bounded refresh remains necessary."}
