<?php
declare(strict_types=1);
use P2K\Green\{GreenRepository,RegistrationRoster};
require dirname(__DIR__).'/server/team-points-green/src/GreenRepository.php';
// Exercise actual storeMatch's SQL boundary without writing any real database.
final class RecordingPDO extends PDO
{
    public array $calls=[];
    public function __construct(){}
    public function prepare(string $query,array $options=[]):PDOStatement|false{return new RecordingStatement($this,$query);}
}
final class RecordingStatement extends PDOStatement
{
    public function __construct(private RecordingPDO $db,private string $sql){}
    public function execute(?array $params=null):bool{$this->db->calls[]=[$this->sql,$params??[]];return true;}
    public function fetch(int $mode=PDO::FETCH_DEFAULT,int $cursorOrientation=PDO::FETCH_ORI_NEXT,int $cursorOffset=0):mixed{return false;}
    public function rowCount():int{return 1;}
}
function mustR(bool $ok,string $why):void{if(!$ok)throw new RuntimeException('FAIL roster '.$why);}
function runR(array $payload):array{
 $db=new RecordingPDO();$repo=new GreenRepository($db,$db,'promote-to-king');
 (new ReflectionProperty($repo,'gqacSchemaReady'))->setValue($repo,true);
 $repo->storeMatch(5012772,$payload);return $db->calls;
}
function callsR(array $calls,string $sql):array{return array_values(array_filter($calls,fn($c)=>str_starts_with($c[0],$sql)));}
$players=fn($n,$prefix)=>array_map(fn($i)=>['username'=>$prefix.$i,'rating'=>1200+$i],range(1,$n));
$payload=['status'=>'registration','boards'=>10,'settings'=>['time_class'=>'daily','rules'=>'chess','min_team_players'=>1],
 'teams'=>[['url'=>'https://www.chess.com/club/promote-to-king','players'=>$players(10,'p')],['url'=>'https://www.chess.com/club/philippine-club-international','players'=>$players(14,'q')]]];
foreach([10,0] as $n){
 $p=array_replace($payload,['boards'=>$n]);$calls=runR($p);
 $rows=callsR($calls,'INSERT INTO p2k_g_match_players(');$boards=callsR($calls,'INSERT INTO p2k_g_boards(');
 $proof=callsR($calls,'UPDATE p2k_g_matches SET registration_roster_hash=?');
 mustR(count($rows)===24&&count($boards)===$n&&count($proof)===1,'full registration and physical board separation');
 mustR(count(array_filter($rows,fn($r)=>$r[1][4]===null))===(24-2*$n),'unpaired rows have no board');
 mustR($proof[0][1][0]===RegistrationRoster::signature(RegistrationRoster::observe($p['teams'][0],$p['teams'][1],$n)),'writer attests the source rows');
 mustR(!callsR($calls,'DELETE FROM p2k_g_match_players WHERE match_id=? AND (board_no IS NULL'),'registration not trimmed');
}
$bad=$payload;unset($bad['teams'][1]['players']);$calls=runR($bad);
mustR(!callsR($calls,'INSERT INTO p2k_g_match_players(')&&!callsR($calls,'UPDATE p2k_g_matches SET registration_roster_hash=?'),'missing side cannot publish evidence');
$empty=$payload;$empty['boards']=0;$empty['teams'][0]['players']=[];$empty['teams'][1]['players']=[];$calls=runR($empty);
mustR(count(callsR($calls,'DELETE FROM p2k_g_match_players WHERE match_id=?'))===1&&count(callsR($calls,'UPDATE p2k_g_matches SET registration_roster_hash=?'))===1,'explicit empty snapshot replaces prior registration');
$started=$payload;$started['status']='in_progress';$started['teams'][1]['players']=array_slice($started['teams'][1]['players'],0,10);$calls=runR($started);
mustR(count(callsR($calls,'INSERT INTO p2k_g_match_players('))===20&&count(callsR($calls,'DELETE FROM p2k_g_match_players WHERE match_id=? AND (board_no IS NULL'))===1&&!callsR($calls,'UPDATE p2k_g_matches SET registration_roster_hash=?'),'started transition trims reserves and does not attest a registration');
echo "PASS actual Green storeMatch SQL boundary: 10/14 registration, zero boards, malformed and empty rosters, start transition\n";
