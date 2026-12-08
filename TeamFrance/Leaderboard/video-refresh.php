<?php
declare(strict_types=1);
// Only the existing private scheduled worker may invoke this entrypoint.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/src/Refresh.php';
use TeamFrance\Leaderboard\Store;
use TeamFrance\Leaderboard\Refresh;
use TeamFrance\Leaderboard\Transport;
try {
    if(!is_file(__DIR__.'/data/leaderboard.sqlite3')) throw new RuntimeException('Leaderboard storage unavailable.');
    Transport::backgroundBudget(25,4);
    $s=new Store(__DIR__.'/data');
    // Same lock, due dates, event/player quotas and error handling as the public
    // widget. No administrator refresh job and no archived-season expansion.
    echo json_encode(['ok'=>true]+(new Refresh($s))->publicStep(),JSON_THROW_ON_ERROR).PHP_EOL;
} catch(Throwable $e) {
    fwrite(STDERR,"Team France background refresh unavailable.\n");
    exit(1);
}
