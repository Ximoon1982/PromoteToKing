<?php
declare(strict_types=1);
// Fast deterministic tests using real application logic and isolated SQLite data.
$src=dirname(__DIR__).'/server/team-points/src';
foreach(['CareerProgression','AchievementCatalog','AchievementArtwork','SqlReadGateway','ClubIntelligenceService'] as $name) require_once $src.'/'.$name.'.php';
use P2K\TeamPoints\{CareerProgression,ClubIntelligenceService};
function must(bool $ok,string $m):void{if(!$ok)throw new RuntimeException($m);}
function epoch(string $at):int{return (new DateTimeImmutable($at,new DateTimeZone('UTC')))->getTimestamp();}
function fixture(?string $date,int $current=1):array{return ['joined_at'=>$date,'first_seen_at'=>'2026-08-15 12:47:04','current_member'=>$current];}
foreach(['UTC','Europe/Paris','America/New_York'] as $zone){
    date_default_timezone_set($zone);
    $before=CareerProgression::seniorityProgress(fixture('2024-01-01 10:51:41'),epoch('2027-01-01 10:51:40'));
    $after=CareerProgression::seniorityProgress(fixture('2024-01-01 10:51:41'),epoch('2027-01-01 10:51:41'));
    must($before['seniority-3y']===['current'=>1095,'target'=>1096,'earned_at'=>null],'One second before exact anniversary');
    must($after['seniority-3y']===['current'=>1096,'target'=>1096,'earned_at'=>'2027-01-01 10:51:41'],'Three-year exact start date');
    must($after['seniority-2y']['earned_at']==='2026-01-01 10:51:41','Two-year threshold');
    must($after['seniority-3m']['earned_at']==='2024-04-01 10:51:41','No DST shift');
    must($after['seniority-5y']['earned_at']===null,'Five-year threshold not due');
    $leap=CareerProgression::seniorityProgress(fixture('2024-02-29 12:00:00'),epoch('2025-02-28 12:00:00'));
    must($leap['seniority-1y']['earned_at']==='2025-02-28 12:00:00','Leap-day anniversary clamps');
    $end=CareerProgression::seniorityProgress(fixture('2025-01-31 16:00:00'),epoch('2025-04-30 16:00:00'));
    must($end['seniority-1m']['earned_at']==='2025-02-28 16:00:00'&&$end['seniority-3m']['earned_at']==='2025-04-30 16:00:00','Month-end thresholds clamp');
}
foreach([null,'','0000-00-00 00:00:00','2024-02-30 10:00:00','2027-01-02 00:00:00','not a date'] as $date)must(CareerProgression::seniorityProgress(fixture($date),epoch('2027-01-01 11:00:00'))===[],'Invalid/unknown/future start cannot unlock');
must(CareerProgression::seniorityProgress(fixture('2024-01-01 00:00:00',0),epoch('2027-01-01 11:00:00'))===[],'Former member cannot reach new milestone');
$rejoin=CareerProgression::seniorityProgress(fixture('2026-12-01 00:00:00'),epoch('2027-01-01 11:00:00'));
must($rejoin['seniority-1m']['earned_at']==='2027-01-01 00:00:00'&&$rejoin['seniority-3y']['earned_at']===null,'Rejoin resets new milestones to current stint');
$core=new PDO('sqlite::memory:');$an=new PDO('sqlite::memory:');
$core->exec('CREATE TABLE p2k_tp_members(club_slug TEXT,username_key TEXT,current_member INT,joined_at TEXT,first_seen_at TEXT)');
$core->exec('CREATE TABLE p2k_miac_canonical_map(club_slug TEXT,username_key TEXT,canonical_username_key TEXT,conflict INT)');
$an->exec('CREATE TABLE p2k_an_achievement_unlocks(club_slug TEXT,username_key TEXT,achievement_key TEXT,earned_at TEXT)');
$put=$core->prepare("INSERT INTO p2k_tp_members VALUES('p2k',?,?,?,'2026-08-15 12:47:04')");
foreach([['founder',1,'2024-01-01 10:51:41'],['rejoined',1,'2026-12-20 10:00:00'],['departed',0,'2020-01-01 00:00:00'],['unknown',1,null],['alias-old',0,'2020-01-01 00:00:00'],['alias-new',1,'2026-12-01 00:00:00'],['fully-awarded',1,'2026-12-01 00:00:00'],['undated-award',1,'2026-12-01 00:00:00']] as $row)$put->execute($row);
$core->exec("INSERT INTO p2k_miac_canonical_map VALUES('p2k','alias-old','alias-new',0)");
$core->exec("INSERT INTO p2k_tp_members VALUES('different-club','wrong-club',1,'2020-01-01 00:00:00','2026-01-01 00:00:00')");
$award=$an->prepare("INSERT INTO p2k_an_achievement_unlocks VALUES('p2k',?,?,?)");
foreach($before as $key=>$v)if($v['earned_at']!==null)$award->execute(['founder',$key,$v['earned_at']]);
$award->execute(['rejoined','seniority-2y','2025-01-01 00:00:00']);
$award->execute(['fully-awarded','seniority-1m','2027-01-01 00:00:00']);
$award->execute(['undated-award','seniority-1m',null]);
$justBefore=epoch('2027-01-01 10:51:40');$at=$justBefore+1;
must(CareerProgression::seniorityDueUsers($core,$an,'p2k',$justBefore)===['alias-new','undated-award'],'Due selector excludes inactive former, old alias, wrong club, missing date, previously awarded, and future milestone');
must(CareerProgression::seniorityDueUsers($core,$an,'p2k',$at)===['alias-new','founder','undated-award'],'Passage of one second alone selects founder');
$rows=CareerProgression::seniorityMembers($core,'p2k',['founder','alias-new']);
must(count($rows)===2&&$rows['alias-new']['username_key']==='alias-new'&&$rows['alias-new']['joined_at']==='2026-12-01 00:00:00','Canonical scope uses current not historic alias');
$award->execute(['founder','seniority-3y','2027-01-01 10:51:41']);
must(CareerProgression::seniorityDueUsers($core,$an,'p2k',$at)===['alias-new','undated-award'],'Next scan skips dated award');
// Same production progress method; inject a relative joining date for stable test regardless of CI clock.
$profile=new ClubIntelligenceService($core,$an,'p2k');
$method=new ReflectionMethod($profile,'achievementProgress');
$join=gmdate('Y-m-d H:i:s',time()-50*86400);
$m=fixture($join)+['username_key'=>'rejoined','matches'=>0,'points'=>0,'games'=>0,'wins'=>0];
$progress=array_column($method->invoke($profile,$m,[]),null,'key');
must(!isset($progress['seniority-2y'])&&$progress['seniority-3y']['current']===50.0,'Existing two-year badge durable; progress reflects new stint, not first observation');
must($progress['seniority-3y']['target']>=1095&&$progress['seniority-3y']['target']<=1096,'Real profile progress uses calendar target');
$m['joined_at']=null;
$progress=array_column($method->invoke($profile,$m,[]),null,'key');
must(!isset($progress['seniority-3y']),'Unknown start hides misleading progress');
echo "PASS J seniority: UTC calendar boundaries, exact three-year case, DST, leap/month ends, rejoin/unknown/departed, canonical roster, due-only selection, durable existing awards and production progress\n";
