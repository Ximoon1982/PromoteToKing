<?php
declare(strict_types=1);
require_once dirname(__DIR__,3).'/api/_common.php';
require_once dirname(__DIR__).'/src/WidgetConfigStore.php';
use P2K\Widgets\WidgetConfigStore;
use P2K\TeamPoints\Auth;
$widget=trim((string)($_GET['widget']??''));
if(!in_array($widget,WidgetConfigStore::IDS,true)){http_response_code(404);exit('Unknown widget');}
// Public read-only Club Operations widget; the handler checks publication,
// and preview=1 still requires the same administrator authentication as before.
if ($widget==='administrator') {
    require __DIR__.'/administrator.php';
    exit;
}
$theme=trim((string)($_GET['theme']??'auto'));
if(!in_array($theme,['dark','light','auto'],true))$theme='auto';
$preview=(string)($_GET['preview']??'')==='1';
if($preview){try{Auth::requireAdmin();}catch(Throwable $e){http_response_code(403);exit('Administrator preview requires authentication');}}
$v3 = ($_GET['ui'] ?? '') === 'v3';
// A fixed public-dashboard surface, separate from the parked configurable store.
$pdr = !$v3 && ($_GET['surface'] ?? '') === 'public-dashboard' && in_array($widget,['trophy-spotlight','club-progress','hall-of-fame'],true);
$v3Size=trim((string)($_GET['size']??''));
if(!preg_match('/^[1-8]x(?:[1-9]|1\d|20)$/D',$v3Size))$v3Size='';
$store=new WidgetConfigStore(root_dir(), $v3);
$settings=$store->get($widget);
// Publishing Competition also makes its two composed child views available,
// even when their independent standalone widgets are unpublished.
// No arbitrary widget ID or remote embedding is accepted.
$competitionChild=in_array($widget,['recruitment-radar','rivalry-spotlight'],true)
    && (string)($_GET['via']??'')==='competition';
$viaCompetition=$competitionChild
    && (bool)($store->get('competition')['enabled']??false);
