<?php
declare(strict_types=1);
use P2K\EmailAlerts\{Registry,DigestSimulator,VerificationWorker};
use P2K\Green\{AttestedObservations,PlayerClubMemberships,GreenRepository};
require __DIR__.'/pra_g34_digest_simulator.php';
require_once dirname(__DIR__).'/server/team-points-green/src/AttestedObservations.php';
require_once dirname(__DIR__).'/server/emailalerts/src/VerificationWorker.php';
function must35(bool $ok,string $why):void{if(!$ok)throw new RuntimeException('G3.5 '.$why);}
$now=time();
$entry=['status_code'=>200,'consumer'=>'oauth-attested-v2917:'.$now,'_fetched_epoch'=>$now,'body_json'=>'{"clubs":[{"@id":"https://api.chess.com/pub/club/promote-to-king"}]}'];
must35(AttestedObservations::trusted($entry,$now)!==null,'trusted cache accepted');
must35(AttestedObservations::trusted(array_replace($entry,['consumer'=>'browser']),$now)===null,'untrusted rejected');
must35(AttestedObservations::trusted(array_replace($entry,['consumer'=>'oauth-attested-v2917:'.($now-121)]),$now)===null,'old acquisition rejected even if recently stored');
must35(AttestedObservations::resource('https://evil.test/pub/player/alpha/clubs',Registry::CLUB)===null,'foreign URL rejected');
$repo=new GreenRepository($db,$db,Registry::CLUB);
$url='https://api.chess.com/pub/player/alpha/clubs';
$target=AttestedObservations::resource($url,Registry::CLUB);
$observed=AttestedObservations::trusted($entry,$now);
$r=AttestedObservations::apply($repo,$target,$url,$observed);
must35($r['accepted'],'attested club data accepted');
must35(!AttestedObservations::apply($repo,$target,$url,$observed)['accepted'],'replay rejected');
must35(PlayerClubMemberships::forUsername($db,'alpha',$now)['fresh'],'attested refresh persisted');
must35(str_contains(file_get_contents(dirname(__DIR__).'/server/team-points-green/src/GreenWorker.php'),'VerificationWorker::activeReleaseRoot()'),'HTTP worker uses active-release identity guard');
echo "PASS G3.5 attested club observations, replay/age rejection and HTTP priority routing\n";
