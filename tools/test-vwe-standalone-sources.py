import copy, importlib.util
from pathlib import Path
s=importlib.util.spec_from_file_location("sources",Path(__file__).with_name("vwe-sources.py"));m=importlib.util.module_from_spec(s);s.loader.exec_module(m)
now=1800000000
row={"matchId":"1","name":"1WL","opponentName":"Opp","opponentLogo":"","category":"league","leagueAcronyms":["1WL"],"urgent":False,"time_control":"1/259200","startTime":now+180000,"settings":{"min_team_players":2},"ourTeam":{"players":[{"rating":1500},{"rating":1400}]},"opponentTeam":{"players":[{"rating":1600}]}}
data={"ok":True,"videoSourceVersion":1,"teamSlug":"team-france","selectionRevision":1,"layout":{"dailyRows":2,"liveRows":1,"arenaRows":1},"cards":[row],"liveCards":[],"arenas":[]}
p,phase,bound=m.standalone_event_projection(data,"team-france",now)
other=copy.deepcopy(data);other["selectionRevision"]=2;other["cards"][0]["ourTeam"]["players"].reverse()
assert m.standalone_event_projection(other,"team-france",now)==(p,phase,bound)
other["cards"][0]["ourTeam"]["players"][0]["rating"]+=25
assert m.standalone_event_projection(other,"team-france",now)[0]!=p
assert m.standalone_event_projection(data,"team-france",now+10000)[1]!=phase
assert m.standalone_event_projection(data,"team-france",now+180001)[0]["daily"]==[]
try:m.standalone_event_projection(data,"the-golden-phoenix",now)
except m.SourceError:pass
else:raise AssertionError("Wrong club accepted")
rows=[{"rank":n,"username":"P"+str(n),"events":n,"points":50-n,"avatar":""} for n in range(1,13)]
board={"ok":True,"sections":{k:{"season":{"id":1,"name":"2026"},"page":1,"total":12,"rows":copy.deepcopy(rows)} for k in ("daily","arena")},"updated":1}
p=m.standalone_board_projection(board);assert all(len(p[k]["rows"])==10 for k in p)
board["updated"]=2;board["sections"]["daily"]["rows"][10]["points"]=100
assert m.standalone_board_projection(board)==p
board["sections"]["daily"]["rows"][9]["points"]=100
assert m.standalone_board_projection(board)!=p
print("PASS standalone source projections: phase changes, roster order, club isolation, top-ten change detection")
