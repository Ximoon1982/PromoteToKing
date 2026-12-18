<?php
declare(strict_types=1);
namespace P2K\EmailAlerts;
require_once __DIR__.'/MemberReason.php';

/** Pure message content; no address, network, token issuance, queue or transport access. */
final class MessageRenderer
{
    public const MANAGE='https://www.promotetoking.org/emailalerts/';
    public const LOGO='https://www.promotetoking.org/assets/images/p2k-logo.jpg';
    private static function h(string $s):string{return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    public static function logo(string $url):string
    {
        $p=parse_url($url);
        return is_array($p)&&($p['scheme']??'')==='https'&&in_array(strtolower($p['host']??''),['images.chesscomfiles.com','images.chess.com'],true)&&!isset($p['user'])&&!isset($p['pass'])&&!isset($p['port'])&&!preg_match('/[\x00-\x20\x7f]/',$url)?$url:'';
    }
    private static function facts(array $m):array
    {
        $out=[];
        if(!empty($m['category']))$out[]='Match type: '.ucfirst((string)$m['category']);
        if(!empty($m['variantLabel']))$out[]='Variant: '.$m['variantLabel'];
        $time=(string)($m['timeControlLabel']??'');
        if(preg_match('~^([0-9]+(?:\.[0-9]+)?) d/m$~D',$time,$v))$time=$v[1].((float)$v[1]===1.0?' day per move':' days per move');
        if($time!=='')$out[]='Time control: '.$time;
        $rating=(string)($m['ratingRangeLabel']??'');
        if($rating==='Open rating')$rating='Open — no restriction';
        elseif(preg_match('/^([0-9]+)\+$/D',$rating,$v))$rating=$v[1].' and above';
        if($rating!=='')$out[]='Rating range: '.$rating;
        return $out;
    }
    public static function render(string $kind,string $username,array $matches,string $note='',array $logos=[],?string $unsubscribe=null,bool $brand=true):array
    {
        $title=match($kind){'daily'=>'Your daily recruitment digest','weekly'=>'Your weekly recruitment digest','custom'=>'Your recruitment digest','critical'=>'Critical match call',default=>throw new \InvalidArgumentException('Unknown message type.')};
        if(!$matches)throw new \InvalidArgumentException('No qualifying matches to render.');
        if($unsubscribe!==null&&!preg_match('~^https://www\.promotetoking\.org/(?:api/)?emailalerts/\?unsubscribe=1#unsubscribe=[a-f0-9]{64}$~D',$unsubscribe))throw new \InvalidArgumentException('Invalid unsubscribe link.');
        $subject='Promote to King — '.$title;
        $intro=$kind==='critical'?'Your club needs your help in the following selected matches.':'Here are the upcoming matches where your participation could make a difference.';
        $e=[self::class,'h'];
        $text=$subject."\n\nHello ".$username."!\n\n".$intro."\n";
        $html='<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'.$e($subject).'</title></head><body style="margin:0;background:#ffffff;color:#28231e;font:16px/1.5 Arial,sans-serif"><table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="width:100%;background:#ffffff"><tr><td style="padding:8px"><table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="width:100%;background:#ffffff;border:1px solid #d8d0c4"><tr><td style="background:#142437;color:#ffffff;padding:12px;border-bottom:4px solid #d5a94b"><table role="presentation" width="100%" cellspacing="0" cellpadding="0"><tr>'.($brand?'<td width="60" valign="middle"><img src="'.self::LOGO.'" width="48" height="48" alt="Promote to King" style="display:block;border-radius:6px;border:0"></td>':'').'<td valign="middle"><p style="margin:0;color:#f2d18a;font-size:19px;font-weight:bold;line-height:1.3">Promote to King</p><p style="margin:2px 0 0;color:#ffffff;font-size:13px;line-height:1.4">More than a game, more than a club.</p></td></tr></table></td></tr><tr><td style="padding:14px"><h1 style="font-size:23px;margin:0 0 14px;color:#142437">'.$e($title).'</h1><p>Hello '.$e($username).'!</p><p>'.$e($intro).'</p>';
        if($kind==='critical'&&$note!==''){
            $text.="\nMessage from your administrators:\n".$note."\n";
            $html.='<div style="padding:12px;background:#fff4d8;border-left:4px solid #d5a94b"><strong>Message from your administrators</strong><p style="margin:8px 0 0">'.nl2br($e($note),false).'</p></div>';
        }
        foreach($matches as $m){
            $id=(string)($m['matchId']??'');
            if(!preg_match('/^[1-9][0-9]{0,18}$/D',$id))throw new \InvalidArgumentException('Invalid planned match.');
            $name=(string)($m['name']??'Match #'.$id);$opponent=(string)($m['opponentName']??'');
            $date=preg_replace('/\b(\d{2}:\d{2}):\d{2}\b/','$1',(string)($m['localTime']??'Start time unavailable'));$reason=MemberReason::describe($m,$kind==='critical');
            $facts=self::facts($m);
            $url='https://www.chess.com/club/matches/'.$id;$logo=self::logo((string)($logos[$id]??''));
            $text.="\n".$name."\n".($opponent!==''?'Opponent: '.$opponent."\n":'').'Starts: '.$date."\n".($facts?implode("\n",$facts)."\n":'').'Why you are needed: '.$reason."\nJoin match: ".$url."\n";
            $html.='<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="width:100%;margin:16px 0;border:1px solid #d8d0c4;border-radius:8px"><tr><td style="padding:12px"><table role="presentation" width="100%" cellspacing="0" cellpadding="0"><tr><td valign="top" style="overflow-wrap:anywhere;word-break:break-word"><h2 style="font-size:17px;color:#142437;margin:0 0 8px">'.$e($name).'</h2>'.($opponent!==''?'<p style="margin:0 0 6px">'.$e($opponent).'</p>':'').'</td>'.($logo!==''?'<td width="56" valign="top" align="right" style="padding-left:8px"><img src="'.$e($logo).'" width="44" height="44" alt="" style="display:block;width:44px;height:44px;border:0"></td>':'').'</tr></table><p style="margin:0 0 6px;color:#665d50;font-size:14px"><strong>Starts:</strong> '.$e($date).'</p>'.($facts?'<p style="margin:0 0 8px;color:#665d50;font-size:14px">'.implode('<br>',array_map($e,$facts)).'</p>':'').'<p><strong>Why you are needed:</strong> '.$e($reason).'</p><table role="presentation" cellspacing="0" cellpadding="0"><tr><td bgcolor="#142437" style="border-radius:5px"><a href="'.$url.'" style="display:inline-block;background:#142437;color:#ffffff;text-decoration:none;padding:10px 16px;border-radius:5px;font-weight:bold">Join match</a></td></tr></table></td></tr></table>';
        }
        $footer='Manage your recruitment alerts, or unsubscribe without signing in.';
        $text.="\nFind more matches at https://www.promotetoking.org/\n\nMore than a game, more than a club.\n".$footer."\n".self::MANAGE."\n".($unsubscribe!==null?"Unsubscribe: ".$unsubscribe."\n":"Unsubscribe: available in the delivered email.\n");
        $linkStyle='color:#61450d;text-decoration:underline!important;font-weight:600;line-height:1.5';
        $html.='</td></tr><tr><td style="background:#eee9df;border-top:1px solid #d8d0c4;padding:18px;color:#665d50;font-size:13px"><p style="margin:0 0 10px"><a href="https://www.promotetoking.org/" style="'.$linkStyle.'"><u>Visit Promote to King</u></a></p><p style="margin:0 0 10px"><a href="'.self::MANAGE.'" style="'.$linkStyle.'"><u>Manage recruitment alert preferences</u></a></p><p style="margin:0 0 4px">'.($unsubscribe!==null?'<a href="'.$e($unsubscribe).'" style="'.$linkStyle.'"><u>Unsubscribe from recruitment emails</u></a>':'<span style="'.$linkStyle.'"><u>Unsubscribe from recruitment emails</u></span> <small>(available in delivered email)</small>').'</p></td></tr></table></td></tr></table></body></html>';
        return ['subject'=>$subject,'html'=>$html,'text'=>$text];
    }
}
