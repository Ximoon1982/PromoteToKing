<?php
declare(strict_types=1);
require_once __DIR__.'/../server/team-points/src/CareerProgression.php';
use P2K\TeamPoints\CareerProgression as C;
function must(bool $ok,string $m):void{if(!$ok)throw new RuntimeException($m);}
$cutoff='2027-01-01 10:00:00';
must(C::awardTimeEligible('2027-01-01 09:59:59','match',$cutoff),'Past match eligible');
must(!C::awardTimeEligible('2027-01-01 10:00:01','match',$cutoff),'Future exact match ineligible');
must(C::awardTimeEligible('2027-01-01 12:00:00','mca',$cutoff),'Day-level MCA noon placeholder today');
must(!C::awardTimeEligible('2027-01-02 12:00:00','mca',$cutoff),'Future MCA date excluded');
$r=['event_at'=>'2027-01-02 12:00:00','first_recorded_at'=>'2027-01-01 08:00:00','earned_at_precision'=>'match-time','source_url'=>'https://www.chess.com/club/matches/42'];
must(!C::metaEvidenceEligible($r,$cutoff,true),'Future ledger date cannot propagate even with replay');
$r['event_at']='2027-01-01 09:00:00';
must(!C::metaEvidenceEligible($r,$cutoff,false),'Passing scheduled time is not proof of play');
must(C::metaEvidenceEligible($r,$cutoff,true),'Confirmed real participation now eligible');
$r['first_recorded_at']='2027-01-01 09:30:00';
must(!C::metaEvidenceEligible($r,$cutoff,false,[42=>true]),'Current unstarted source cannot propagate');
must(C::metaEvidenceEligible($r,$cutoff,false),'Genuine historical row eligible');
$r['earned_at_precision']='achievement-threshold';$r['first_recorded_at']='2027-01-01 08:00:00';
must(!C::metaEvidenceEligible($r,$cutoff,false),'Previously prospective meta row cannot count toward collector');
echo "PASS ACH-A exact-time eligibility, MCA day precision, retained prospective and unstarted meta evidence guards\n";
