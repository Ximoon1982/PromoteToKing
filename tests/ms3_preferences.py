#!/usr/bin/env python3
"""Exercise the actual preference endpoint and private SQLite storage; OAuth boundary fixture only."""
import json, os, shutil, socket, sqlite3, subprocess, tempfile, time
from pathlib import Path
from urllib.request import Request, urlopen
from urllib.error import HTTPError, URLError
ROOT=Path(__file__).resolve().parents[1]
with tempfile.TemporaryDirectory(prefix='p2k-ms3-') as name:
 root=Path(name)
 for p in ['api/member-preferences/index.php','server/member-preferences/src/Preferences.php','server/shared/FilesystemCache.php']:
  target=root/p;target.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(ROOT/p,target)
 stub=root/'server/team-points/src/bootstrap.php';stub.parent.mkdir(parents=True)
 stub.write_text(r'''<?php
 namespace P2K\TeamPoints;
 require_once dirname(__DIR__,2).'/shared/FilesystemCache.php';
 final class OAuthSession {
  public static function sessionInfo():array {
   $u=$_SERVER['HTTP_X_FIXTURE_USER']??'';return ['authenticated'=>$u!=='','profile'=>['username'=>$u,'subject'=>$_SERVER['HTTP_X_FIXTURE_SUBJECT']??'']];
  }
  public static function assertCsrf(string $value):void{if($value!=='csrf-fixture')throw new \RuntimeException('csrf');}
 }
 final class Auth {public static function enforceSameOrigin():void{if(($_SERVER['HTTP_ORIGIN']??'')!=='https://fixture.test')throw new \RuntimeException('origin');}}
 final class PreviewIsolation {
  public static function active():bool{return ($_SERVER['HTTP_X_FIXTURE_PREVIEW']??'')==='1';}
  public static function adminReadAuthorized():bool{return ($_SERVER['HTTP_X_FIXTURE_ADMIN']??'')==='1';}
  public static function username():string{return 'samplepromoter';}
 }
 ''')
 with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
 process=subprocess.Popen(['php','-S',f'127.0.0.1:{port}','-t',str(root)],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
 base=f'http://127.0.0.1:{port}/api/member-preferences/index.php'
 def request(user='',subject='',body=None,csrf='csrf-fixture',origin='https://fixture.test',preview=False,admin=False,query='',method=None):
  hdr={'X-Fixture-User':user,'X-Fixture-Subject':subject,'X-P2K-OAuth-CSRF':csrf,'Origin':origin,'X-Fixture-Preview':str(int(preview)),'X-Fixture-Admin':str(int(admin))}
  data=None if body is None else json.dumps(body).encode()
  if data is not None:hdr['Content-Type']='application/json'
  req=Request(base+query,data=data,headers=hdr,method=method)
  try:
   with urlopen(req,timeout=4) as f:return f.status,json.load(f),f.headers
  except HTTPError as e:return e.code,json.load(e),e.headers
 try:
  for i in range(60):
   try:request();break
   except URLError:time.sleep(.1)
  defaults=dict(timezone='automatic',variant='all',category='all',duration='all',eligibility='eligible')
  db=root/'data/user-settings/member-preferences/preferences.sqlite'
  assert request(query='?username=samplepromoter')[0]==401
  assert request(method='PUT')[0]==405
  assert request(preview=True)[0]==401
  p=request(preview=True,admin=True);assert p[0]==200 and p[1]['preview'] and not db.exists()
  assert request(preview=True,admin=True,body={'revision':0,'preferences':defaults})[0]==403 and not db.exists()
  x=request('samplepromoter','account-A');assert x[0]==200 and x[1]['preferences']==defaults and x[1]['revision']==0 and 'no-store' in x[2]['Cache-Control'] and not db.exists()
  assert request('samplepromoter','')[0]==503
  changed={**defaults,'timezone':'Europe/Paris','variant':'chess960','category':'league','duration':'short','eligibility':'all'}
  data={'revision':0,'preferences':changed}
  assert request('samplepromoter','account-A',data,csrf='bad')[0]==403
  assert request('samplepromoter','account-A',data,origin='https://wrong.test')[0]==403
  for bad in [{**changed,'timezone':'unknown'},{**changed,'duration':'invalid'},{**changed,'username':'other'},{**changed,'variant':[]}]:
   assert request('samplepromoter','account-A',{'revision':0,'preferences':bad})[0]==400
  assert not db.exists()
  a=request('samplepromoter','account-A',data);assert a[0]==200 and a[1]['revision']==1 and a[1]['preferences']==changed
  assert db.is_file() and (db.parent/'.htaccess').is_file()
  assert request('samplepromoter','account-A',data)[0]==409
  assert request('renamed-user','account-A',query='?username=someone-else')[1]['preferences']==changed
  assert request('samplepromoter','account-B')[1]['preferences']==defaults
  b=request('samplepromoter','account-B',{'revision':0,'preferences':defaults});assert b[0]==200
  assert request('samplepromoter','account-A',{'revision':1,'preferences':defaults})[1]['revision']==2
  con=sqlite3.connect(db);assert con.execute('select count(*) from member_preferences').fetchone()[0]==2;con.close()
  assert request(preview=True,admin=True)[1]['preferences']==defaults
  print('PASS MS3 actual HTTP API: authentication, stable subject, isolation, default read without write, CSRF/origin, preview read-only, strict validation, persistence and optimistic concurrency')
 finally:process.terminate();process.wait(timeout=10)
