<?php
declare(strict_types=1);
require_once __DIR__.'/../server/team-points/src/ApiException.php';
require_once __DIR__.'/../server/shared/FilesystemCache.php';
require_once __DIR__.'/../server/team-points/src/ClubReports/ReportPeriod.php';
require_once __DIR__.'/../server/team-points/src/ClubReports/PublicationContent.php';
require_once __DIR__.'/../server/team-points/src/ClubReports/ReportStore.php';
require_once __DIR__.'/../server/team-points/src/ClubReports/ReportDataService.php';
use P2K\TeamPoints\ClubReports\{ReportPeriod,ReportStore};
function check(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
$p=ReportPeriod::make('monthly',2024,2);check($p['start']==='2024-02-01'&&$p['end']==='2024-02-29','Leap month');check(ReportPeriod::exclusive($p)==='2024-03-01 00:00:00','Exclusive end');check(!ReportPeriod::contains($p,'2024-03-01'),'Date range');
$q=ReportPeriod::make('quarterly',2024,4);check($q['start']==='2024-10-01'&&$q['end']==='2024-12-31','Quarter');check(ReportPeriod::make('annual',2024,1)['end']==='2024-12-31','Annual');
check(ReportPeriod::previous(ReportPeriod::make('monthly',2024,1))['start']==='2023-12-01','Previous calendar period');
check(\P2K\TeamPoints\ClubReports\ReportDataService::leagueOutcomeKey('loss')==='losses','League losses');
check(\P2K\TeamPoints\ClubReports\ReportDataService::leagueOutcomeKey('unknown')===null,'Unknown result');
$preview=ReportStore::template($p,'all');check($preview['eligibility']==='all','Pure preview template');
$legacy=$preview;foreach(['daily-promotions','live-promotions'] as $k){unset($legacy['sections'][$k]);$legacy['order']=array_values(array_diff($legacy['order'],[$k]));}
$legacy['sections']['opening']['note']='Keep original';$up=ReportStore::upgrade($legacy);check($up['sections']['opening']['note']==='Keep original'&&$up['sections']['daily-promotions']['state']==='pending'&&$up['order']===array_keys(ReportStore::SECTIONS),'Upgrade old reports preserves content and inserts promotions');check(ReportStore::upgrade($up)===$up,'Upgrade idempotent');
$dir=sys_get_temp_dir().'/p2k-crg-'.bin2hex(random_bytes(8));$store=new ReportStore($dir);
try{
 $r=$store->create($p,'current');check($r['revision']===1&&count($store->listing())===1,'Create/list');
 check($r['sections']['opening']['note']==='Promoters!','Editorial default');
 $r=$store->change($r['id'],1,fn($r)=>ReportStore::edit($r,['title'=>'New title','sections'=>['opening'=>['note'=>'<script>escaped in DOM</script>']]]));
 check($r['revision']===2&&$store->get($r['id'])['title']==='New title','Persist revision');
 try{$store->change($r['id'],1,fn($r)=>$r);throw new RuntimeException('Missing conflict');}catch(\P2K\TeamPoints\ApiException $e){check($e->httpStatus===409,'Conflict code');}
 try{$store->get('../x');throw new RuntimeException('Invalid path accepted');}catch(InvalidArgumentException){}
 $r=$store->change($r['id'],2,function($r){$r['sections']['daily']['state']='ready';$r['sections']['daily']['data']=['rows'=>[1,2]];return $r;});
 check($r['sections']['opening']['note']==='<script>escaped in DOM</script>','Generation preserves edits');
 check(is_file($dir.'/.htaccess'),'Protected store');
 $prior=ReportPeriod::make('monthly',2024,1);$pr=$store->create($prior,'current');
 $pr=$store->change($pr['id'],1,fn($r)=>ReportStore::edit($r,['sections'=>['objectives'=>['note'=>'Win 10 matches']]]));
 $next=$store->create($p,'all');check(str_contains($next['sections']['review']['note'],'Win 10 matches'),'Carry forward prior objectives');
 echo "PASS: periods, report persistence, revision conflict, path validation, checkpoint isolation\n";
}finally{foreach(scandir($dir)?:[] as $name)if(!in_array($name,['.','..'],true))unlink($dir.'/'.$name);rmdir($dir);}