$published=(bool)$settings['enabled']||$viaCompetition;
header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Cache-Control: private, no-cache, max-age=30');
?>
<!doctype html>
<html lang="en" class="p2kw-theme-<?=htmlspecialchars($theme,ENT_QUOTES)?>"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="dark light">
<title><?=htmlspecialchars((string)$settings['title'],ENT_QUOTES)?> — P2K Widget</title>
<link rel="stylesheet" href="../../../assets/css/widgets/p2k-embed-v2153.css?v=p2k-2159-progress-square-2<?=$widget==='club-progress'?'-lppm-2':''?>">
<link rel="stylesheet" href="../../../assets/css/widgets/p2k-spotlight-v2159.css?v=p2k-2159-widgets-8-rivalry">
<?php if($widget==='recruitment-radar'): ?><link rel="stylesheet" href="../../../assets/css/widgets/p2k-recruitment-radar-v2159.css?v=p2k-2159-radar-ui-3"><?php endif; ?>
<?php if($widget==='rivalry-spotlight'): ?><link rel="stylesheet" href="../../../assets/css/widgets/p2k-rivalry-v2159.css?v=p2k-2159-rival-linked-2"><?php endif; ?>
<?php if($widget==='competition'): ?><link rel="stylesheet" href="../../../assets/css/widgets/p2k-competition-v2159.css?v=p2k-2159-competition-3"><?php endif; ?>
<?php if($competitionChild): ?><style>
/* The parent Competition header already displays the title and LIVE state. */
.p2kw-head{display:none!important}
</style><?php endif; ?>
<?php if ($v3 || $pdr): ?><style>
.p2kw-root{width:100%;max-width:none}.p2kw-panel{border:0;box-shadow:none;padding:6px;border-radius:8px}.p2kw-head,.p2kw-foot{display:none!important}.p2kw-content{overflow-y:auto!important;overflow-x:hidden!important;scrollbar-width:none}.p2kw-progress-chart{max-width:100%;margin-inline:auto}
body[data-widget="hall-of-fame"][data-size="2x3"] .p2kw-content,body[data-widget="club-progress"] .p2kw-content,body[data-widget="trophy-spotlight"] .p2kw-content{overflow:hidden!important}
body[data-widget="trophy-spotlight"] .p2kw-panel{padding:4px}
body[data-widget="trophy-spotlight"] .p2kw-content{display:flex;flex-direction:column;gap:3px}
body[data-widget="trophy-spotlight"] .p2kw-trophy-slot{display:flex;flex:1 1 auto;min-height:0;flex-direction:column;gap:3px}
body[data-widget="trophy-spotlight"] .p2kw-trophy-stage{display:grid;grid-template-columns:24px minmax(0,1fr) 24px;align-items:stretch;gap:3px;flex:1 1 auto;min-height:0}
body[data-widget="trophy-spotlight"] .p2kw-trophy{width:100%;height:auto;min-height:0;flex:1 1 auto;aspect-ratio:auto;margin:0}
body[data-widget="trophy-spotlight"] .p2kw-trophy-nav{align-self:center;min-height:30px;border:1px solid var(--border);border-radius:7px;background:var(--low);color:var(--gold);font-size:20px;font-weight:900;padding:2px 3px}
body[data-widget="trophy-spotlight"] .p2kw-trophy-meta{display:flex;align-items:center;gap:6px;min-width:0;flex:0 0 auto;font-size:9px;line-height:1.2}
body[data-widget="trophy-spotlight"] .p2kw-trophy-meta strong{min-width:0;flex:1 1 auto;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;color:var(--text);font-size:10px}
body[data-widget="trophy-spotlight"] .p2kw-trophy-meta time{flex:0 0 auto;white-space:nowrap;color:var(--muted)}
body[data-widget="trophy-spotlight"] .p2kw-trophy-meta a{flex:0 0 auto;color:var(--gold);white-space:nowrap;text-decoration:none}
body[data-widget="trophy-spotlight"] .p2kw-trophy-page-count{align-self:center;flex:0 0 auto;color:var(--muted);font-size:8px;line-height:1}
body[data-widget="trophy-spotlight"][data-size="2x4"] .p2kw-trophy-stack{display:flex;flex-direction:column;flex:1 1 auto;min-height:0;gap:4px}
body[data-widget="trophy-spotlight"][data-size="2x4"] .p2kw-trophy-stack .p2kw-trophy-slot{min-height:0}
body[data-widget="trophy-spotlight"][data-size="4x3"] .p2kw-trophy-duo{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));flex:1 1 auto;min-height:0;gap:8px}
body[data-widget="trophy-spotlight"][data-size="4x3"] .p2kw-trophy-slot .p2kw-trophy{max-width:none}
body[data-widget="trophy-spotlight"] .p2kw-toolbar{margin:2px 0 0}
body[data-widget="club-pulse"] .p2kw-content{display:flex;flex-direction:column}
body[data-widget="club-pulse"] .p2kw-total-row{flex:0 0 auto}
body[data-widget="club-pulse"] .p2kw-line{height:auto!important;min-height:105px;flex:1 1 auto;margin:3px 0;max-width:none}
body[data-widget="club-pulse"] .p2kw-seg{margin:3px 0;padding:1px}
body[data-widget="club-pulse"] .p2kw-metric-grid{margin-top:3px;gap:3px}
body[data-widget="club-pulse"] .p2kw-metric-grid{flex:0 0 auto}
body[data-widget="club-pulse"] .p2kw-metric{padding:4px 2px}
</style><?php endif; ?>
<?php if ($pdr): ?><style>
/* The public dashboard provides the outer card and heading. */
body[data-surface="public-dashboard"] .p2kw-panel{padding:0;background:transparent;border:0;box-shadow:none}
/* Non-scrollable panels must not consume the parent page's scroll gestures.
   Expanded Hall lists below keep their own native scrolling. */
body[data-surface="public-dashboard"] .p2kw-content{scrollbar-width:thin;overscroll-behavior:auto}
body[data-surface="public-dashboard"][data-widget="trophy-spotlight"] .p2kw-trophy-meta{display:grid;grid-template-columns:minmax(0,1fr);gap:4px;line-height:1.35;padding:3px 1px;text-align:center}
body[data-surface="public-dashboard"][data-widget="trophy-spotlight"] .p2kw-trophy-meta strong{grid-column:1/-1;white-space:normal;overflow-wrap:anywhere;overflow:visible;font-size:12px}
body[data-surface="public-dashboard"][data-widget="trophy-spotlight"] .p2kw-trophy-meta time{text-align:center}
body[data-surface="public-dashboard"][data-widget="trophy-spotlight"] a.p2kw-trophy{text-decoration:none;color:inherit;cursor:pointer}
body[data-surface="public-dashboard"][data-widget="trophy-spotlight"] a.p2kw-trophy:focus-visible{outline-offset:-3px}
body[data-surface="public-dashboard"][data-widget="club-progress"] .p2kw-content{display:grid;place-items:center;overflow:hidden!important}
body[data-surface="public-dashboard"][data-widget="club-progress"] .p2kw-progress-chart{width:100%;height:auto;max-height:100%;object-fit:contain}
body[data-surface="public-dashboard"][data-widget="hall-of-fame"] .p2kw-content{overflow-y:auto!important}
/* The fixed dashboard has its own measured height. Allocate the expanded
   list the remaining space after the actual controls, not a 270px estimate. */
