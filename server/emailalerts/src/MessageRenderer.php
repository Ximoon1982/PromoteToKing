<?php
declare(strict_types=1);
namespace P2K\EmailAlerts;
require_once __DIR__.'/MemberReason.php';

/** Pure message content; no address, network, token issuance, queue or transport access. */
final class MessageRenderer
{
    public const MANAGE='https://www.promotetoking.org/api/emailalerts/';
    public const LOGO='https://www.promotetoking.org/assets/images/p2k-logo.jpg';
    private static function h(string $s):string{return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    public static function logo(string $url):string
    {
        $p=parse_url($url);
        return is_array($p)&&($p['scheme']??'')==='https'&&in_array(strtolower($p['host']??''),['images.chesscomfiles.com','images.chess.com'],true)&&!isset($p['user'])&&!isset($p['pass'])&&!isset($p['port'])&&!preg_match('/[\x00-\x20\x7f]/',$url)?$url:'';
    }
    public static function render(string $kind,string $username,array $matches,string $note='',array $logos=[],?string $unsubscribe=null):array
    {
        $title=match($kind){'daily'=>'Your daily recruitment digest','weekly'=>'Your weekly recruitment digest','critical'=>'Critical match call',default=>throw new \InvalidArgumentException('Unknown message type.')};
        if(!$matches)throw new \InvalidArgumentException('No qualifying matches to render.');
        if($unsubscribe!==null&&!preg_match('~^https://www\.promotetoking\.org/api/emailalerts/\?unsubscribe=1#unsubscribe=[a-f0-9]{64}$~D',$unsubscribe))throw new \InvalidArgumentException('Invalid unsubscribe link.');
        $subject='Promote to King — '.$title;
        $intro=$kind==='critical'?'Your club needs your help in the following selected matches.':'Here are the upcoming matches where your participation could make a difference.';
        $e=[self::class,'h'];
        $text=$subject."\n\nHello ".$username."!\n\n".$intro."\n";
        $html='<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'.$e($subject).'</title></head><body style="margin:0;background:#f4f1eb;color:#28231e;font:16px/1.5 Arial,sans-serif"><table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f4f1eb"><tr><td align="center" style="padding:16px 8px"><table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;background:#fff;border:1px solid #d8d0c4"><tr><td style="background:#142437;color:#fff;padding:22px;border-bottom:4px solid #d5a94b"><img src="'.self::LOGO.'" width="64" height="64" alt="Promote to King" style="vertical-align:middle;border-radius:8px"><p style="margin:10px 0 0;color:#f2d18a;font-size:20px;font-weight:bold">Promote to King</p><p style="margin:0;font-size:13px">More than a game, more than a club.</p></td></tr><tr><td style="padding:20px"><h1 style="font-size:23px;margin:0 0 14px;color:#142437">'.$e($title).'</h1><p>Hello '.$e($username).'!</p><p>'.$e($intro).'</p>';
        if($kind==='critical'&&$note!==''){
            $text.="\nMessage from your administrators:\n".$note."\n";
            $html.='<div style="padding:12px;background:#fff4d8;border-left:4px solid #d5a94b"><strong>Message from your administrators</strong><p style="margin:8px 0 0">'.nl2br($e($note),false).'</p></div>';
        }
        foreach($matches as $m){
            $id=(string)($m['matchId']??'');
            if(!preg_match('/^[1-9][0-9]{0,18}$/D',$id))throw new \InvalidArgumentException('Invalid planned match.');
            $name=(string)($m['name']??'Match #'.$id);$opponent=(string)($m['opponentName']??'');
            $date=(string)($m['localTime']??'Start time unavailable');$reason=MemberReason::describe($m);
            $facts=array_filter([isset($m['category'])?ucfirst((string)$m['category']):'',(string)($m['variantLabel']??''),(string)($m['timeControlLabel']??''),(string)($m['ratingRangeLabel']??'')],static fn($v)=>$v!=='');
            $url='https://www.chess.com/club/matches/'.$id;$logo=self::logo((string)($logos[$id]??''));
            $text.="\n".$name."\n".($opponent!==''?'Opponent: '.$opponent."\n":'').$date."\n".($facts?implode(' · ',$facts)."\n":'').'Why you are needed: '.$reason."\nJoin match: ".$url."\n";
            $html.='<div style="margin:16px 0;padding:14px;border:1px solid #d8d0c4;border-radius:8px">'.($logo!==''?'<img src="'.$e($logo).'" width="42" height="42" alt="" style="float:right;object-fit:contain;margin:0 0 8px 8px">':'').'<h2 style="font-size:17px;color:#142437;margin:0 0 8px">'.$e($name).'</h2>'.($opponent!==''?'<p style="margin:0 0 6px">'.$e($opponent).'</p>':'').'<p style="margin:0 0 6px;color:#665d50;font-size:14px">'.$e($date).'</p>'.($facts?'<p style="margin:0 0 8px;color:#665d50;font-size:14px">'.$e(implode(' · ',$facts)).'</p>':'').'<p><strong>Why you are needed:</strong> '.$e($reason).'</p><p style="margin:14px 0 0"><a href="'.$url.'" style="display:inline-block;background:#142437;color:#fff;text-decoration:none;padding:10px 16px;border-radius:5px;font-weight:bold">Join match</a></p></div>';
        }
        $footer=$unsubscribe===null?'Sign in to manage your recruitment alerts or unsubscribe.':'Manage your recruitment alerts, or unsubscribe without signing in.';
        $text.="\nFind more matches at https://www.promotetoking.org/\n\nMore than a game, more than a club.\n".$footer."\n".self::MANAGE."\n".($unsubscribe!==null?"Unsubscribe: ".$unsubscribe."\n":"");
        $html.='<p><strong>Looking for more matches?</strong> <a href="https://www.promotetoking.org/" style="color:#61450d">Find more matches at promotetoking.org</a></p></td></tr><tr><td style="background:#eee9df;padding:18px;color:#665d50;font-size:13px">'.$e($footer).' <a href="'.self::MANAGE.'" style="color:#61450d">'.($unsubscribe===null?'Manage preferences / unsubscribe':'Manage preferences').'</a>'.($unsubscribe!==null?' · <a href="'.$e($unsubscribe).'" style="color:#61450d">Unsubscribe</a>':'').'</td></tr></table></td></tr></table></body></html>';
        return ['subject'=>$subject,'html'=>$html,'text'=>$text];
    }
}
