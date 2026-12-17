<?php
declare(strict_types=1);
use P2K\Green\PlayerClubMemberships as Clubs;
use P2K\EmailAlerts\{Registry,Simulation,Planner};
use P2K\Widgets\RecruitmentRadarGreenReadService as Radar;
require __DIR__.'/pra_b3_v21611.php';
require_once dirname(__DIR__).'/server/emailalerts/src/Planner.php';
function must33(bool $yes,string $why):void{if(!$yes)throw new RuntimeException('FAIL G3.3 '.$why);}
function clean33(string $p):void{if(is_dir($p)){foreach(array_diff(scandir($p),['.','..']) as $n)clean33($p.'/'.$n);rmdir($p);}else unlink($p);}
function payload33(string ...$slugs):array{return ['clubs'=>array_map(static fn($s)=>['@id'=>'https://api.chess.com/pub/club/'.$s,'url'=>'https://www.chess.com/club/'.$s],$slugs)];}
function acquisition33(PDO $g,int $now):void
{
    $g->prepare('INSERT INTO p2k_g_players(id,chess_player_id,username,username_key,current_member,account_status,joined_epoch,stats_checked_at) VALUES(?,?,?,?,?,?,?,?)')->execute([1,'101','Alpha','alpha',1,'basic',100,'2026-12-01 00:00:00']);
    $q=$g->prepare('INSERT INTO p2k_g_players(id,chess_player_id,username,username_key,current_member,account_status,joined_epoch) VALUES(?,?,?,?,?,?,?)');
    $q->execute([2,'102','Beta','beta',1,'basic',200]);$q->execute([3,'103','Former','former',0,'basic',300]);$q->execute([4,null,'Pending','pending',1,'basic',400]);
    must33((string)Clubs::nextDue($g,$now)['chess_player_id']==='102','new members prioritized');
    $p=Clubs::nextDue($g,$now,['101']);must33((string)$p['chess_player_id']==='101','subscriber priority hint');
    must33(!Clubs::forPlayer($g,'101',$now)['fresh'],'cold cache unknown, not non-member');
    must33(Clubs::observe($g,$p,200,payload33('promote-to-king','rivals','RIVALS'),'promote-to-king',$now),'complete list accepted and deduplicated');
    $snapshot=Clubs::forUsername($g,'Alpha',$now);
    must33($snapshot['fresh']&&$snapshot['clubs']===['promote-to-king','rivals'],'normalized membership snapshot');
    must33(Clubs::opponent($snapshot,'https://api.chess.com/pub/club/Rivals')===true&&Clubs::opponent($snapshot,'https://www.chess.com/club/others')===false&&Clubs::opponent($snapshot,'')===null,'tri-state exact opponent identity');
    must33(Clubs::forOpponent($g,'rivals',$now)===['alpha'=>true],'bulk only known membership and not all clubs');
    must33(Clubs::forPlayer($g,'101',$now+259200)['fresh']&&!Clubs::forPlayer($g,'101',$now+259201)['fresh'],'exact 72h freshness boundary');
    must33((string)Clubs::nextDue($g,$now,['101'])['chess_player_id']==='102','fresh subscriber not reacquired');
    must33(!Clubs::observe($g,$p,429,null,'promote-to-king',$now+259201),'429 not fresh');
    must33((int)$g->query("SELECT COUNT(*) FROM p2k_g_player_clubs WHERE chess_player_id='101'")->fetchColumn()===2,'failure preserves last complete snapshot');
    must33(Clubs::nextDue($g,$now+259202)===null,'429 global club lane cooldown');
    must33(Clubs::opponent(Clubs::forPlayer($g,'101',$now+259202),'others')===null,'stale snapshot is unknown');
    $later=$now+259201+900;
    must33((string)Clubs::nextDue($g,$later,['101'])['chess_player_id']==='101','priority retries after cooldown');
    must33(Clubs::observe($g,$p,200,payload33('promote-to-king'),'promote-to-king',$later),'replacement snapshot');
    must33(Clubs::opponent(Clubs::forPlayer($g,'101',$later),'rivals')===false,'leaving opponent clears prior relation atomically');
    must33(!Clubs::observe($g,$p,200,payload33('promote-to-king','rivals'),'promote-to-king',$now),'out-of-order response cannot overwrite newer snapshot');
    foreach([['clubs'=>[]],['clubs'=>[['@id'=>'https://evil.invalid/club/rivals']]],['clubs'=>[['@id'=>'https://api.chess.com/pub/club/promote-to-king'],['name'=>'Incomplete']]]] as $bad)must33(Clubs::parse($bad,'promote-to-king')===null,'malformed/partial list rejected');
    must33(!Clubs::observe($g,$p,200,['clubs'=>[]],'promote-to-king',$later+1),'conflicting own membership not accepted');
    must33(Clubs::forPlayer($g,'101',$later+1)['checked_at']===$later,'invalid response cannot advance successful timestamp');
    $g->exec("UPDATE p2k_g_players SET username='Renamed',username_key='renamed' WHERE chess_player_id='101'");
    must33(Clubs::forUsername($g,'Renamed',$later+1)['fresh']&&!Clubs::forUsername($g,'Alpha',$later+1)['fresh'],'stable ID survives rename without reusing name');
    must33(!Clubs::observe($g,$p,200,payload33('promote-to-king','rivals'),'promote-to-king',$later+2),'old username request rejected');
    must33((string)$g->query("SELECT stats_checked_at FROM p2k_g_players WHERE chess_player_id='101'")->fetchColumn()==='2026-12-01 00:00:00','rating freshness unchanged');
    $coverage=Clubs::coverage($g,$later+1);
    must33((int)$coverage['members']===3&&(int)$coverage['fresh']===1&&(int)$coverage['missing']===2&&(int)$coverage['identity_pending']===1,'coverage diagnostics');
}
$g=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$g->exec('CREATE TABLE p2k_g_players(id INT PRIMARY KEY,chess_player_id TEXT UNIQUE,username TEXT,username_key TEXT,current_member INT,account_status TEXT,joined_epoch INT,stats_checked_at TEXT)');
fixtureClubSchema($g);acquisition33($g,$now);
echo "PASS G3.3 SQLite membership acquisition, indexed reads, tri-state, 72h, priority, cooldown, atomic replacement, stable identity, independent ratings and coverage\n";
if(getenv('P2K_TEST_CLUB_MYSQL_DSN')){
    $maria=new PDO(getenv('P2K_TEST_CLUB_MYSQL_DSN'),'root','fixture-password',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    $sql=file_get_contents(dirname(__DIR__).'/server/team-points-green/sql/core-schema.sql');
    foreach(['p2k_g_players','p2k_g_player_club_snapshots','p2k_g_player_clubs'] as $table){
        must33(preg_match('/CREATE TABLE IF NOT EXISTS '.preg_quote($table,'/').' \([^;]+;/s',$sql,$match)===1,'real additive schema '.$table);
        $maria->exec($match[0]);$maria->exec($match[0]); // idempotent physical migration
    }
    acquisition33($maria,$now);
    echo "PASS G3.3 real MariaDB schema, atomic membership acquisition and indexed readers\n";
}
// Existing canonical fixture retains a genuinely competitive match.
$db->exec("INSERT INTO p2k_g_player_clubs VALUES('123','opponent-201')");
foreach([false,true] as $manual){
    $result=Simulation::run($row,$db,$now,null,$manual);
    $by=array_column($result['diagnostics'],null,'matchId');
    must33($by[201]['state']==='excluded'&&in_array('Member of opposing club',$by[201]['reasons'],true),'PRA opponent exclusion including critical');
    must33(!in_array('201',array_column($result['matches'],'matchId'),true),'no email recommendation');
}
$public=Radar::catalog($db,Registry::CLUB,'alpha',$now);
$d=array_column($public['details'],null,'matchId')[201];
must33(!$d['recruitmentNeed']['eligible']&&!$d['recruitmentNeed']['priority']&&$d['recruitmentNeed']['reasonCode']==='opponent_membership','Radar same exclusion');
$legacy=Radar::batch($db,Registry::CLUB,[201],'alpha',$now);
must33(!$legacy['rows'][0]['verified']&&!$legacy['rows'][0]['recruitmentNeed']['eligible'],'legacy Radar cannot bypass membership');
must33(Radar::catalog($db,Registry::CLUB,'',$now)['details'][0]['verified'],'general unpersonalized Radar unaffected');
$db->exec("DELETE FROM p2k_g_player_clubs WHERE chess_player_id='123' AND club_slug='opponent-201'");
$db->prepare("UPDATE p2k_g_player_club_snapshots SET checked_at=? WHERE chess_player_id='123'")->execute([$now-259201]);
$stale=Simulation::run($row,$db,$now);
must33(!$stale['matches']&&$stale['counts']['provisional']>0&&!$stale['context']['clubMembershipFresh'],'PRA cold/stale data deferred');
$public=Radar::catalog($db,Registry::CLUB,'alpha',$now);
must33($public['membershipFresh']===false,'catalog readable with stale memberships');
foreach($public['details'] as $d)must33(!$d['recruitmentNeed']['eligible'],'stale personalized Radar not eligible');
$tmp=sys_get_temp_dir().'/pra-g33-'.bin2hex(random_bytes(6));mkdir($tmp,0700);mkdir($tmp.'/web',0700);
try{
    $s=Registry::initialize($tmp.'/web');$s->setEnrollment(true,'admin');
    $s->save('@pid:123',['frequency'=>'daily','critical'=>'1','category'=>'all','variants'=>['standard','chess960'],'all_times'=>true,'timezone'=>'Asia/Tokyo','consent'=>'1','email'=>'member@example.invalid','revision'=>'0'],'alpha');
    $private=new PDO('sqlite:'.Registry::privateRoot($tmp.'/web').'/registry/subscriptions.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $private->exec("UPDATE subscriptions SET status='active',consented_at='2026-12-01T00:00:00Z'");
    must33(Registry::membershipRefreshPriorityIds($tmp.'/web')===['123'],'read-only active subscriber priority hints');
    $p=new Planner($s,$db);$l=$p->ledger();$id=$p->start('digest',[],'','scheduler',$now);
    $r=$p->step($id,$now,microtime(true)+5);
    $a=$l->digestAssessments(['@pid:123'])['@pid:123'];
    must33($r['status']==='completed'&&$l->counts($id)===[]&&$a['outcome']==='deferred'&&str_starts_with($a['rating_signature'],'clubs:'),'missing membership does not consume digest slot');
    must33($p->dueScan($now+1,microtime(true)+5)['due']===0,'unchanged stale snapshot no repeated planning');
    fixtureClubSeed($db,$now+1);$p=new Planner($s,$db);
    must33($p->dueScan($now+1,microtime(true)+5)['due']===1,'new Green snapshot wakes deferred digest');
    $id=$p->start('digest',[],'','scheduler',$now+1);$p->step($id,$now+1,microtime(true)+5);
    must33(($l->counts($id)['planned']??0)===1,'same eligible local slot planned after membership refresh');
    echo "PASS G3.3 critical and digest exclusion, personalized and legacy Radar parity, no-slot deferral and change-aware resumption\n";
}finally{clean33($tmp);}