body[data-surface="public-dashboard"][data-widget="hall-of-fame"] .p2kw-content:has(>.p2kw-hof-list.is-expanded){display:flex;flex-direction:column;overflow:hidden!important}
body[data-surface="public-dashboard"][data-widget="hall-of-fame"] .p2kw-content:has(>.p2kw-hof-list.is-expanded)>:not(.p2kw-hof-list){flex-shrink:0}
body[data-surface="public-dashboard"][data-widget="hall-of-fame"] .p2kw-hof-list.is-expanded{flex:1 1 0;min-height:0;max-height:none;overflow-y:auto;overscroll-behavior:contain}
</style><?php endif; ?>
</head><body data-widget="<?=htmlspecialchars($widget,ENT_QUOTES)?>" data-preview="<?=($preview||$viaCompetition)?'1':'0'?>"<?=$v3 ? ' data-ui="v3"'.($v3Size!==''?' data-size="'.htmlspecialchars($v3Size,ENT_QUOTES).'"':'') : ''?><?=$pdr?' data-surface="public-dashboard"':''?>>
<main class="p2kw-root" id="p2kwRoot" aria-live="polite">
<?php if(!$published&&!$preview): ?>
<div class="p2kw-unavailable">Widget not published</div>
<?php else: ?>
<section class="p2kw-panel"><header class="p2kw-head"><h1 id="p2kwTitle"><?=htmlspecialchars((string)$settings['title'],ENT_QUOTES)?></h1><span class="p2kw-status" id="p2kwStatus">Loading…</span></header><div class="p2kw-content" id="p2kwContent"><p class="p2kw-empty">Loading current club data…</p></div><footer class="p2kw-foot" id="p2kwFoot"></footer></section>
<?php endif; ?>
</main>
<?php if($published||$preview): ?>
<?php if(!$competitionChild): ?><script src="../../../assets/js/shared/traffic-analytics.js?v=2.15.10-widgets-activity-1" data-p2k-traffic-analytics data-p2k-widget-collector defer></script><?php endif; ?>
<?php if($widget==='competition'): ?>
<script src="../../../assets/js/widgets/p2k-competition-v2159.js?v=p2k-2159-competition-3<?=$v3 ? '-ui-v3-1' : ''?>" defer></script>
<?php elseif($widget==='recruitment-radar'): ?>
<script src="../../../assets/js/shared/recruitment-lineup-core.js?v=p2k-2159-rivalry-green-1" defer></script>
<script src="../../../assets/js/widgets/p2k-recruitment-radar-v2159.js?v=p2k-2.15.10-local-time-1<?=$v3 ? '-ui-v3-1' : ''?>" defer></script>
<?php elseif($widget==='rivalry-spotlight'): ?>
<script src="../../../assets/js/widgets/p2k-rivalry-v2159.js?v=p2k-2159-rival-linked-2<?=$v3 ? '-ui-v3-1' : ''?>" defer></script>
<?php elseif(in_array($widget,['player-spotlight','tournament-winners','hall-of-fame'],true)): ?>
<script src="../../../assets/js/widgets/p2k-spotlight-v2159.js?v=p2k-2159-hof-profile-labels-1<?=$v3 ? '-ui-v3-2' : ''?>" defer></script>
<?php else: ?>
<?php if($widget==='club-progress'):
// Chart scripts are cached as immutable for one year by PublicRouter.php.
// Tie the URL revision to the actual served chart bytes, not a release label.
$progressChartFile=dirname(__DIR__,3).'/assets/js/widgets/p2k-progress-chart-v2159.js';
$progressChartSha=is_file($progressChartFile)?hash_file('sha256',$progressChartFile):false;
$progressChartVersion=is_string($progressChartSha)&&preg_match('/^[a-f0-9]{64}$/D',$progressChartSha)
    ?substr($progressChartSha,0,16):'p2k-21510-progress-axis';
?>
<script src="../../../assets/js/widgets/p2k-progress-chart-v2159.js?v=<?=rawurlencode($progressChartVersion)?>" defer></script>
<?php endif; ?>
<script src="../../../assets/js/widgets/p2k-embed-v2153.js?v=p2k-2159-progress-square-2<?=$widget==='club-progress'?'-lppm-2':''?><?=$v3 ? '-ui-v3-4' : ''?><?=$pdr?'-pdr-2':''?>" defer></script>
<?php endif; ?>
<?php endif; ?>
</body></html>
