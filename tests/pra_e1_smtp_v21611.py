#!/usr/bin/env python3
"""Loopback TLS-only SMTP qualification. No external connection or real address."""
import base64,email,json,os,re,shutil,socket,ssl,subprocess,tempfile,threading
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
HOST='smtp.pra.test'
assert socket.gethostbyname(HOST)=='127.0.0.1','fixture hostname must resolve to loopback'
PHP=r'''require $argv[1].'/server/emailalerts/src/VerificationTransport.php';
use P2K\EmailAlerts\VerificationTransport as T;
$c=['host'=>'smtp.pra.test','port'=>(int)$argv[2],'security'=>$argv[3],'username'=>'fixture-user','password'=>'fixture-password','from'=>'sender@example.invalid','verification_enabled'=>true];
try{T::send($c,'member@example.invalid',T::message('fixture',str_repeat('a',64)),static fn()=>$argv[4]==='yes');echo 'accepted';}catch(Throwable){echo 'rejected';exit(1);}'''
with tempfile.TemporaryDirectory() as d:
    ca,key,csr,cert,skey,ext=[str(Path(d)/f) for f in ('ca.crt','ca.key','server.csr','server.crt','server.key','ext.cnf')]
    def openssl(*args):subprocess.run(['openssl',*args],check=True,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
    openssl('req','-x509','-newkey','rsa:2048','-nodes','-days','1','-subj','/CN=PRA fixture CA','-keyout',key,'-out',ca)
    openssl('req','-newkey','rsa:2048','-nodes','-subj','/CN='+HOST,'-keyout',skey,'-out',csr)
    Path(ext).write_text('subjectAltName=DNS:'+HOST+'\nextendedKeyUsage=serverAuth\n')
    openssl('x509','-req','-in',csr,'-CA',ca,'-CAkey',key,'-CAcreateserial','-days','1','-extfile',ext,'-out',cert)
    tls=ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER);tls.minimum_version=ssl.TLSVersion.TLSv1_2;tls.load_cert_chain(cert,skey)
    def run(mode,trust=True,current=True,worker_root=None,sender_root=None,expected_match=None,lose_ack=False,expected_recipient='member@example.invalid',expected_digest=False,dedicated=False):
        port=465 if mode=='tls' else 587
        listener=socket.socket();listener.setsockopt(socket.SOL_SOCKET,socket.SO_REUSEADDR,1);listener.bind(('127.0.0.1',port));listener.listen(1);listener.settimeout(8)
        transcript=[];fail=[]
        recipients=expected_recipient if isinstance(expected_recipient,list) else [expected_recipient]
        def session(expected_recipient):
            sock=None;f=None
            try:
                sock,_=listener.accept();sock.settimeout(8)
                if mode=='tls':sock=tls.wrap_socket(sock,server_side=True)
                f=sock.makefile('rb');sock.sendall(b'220 fixture ready\r\n')
                def line():
                    v=f.readline();transcript.append(v);return v
                assert line().startswith(b'EHLO ')
                if mode=='starttls':
                    sock.sendall(b'250-fixture\r\n250 STARTTLS\r\n');assert line()==b'STARTTLS\r\n';sock.sendall(b'220 ready\r\n');f.close();sock=tls.wrap_socket(sock,server_side=True);f=sock.makefile('rb');assert line().startswith(b'EHLO ')
                sock.sendall(b'250-fixture\r\n250 AUTH PLAIN\r\n')
                assert line()==b'AUTH PLAIN '+base64.b64encode(b'\x00fixture-user\x00fixture-password')+b'\r\n';sock.sendall(b'235 authenticated\r\n')
                v=line()
                if not current:assert v==b'';return
                assert v==b'MAIL FROM:<sender@example.invalid>\r\n';sock.sendall(b'250 ok\r\n')
                assert line()==('RCPT TO:<'+expected_recipient+'>\r\n').encode();sock.sendall(b'250 ok\r\n')
                assert line()==b'DATA\r\n';sock.sendall(b'354 go\r\n');raw=[]
                while True:
                    v=f.readline();assert v
                    if v==b'.\r\n':break
                    raw.append(v)
                msg=email.message_from_bytes(b''.join(raw));assert msg.is_multipart() and len(msg.get_payload())==2
                text=msg.get_payload(0).get_payload(decode=True)
                if sender_root:
                    assert re.search(rb'#unsubscribe=[a-f0-9]{64}',text)
                    assert sorted(re.findall(rb'https://www\.chess\.com/club/matches/(\d+)',text))==sorted(str(m).encode() for m in (expected_match if isinstance(expected_match,list) else [expected_match]))
                    assert b'daily recruitment digest' in text if expected_digest else b'Fixture administrator note' in text
                    assert b'#verify=' not in text
                    related=msg.get_payload(1)
                    assert related.get_content_type()=='multipart/related'
                    html=related.get_payload(0).get_payload(decode=True)
                    parts=related.get_payload()[1:]
                    assert parts and all(p.get_content_type() in ('image/png','image/jpeg') and p.get('Content-Disposition').startswith('inline') for p in parts)
                    refs=re.findall(rb'src="cid:([^"]+)"',html)
                    assert refs and set(refs)=={p['Content-ID'].strip('<>').encode() for p in parts}
                    assert all(p.get_payload(decode=True).startswith(b'\x89PNG\r\n\x1a\n') for p in parts)
                    assert b'https://images.chesscomfiles.com/uploads/v1/fixture.png' not in html
                    assert b'Time control: 1 day per move' in html and b'Rating range: 0' in html
                    assert b'background:#eee9df' in html
                    assert html.count(b'text-decoration:underline!important')==3 and b'max-width:600px' not in html and b'float:right' not in html
                    assert b'Unsubscribe from recruitment emails' in html
                else:
                    assert (re.search(rb'#verify=[a-f0-9]{64}',text) if worker_root else b'#verify='+b'a'*64 in text)
                if not lose_ack:sock.sendall(b'250 queued\r\n')
            except (ssl.SSLError,AssertionError,OSError) as exc:
                if trust:fail.append(type(exc).__name__)
            finally:
                if f:f.close()
                if sock:sock.close()
        def server():
            try:
                for recipient in recipients:session(recipient)
            finally:listener.close()
        worker=threading.Thread(target=server,daemon=True);worker.start()
        args=['php']+(['-d','openssl.cafile='+ca] if trust else [])+['-r',PHP,str(ROOT),str(port),mode,'yes' if current else 'no']
        if worker_root:
            args=['php']+(['-d','openssl.cafile='+ca] if trust else [])+[str(ROOT/'tests/pra_e2_verification_worker_v21611.php'),str(worker_root),'process_dedicated' if dedicated else 'process']
        if sender_root:
            args=['php','-d','openssl.cafile='+ca,str(ROOT/'tests/pra_e2_sender_worker_v21611.php'),str(sender_root),'process_g3_batch' if len(recipients)>1 else ('process_dedicated' if dedicated else 'process')]
        result=subprocess.run(args,capture_output=True,timeout=25);worker.join(10)
        assert not worker.is_alive() and not fail,(mode,trust,current,fail)
        if sender_root:
            assert result.returncode==0 and json.loads(result.stdout)['status']==('transport_not_confirmed' if lose_ack else 'smtp_accepted'),(result.stdout,result.stderr)
            if len(recipients)>1:assert json.loads(result.stdout)['accepted']==len(recipients),result.stdout
        elif worker_root:
            assert result.returncode==0 and json.loads(result.stdout)['status']==('smtp_accepted' if trust else 'transport_not_confirmed'),(result.stdout,result.stderr)
        else:assert (result.returncode==0)==(trust and current),(mode,trust,current,result.stdout)
        if not trust:assert not any(v.startswith(b'AUTH ') for v in transcript)
        if not current:assert not any(v.startswith(b'MAIL FROM:') for v in transcript)
    run('tls');run('starttls');run('tls',trust=False);run('starttls',current=False)
    print('PASS E1 loopback implicit TLS, STARTTLS, untrusted certificate rejection, pre-envelope revalidation and multipart SMTP acceptance')
    # Exact active-slot layout: use real worker and protected registry, not a mock SMTP function.
    physical=Path(d)/'physical';physical.mkdir()
    control=physical/'runtime/release-control'
    app=control/'runtime-trees/fixture/app'
    for name in ('Registry.php','Identity.php','VerificationTransport.php','VerificationWorker.php','SmtpCapacity.php','Performance.php','DeliveryLane.php'):
        rel=Path('server/emailalerts/src')/name
        dst=app/rel;dst.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(ROOT/rel,dst)
    (control/'state.json').write_text(json.dumps({'mode':'slots','public_release':'fixture'}))
    conf=physical/'server/team-points/config/config.local.php';conf.parent.mkdir(parents=True)
    conf.write_text("<?php return ['storage'=>['runtime_dir'=>"+repr(str(physical/'runtime'))+"]];")
    def fixture(action):
        subprocess.run(['php',str(ROOT/'tests/pra_e2_verification_worker_v21611.php'),str(physical),action],check=True,timeout=25)
    fixture('seed')
    run('tls',worker_root=physical,dedicated=True)
    fixture('assert_accept')
    run('tls',trust=False,worker_root=physical)
    fixture('assert_failure')

    # Separate physical runtime, private registry and Green fixtures for actual
    # critical and scheduled recruitment delivery. No provider interaction.
    physical2=Path(d)/'physical-sender';physical2.mkdir()
    control2=physical2/'runtime/release-control'
    app2=control2/'runtime-trees/fixture/app'
    for name in ('Registry.php','Identity.php','VerificationTransport.php','VerificationWorker.php','SmtpCapacity.php','Performance.php','DeliveryLane.php','SenderWorker.php','SenderStore.php','Planner.php','PlanningStore.php','DeliveryStore.php','Simulation.php','MemberReason.php','MessageRenderer.php','MessageAssets.php','MessageImages.php'):
        rel=Path('server/emailalerts/src')/name
        dst=app2/rel;dst.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(ROOT/rel,dst)
    for rel in ('server/widgets/src/RecruitmentNeed.php','server/widgets/src/RecruitmentRadarGreenReadService.php','server/team-points-green/src/RegistrationRoster.php','server/team-points-green/src/PlayerClubMemberships.php','server/team-points/src/Repository.php'):
        dst=app2/rel;dst.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(ROOT/rel,dst)
    (control2/'state.json').write_text(json.dumps({'mode':'slots','public_release':'fixture'}))
    conf2=physical2/'server/team-points/config/config.local.php';conf2.parent.mkdir(parents=True)
    conf2.write_text("<?php return ['storage'=>['runtime_dir'=>"+repr(str(physical2/'runtime'))+"]];")
    def sender_fixture(action):
        subprocess.run(['php',str(ROOT/'tests/pra_e2_sender_worker_v21611.php'),str(physical2),action],check=True,timeout=120)
    sender_fixture('seed')
    run('tls',sender_root=physical2,expected_match=900)
    sender_fixture('assert_accept')
    run('tls',sender_root=physical2,expected_match=902,lose_ack=True)
    sender_fixture('assert_failure')
    run('tls',sender_root=physical2,expected_match=[900,903],expected_digest=True,dedicated=True)
    sender_fixture('assert_digest')
    sender_fixture('seed_production')
    run('tls',sender_root=physical2,expected_match=901,expected_recipient='other@example.invalid')
    sender_fixture('assert_production_first')
    run('tls',sender_root=physical2,expected_match=901)
    sender_fixture('assert_production_second')
    sender_fixture('seed_g3_batch')
    run('tls',sender_root=physical2,expected_match=903,expected_recipient=['other@example.invalid','member@example.invalid'],dedicated=True)
    sender_fixture('assert_g3_batch')
    sender_fixture('g3_scale')
