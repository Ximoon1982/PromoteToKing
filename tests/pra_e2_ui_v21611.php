<?php
declare(strict_types=1);
use P2K\EmailAlerts\Registry;
require dirname(__DIR__).'/server/emailalerts/src/Registry.php';
function mustUI(bool $ok,string $why):void{if(!$ok)throw new RuntimeException('FAIL UI '.$why);}
function cleanUI(string $p):void{if(is_dir($p)){foreach(array_diff(scandir($p),['.','..']) as $n)cleanUI($p.'/'.$n);rmdir($p);}else unlink($p);}
$tmp=sys_get_temp_dir().'/pra-ui-'.bin2hex(random_bytes(6));mkdir($tmp,0700);mkdir($tmp.'/web',0700);
try{
 $s=Registry::initialize($tmp.'/web');$s->setEnrollment(true,'admin');$ledger=$s->planning();$now=time();
 $p=['frequency'=>'weekly','category'=>'all','variants'=>['standard'],'all_times'=>true,'timezone'=>'UTC','consent'=>'1','email'=>'fixture@example.invalid','revision'=>'0'];
 $items=[];$diagnostics=[];
 for($i=1;$i<=23;$i++){
  $name=sprintf('member%02d',$i);$row=$s->save('@pid:'.(1000+$i),$p,$name);
  $items[]=['record_key'=>$row['record_key'],'revision'=>$row['revision'],'slot'=>null,'due'=>$now,'status'=>'preview_pending','matches'=>[['matchId'=>'900','name'=>'Fixture']],'reason'=>'Fixture','dedupe'=>null];
  $diagnostics[]=['record_key'=>$row['record_key'],'revision'=>$row['revision'],'reason'=>'Fixture','details'=>[['matchId'=>'900','name'=>'Fixture','reasons'=>['Fixture']]]];
 }
 for($i=1;$i<=23;$i++)$ledger->begin('digest_preview',[],'','admin',$now+$i);
 $id=$ledger->begin('critical',['900'],'','admin',$now,['900'=>'Fixture']);
 mustUI($ledger->commitBatch($id,'','done',$items,0,0,true,$now,$diagnostics),'real planning batch');
 // Add only fixture planning events using the actual schema, without modifying plans.
 $db=new PDO('sqlite:'.Registry::privateRoot($tmp.'/web').'/registry/subscriptions.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
 $q=$db->prepare('INSERT INTO pra_plan_events(run_id,at,actor,kind) VALUES(?,?,?,?)');
 for($i=1;$i<=21;$i++)$q->execute([$id,$now+$i,'admin','fixture_'.$i]);
 foreach(['runs'=>24,'plans'=>23,'diagnostics'=>23,'events'=>23] as $kind=>$total){
   $a=$ledger->adminPage($kind,1,$id);$b=$ledger->adminPage($kind,2,$id);$c=$ledger->adminPage($kind,99,$id);
   mustUI($a['total']===$total&&$a['page']===1&&count($a['rows'])===10&&count($b['rows'])===10&&$c['page']===3&&count($c['rows'])===$total-20,'10 per page with last-page clamping '.$kind);
   $key=$kind==='events'?'kind':'id';
   $ids=array_merge(array_column($a['rows'],$key),array_column($b['rows'],$key),array_column($c['rows'],$key));
   mustUI(count(array_unique($ids))===$total,'no duplicate or missing rows '.$kind);
 }
 mustUI($ledger->adminPage('digest_runs',1)['total']===23&&$ledger->adminPage('critical_runs',1)['total']===1,'separate digest and critical history');
 mustUI(count($ledger->plans($id,0,50))===23&&count($ledger->campaignDiagnostics($id,0,50))===23,'worker batch unchanged');
 $a=$s->list('member',1,10);$b=$s->list('member',2,10);$c=$s->list('member',3,10);
 mustUI($a['total']===23&&count($a['rows'])===10&&count($b['rows'])===10&&count($c['rows'])===3,'registry pages');
 for($i=1;$i<=22;$i++)$s->save('@pid:1001',array_replace($p,['revision'=>(string)$i,'email'=>'','frequency'=>$i%2?'daily':'weekly']),'member01');
 $a=$s->historyPage('@pid:1001',1);$b=$s->historyPage('@pid:1001',2);$c=$s->historyPage('@pid:1001',99);
 mustUI($a['total']===23&&count($a['rows'])===10&&count($b['rows'])===10&&count($c['rows'])===3&&$c['page']===3,'history pages');
 mustUI(count(array_unique(array_merge(array_column($a['rows'],'id'),array_column($b['rows'],'id'),array_column($c['rows'],'id'))))===23,'complete consent history');
 mustUI(!Registry::diagnostics($tmp.'/web')['delivery_enabled'],'recruitment disabled');
 echo "PASS E2 UI 10-entry database pages, 23+ entries retained, clamped last page, consent history, independent planning worker batches\n";
}finally{cleanUI($tmp);}
