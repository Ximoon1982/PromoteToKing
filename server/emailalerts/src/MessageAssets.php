<?php
declare(strict_types=1);
namespace P2K\EmailAlerts;
use PDO;
use P2K\TeamPoints\Repository;
require_once __DIR__.'/MessageRenderer.php';

/** Shared read-only cached presentation metadata for preview and transport.
 * No acquisition, URL download, or external image request on the server. */
final class MessageAssets
{
    public static function logos(array $matches,PDO $green,?PDO $profiles=null,?float $deadline=null):array
    {
        $ids=array_values(array_unique(array_filter(array_map(static fn($m)=>(int)($m['matchId']??0),$matches))));
        $out=[];
        try{
            $repo=new Repository($profiles??$green);
            foreach(array_chunk($ids,25) as $chunk){
                // Optional presentation never consumes the reserved SMTP budget.
                if($deadline!==null&&microtime(true)>=$deadline)break;
                $q=$green->prepare('SELECT match_id,opponent_url FROM p2k_g_matches WHERE match_id IN ('.implode(',',array_fill(0,count($chunk),'?')).')');$q->execute($chunk);
                $slugs=[];
                foreach($q->fetchAll(PDO::FETCH_ASSOC) as $m){$slug=Repository::chessClubSlugFromUrl((string)$m['opponent_url']);if($slug!=='')$slugs[(string)$m['match_id']]=$slug;}
                if($deadline!==null&&microtime(true)>=$deadline)break;
                $cached=$repo->opponentProfileSnapshots(Registry::CLUB,array_values($slugs));
                foreach($slugs as $id=>$slug)$out[$id]=MessageRenderer::logo((string)($cached[$slug]['icon_url']??''));
            }
        }catch(\Throwable){} // Cache absence must not prevent rendering the message.
        return $out;
    }
}
