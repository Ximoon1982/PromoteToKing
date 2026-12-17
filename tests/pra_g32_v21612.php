<?php
declare(strict_types=1);
use P2K\EmailAlerts\{Registry,Planner};
require dirname(__DIR__).'/server/emailalerts/src/Registry.php';
require dirname(__DIR__).'/server/emailalerts/src/Planner.php';
function must32(bool $ok,string $m):void{if(!$ok)throw new RuntimeException('FAIL G3.2 '.$m);}
function clean32(string $p):void{if(is_dir($p)){foreach(array_diff(scandir($p),['.','..']) as $n)clean32($p.'/'.$n);rmdir($p);}else unlink($p);}
$tmp=sys_get_temp_dir().'/pra-g32-'.bin2hex(random_bytes(6));mkdir($tmp,0700);mkdir($tmp.'/web',0700);
try{
    $s=Registry::initialize($tmp.'/web');$s->setEnrollment(true,'admin');
    $l=$s->planning();$d=$s->sender();
    $db=new PDO('sqlite:'.Registry::privateRoot($tmp.'/web').'/registry/subscriptions.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $oldDue=strtotime('2026-12-16 21:00 UTC');$newDue=strtotime('2026-12-17 00:00 UTC');$date='2026-12-17';
    $prefs=['frequency'=>'daily','critical'=>'1','category'=>'all','variants'=>['standard'],'all_times'=>true,'timezone'=>'Australia/Sydney','consent'=>'1','email'=>'member@example.invalid','revision'=>'0'];
    $d->setMode('digest','production',[],'admin',$oldDue-86400);
    $make=function(string $key,int $rev,string $slot,int $due,string $status='planned')use($l){
        $run=$l->begin('digest',[],'','scheduler',$due+10);
        $l->commitBatch($run,'',$key,[['record_key'=>$key,'revision'=>$rev,'slot'=>$slot,'due'=>$due,'status'=>$status,'matches'=>$status==='empty'?[]:[['matchId'=>'900','name'=>'Fixture']],'reason'=>'fixture','dedupe'=>$key.'|'.$slot]],0,0,true,$due+10);
        return [$run,$l->plans($run)[0]??null];
    };
    foreach(['never_admitted','queued','accepted','sending','not_confirmed','empty','manual_cancel','reservation'] as $i=>$case){
        $key='@pid:'.(1000+$i);$name='case'.$i;
        $s->save($key,$prefs,$name);
        $db->prepare("UPDATE subscriptions SET status='active',consented_at='2026-12-01T00:00:00Z' WHERE username=?")->execute([$key]);
        $row=$s->own($key);
        [$run,$plan]=$make($key,$row['revision'],'daily:'.$date,$oldDue,$case==='empty'?'empty':'planned');
        must32($plan!==null,'old plan '.$case);
        $id=(int)$plan['id'];
        if(in_array($case,['queued','accepted','sending','not_confirmed','reservation'],true)){
            $d->refresh($oldDue+11);
            if(in_array($case,['accepted','sending','not_confirmed'],true)){
                must32($d->claim($id,$plan['matches'],$oldDue+12,0),'actual claim '.$case);
                if($case!=='sending')$d->finish($id,$case==='accepted',$oldDue+13);
            }elseif($case==='reservation'){
                $db->prepare('INSERT INTO pra_sender_matches(record_key,match_id,plan_id,attempted) VALUES(?,?,?,?)')->execute([$key,'900',$id,$oldDue+12]);
            }
        }
        if($case==='manual_cancel')$l->cancel($run,'admin',$oldDue+20);
        $s->save($key,array_replace($prefs,['revision'=>(string)$row['revision'],'email'=>'','timezone'=>'Australia/Perth']),$name,'configure');
        $db->prepare('UPDATE subscriptions SET consented_at=? WHERE username=?')->execute([gmdate(DATE_ATOM,$oldDue+60),$key]);
        $row=$s->own($key);$slot=Planner::slot($row,$newDue+10);
        must32($slot&&$slot['due']===$newDue,'corrected Perth due');
        must32($l->hasDigestSlot($key,$slot['key'],false,$oldDue,$row['revision']),'same or earlier due blocked');
        $allow=in_array($case,['never_admitted','queued'],true);
        must32($l->hasDigestSlot($key,$slot['key'],false,$newDue,$row['revision'])!==$allow,'slot eligibility '.$case);
        $next=Planner::nextUnconsumedDue($row,$newDue-1,$l);
        must32($next===($allow?$newDue:$newDue+86400),'next unconsumed display '.$case);
        [$newRun,$replacement]=$make($key,$row['revision'],$slot['key'],$newDue);
        must32(($replacement!==null)===$allow,'atomic commit '.$case);
        if($allow){
            $old=$l->plan($run,$id);
            must32($old['status']==='cancelled'&&$old['dedupe']===null,'cancelled history preserved');
            must32($l->hasDigestSlot($key,'custom:'.$date,false,$newDue+3600,$row['revision']+1),'replacement consumes across presets');
        }
    }
    $row['consented_at']=gmdate(DATE_ATOM,$newDue+60);
    must32(Planner::slot($row,$newDue+90)===null,'no retroactive slot');
    echo "PASS G3.2 cancelled pre-transport slot replacement, atomic cross-preset dedupe, accepted/ambiguous/in-flight/empty/manual-cancel/reservation protection, next due and no catch-up\n";
}finally{clean32($tmp);}
