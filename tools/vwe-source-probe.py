#!/usr/bin/env python3
"""One-shot read-only probe of the exact public widget sources, not a scheduler."""
import argparse
import json
from pathlib import Path
import time
from urllib.request import Request, build_opener, HTTPRedirectHandler

BASE = 'https://www.promotetoking.org'
WIDGET_API = '/server/widgets/public/api.php?'
LIMIT = 8_000_000


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def get(path):
    if not path.startswith('/') or path.startswith('//'):
        raise ValueError('Unexpected public path')
    start = time.monotonic()
    with build_opener(NoRedirect()).open(Request(BASE+path, headers={
        'Accept': 'application/json', 'User-Agent': 'P2K-VWE-Source-Probe/1'
    }), timeout=20) as response:
        raw = response.read(LIMIT+1)
        if len(raw) > LIMIT:
            raise ValueError('Oversized public source')
        data = json.loads(raw)
    if not isinstance(data, dict) or data.get('ok') is False:
        raise ValueError('Public source did not return valid data')
    print(f'SOURCE {path}: {len(raw)} bytes, {time.monotonic()-start:.3f}s', flush=True)
    return data


def array(data, key):
    value = data[key]
    if not isinstance(value, list):
        raise ValueError('Expected array: '+key)
    return value


def settings(widget):
    s = get(WIDGET_API+'action=config&widget='+widget)['settings']
    if not isinstance(s, dict) or not isinstance(s.get('enabled'), bool):
        raise ValueError('Invalid widget settings')
    return s


def club(s):
    actual = array(get('/server/team-points/public/team-insights.php?section=progression')['data']['graphs']['scoreProgression'], 'actual')
    if not actual:
        raise ValueError('Empty club progress history')
    result = {'actual': actual}
    if s.get('upperReferenceMode') == 'lppm':
        from urllib.parse import urlencode
        result['lppm'] = get('/server/team-points/public/lppm-data.php?'+urlencode({'window':s.get('lppmWindow') or '90d'}))
    return result


def trophy(s):
    rows = array(get('/server/trophy-gallery/public/api.php?action=list'), 'records')
    if not rows:
        raise ValueError('No published trophies')
    keys = ('id','title','competition','league','award_date','vignette_media_id','vignette_url','modal_media_id','modal_url','award_page','competition_page')
    return {'records': [{k:r.get(k) for k in keys} for r in rows[:3]]}


def hall(s):
    result = {}
    for kind in ('daily','arena'):
        rows = array(get(WIDGET_API+'action=hall-leaderboard&kind='+kind+'&period=all&page=1'), 'rows')
        if len(rows) < 5:
            raise ValueError('Fewer than five published '+kind+' leaderboard rows')
        result[kind] = [{k:r[k] for k in ('rank','username','points')} for r in rows[:5]]
    data = get(WIDGET_API+'action=tournament-highlights&completed_page=1&page=1')
    completed = data.get('completed')
    result['completed'] = None if completed is None else {
        'name': completed.get('name'), 'podium': completed.get('podium')
    }
    return result


def competition(s):
    state = get('/server/events-showcase/public/api.php?action=state')
    items = [i for i in array(state,'items') if i.get('enabled') is not False]
    ids = {str(i.get('matchId')) for i in items}
    catalog = [m for m in array(state,'catalog') if str(m.get('matchId')) in ids]
    arenas = [a for a in array(state,'arenas') if a.get('active') is True]
    # Mirror the candidate-selection input used by collect_details(), without
    # acquiring any additional Chess.com match data or exposing player names.
    by_id = {str(m['matchId']):m for m in catalog}
    groups = {'league':[], 'friendly':[]}
    for i in items:
        m = by_id.get(str(i.get('matchId')))
        if m and m.get('category') in groups and len(groups[m['category']]) < 4:
            groups[m['category']].append(str(m['matchId']))
    selected = set(groups['league']+groups['friendly'])
    radar = get(WIDGET_API+'action=radar-catalog')
    keys = ('matchId','verified','rosterComplete','maxRatingKnown','timeControl','minimumPlayers',
            'maximumPlayers','minRating','maxRating','locked','oursRatings','opponentRatings',
            'oursCount','opponentCount','lastVerifiedAt')
    details = [{k:d.get(k) for k in keys} for d in array(radar,'details') if str(d.get('matchId')) in selected]
    # These are source inputs for qualification, NOT yet display fingerprints.
    return {'items':items,'catalog':catalog,'arenas':arenas,'selected_candidates':groups,'green_details':details}


def main():
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument('--output', type=Path, required=True)
    args = ap.parse_args()
    result = {'schema':1,'observed_at':time.time(),'widgets':{}}
    for widget,read in [('club-progress',club),('trophy-spotlight',trophy),
                        ('hall-of-fame',hall),('competition',competition)]:
        start = time.monotonic()
        try:
            s = settings(widget)
            result['widgets'][widget] = {'status':'observed' if s['enabled'] else 'disabled',
                'settings':s,'source':read(s) if s['enabled'] else None}
        except Exception as e:
            result['widgets'][widget] = {'status':'error','error':type(e).__name__+': '+str(e)[:300]}
        row = result['widgets'][widget]
        row['elapsed_seconds'] = round(time.monotonic()-start,3)
        print(f"PROBE {widget}: {row['status']} ({row['elapsed_seconds']}s)",flush=True)
    args.output.parent.mkdir(parents=True,exist_ok=True)
    args.output.write_text(json.dumps(result,ensure_ascii=False,indent=2,allow_nan=False)+'\n')
    if any(w['status']=='error' for w in result['widgets'].values()):
        raise SystemExit(1)


if __name__=='__main__':
    main()
