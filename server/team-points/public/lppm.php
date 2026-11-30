<?php
declare(strict_types=1);

use P2K\TeamPoints\Auth;
use P2K\TeamPoints\OAuthSession;
use P2K\TeamPoints\PreviewIsolation;
use P2K\Shared\SharedChessGateway;

header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header("Content-Security-Policy: default-src 'self'; connect-src 'self' https://api.chess.com; script-src 'self' https://api.chess.com; style-src 'self' 'unsafe-inline'; img-src 'self' data: https://images.chesscomfiles.com https://www.chess.com; frame-src 'self'; frame-ancestors 'self'; object-src 'none'; base-uri 'self'; form-action 'self'");
$accessOnly = ($_GET['access'] ?? '') === '1';
$command = (string)($_GET['command'] ?? '');
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$commandValid = ($command === 'token' && $method === 'GET') || ($command === 'refresh' && $method === 'POST');
$status = 401;
$username = '';
try {
    require_once __DIR__ . '/../src/bootstrap.php';
    if (($command !== '' && !$commandValid) || ($command === '' && $method !== 'GET')) {
        $status = 405;
        header('Allow: GET, POST');
    } elseif (PreviewIsolation::active()) {
        // Only the recovery router can establish the isolated preview identity.
        $status = $command === '' && PreviewIsolation::adminReadAuthorized() ? 200 : 403;
        if ($status === 200) $username = PreviewIsolation::username();
    } elseif (!empty($_COOKIE[OAuthSession::SESSION_NAME])) {
        $username = OAuthSession::authenticatedUsername(true);
        if ($username !== '') {
            $config = p2k_tp_config();
            $club = strtolower((string)($config['app']['club_slug'] ?? 'promote-to-king'));
            // Same server-verified club role as session.php, without DB/schema bootstrap.
            $gateway = new SharedChessGateway(null, $config['app'] ?? []);
            $profile = $gateway->json('https://api.chess.com/pub/club/' . rawurlencode($club), [
                'consumer' => 'lppm-admin-access',
                'cache_ttl_seconds' => 300,
                'allow_stale_on_error' => false,
            ]);
            $status = !is_array($profile) ? 503 : (Auth::clubProfileHasAdmin($profile, $username) ? 200 : 403);
        }
    }
} catch (Throwable $error) {
    error_log('P2K LPPM authorization: ' . $error->getMessage());
    $status = 503;
}
if ($command !== '') {
    header('Content-Type: application/json; charset=utf-8');
    if($status!==200){http_response_code($status);echo json_encode(['ok'=>false,'message'=>'Authorized production administrator required']);exit;}
    try {
        Auth::enforceSameOrigin();
        if($command==='token'){
            $csrf=Auth::createAdminSession($username);
            if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
            echo json_encode(['ok'=>true,'csrf'=>$csrf]);exit;
        }
        // Verify the existing P2K administrator CSRF token as well as current OAuth club role.
        Auth::requireAdmin();
        if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
        $result=(new \P2K\TeamPoints\LppmService(p2k_tp_config()))->requestRefresh();
        echo json_encode(['ok'=>true]+$result);exit;
    } catch(\P2K\TeamPoints\ApiException $error) {
        http_response_code(403);echo json_encode(['ok'=>false,'message'=>'Request authorization failed']);exit;
    } catch(Throwable $error) {
        error_log('LPPM refresh queue: '.$error->getMessage());http_response_code(503);echo json_encode(['ok'=>false,'message'=>'Refresh queue unavailable']);exit;
    }
}
http_response_code($status);
if ($accessOnly) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => $status === 200, 'allowed' => $status === 200, 'username' => $status === 200 ? $username : '']);
    exit;
}
header('Content-Type: text/html; charset=utf-8');
if ($status !== 200) {
    $message = $status === 503 ? 'Administrator verification is temporarily unavailable. Please retry.' : 'Administrator access required. Sign in with an authorized Promote to King Chess.com account.';
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Leaderboard Progression and Projection Monitor</title><body style="background:#171513;color:#eee;font-family:Arial,sans-serif;padding:24px"><h1>Leaderboard Progression and Projection Monitor</h1><p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p><p><a style="color:#ffd078" href="/ui-v2.html?ui=v2&amp;view=admin&amp;adminCategory=team">Return to Team administration</a></p></body></html>';
    exit;
}
?>
<!doctype html><html lang="en"><head><base href="/"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Leaderboard Progression and Projection Monitor</title><link rel="stylesheet" href="assets/css/club-intelligence.css?v=2.11.5-bf6a828490f57"><link rel="stylesheet" href="assets/css/lppm.css?v=2.16.2-lppm-5"><script defer src="assets/js/admin/lppm.js?v=2.16.2-lppm-5"></script></head><body><main><section class="detail" id="detail"><div class="head lppm-heading"><div><span class="dashboard-admin-shell-eyebrow">Administration · Team</span><h2>Leaderboard Progression and Projection Monitor</h2><p>Official leaderboard evidence · corrected P2K history remains independent</p></div><label><span>Import historical seed</span><input id="seedFile" type="file" accept=".json,application/json" style="max-width:230px"></label></div><div class="notice" id="notice">Loading recovered historical evidence…</div><nav class="tabs" id="detailTabs"><button data-tab="overview" class="active">Overview &amp; projections</button><button data-tab="standings">Top 50</button><button data-tab="snapshots">Snapshots &amp; acquisition</button><button data-tab="method">Method &amp; settings</button></nav>
<div data-panel="overview"><div class="kpis"><div class="dashboard-admin-shell-metric"><span>Official world rank</span><strong id="lppmRank">#10</strong><small>Observed</small></div><div class="dashboard-admin-shell-metric"><span>Official P2K points</span><strong id="lppmPoints">416,383</strong><small>Not corrected P2K points</small></div><div class="dashboard-admin-shell-metric"><span id="lppmGapLabel">Gap to current #9</span><strong id="lppmGap">38,996</strong><small id="lppmGapClub">Team USA Southeast</small></div><div class="dashboard-admin-shell-metric"><span>Next modeled overtake</span><strong id="nextDate">—</strong><small id="nextClub">DMA-derived, conditional</small></div></div><article class="dashboard-admin-shell-card" style="margin-top:14px"><div class="head"><div><h3>Projection mode</h3><p>Change only P2K’s future progression; every rival retains its selected historical rate.</p></div><span class="dashboard-admin-shell-status is-warn" id="simBadge">Historical forecast</span></div><div class="sim-controls"><label>Mode <select id="projectionMode"><option value="historical">Historical average</option><option value="manual">Simulation · manual points/day</option></select></label><label>Simulated P2K points/day<input id="manualRate" type="number" min="0" max="1000000" step="any" value="500" disabled inputmode="decimal"></label><div class="sim-tools"><button id="useHistory" class="dashboard-button secondary" type="button">Use selected historical rate</button><button id="resetMode" class="dashboard-button secondary" type="button">Return to historical</button></div></div><p id="simError" class="sim-error" role="alert" hidden></p><div class="sim-summary"><div class="dashboard-admin-shell-metric"><span>Historical P2K pace</span><strong id="baselineRate">—</strong><small>Selected trend window</small></div><div class="dashboard-admin-shell-metric"><span>Modeled P2K pace</span><strong id="effectiveRate">—</strong><small id="rateDelta">—</small></div><div class="dashboard-admin-shell-metric"><span>Projected P2K points at horizon</span><strong id="simEndPoints">—</strong><small id="endDelta">—</small></div><div class="dashboard-admin-shell-metric"><span>Historical next overtake</span><strong id="baselineNext">—</strong><small id="baselineNextDate">—</small></div><div class="dashboard-admin-shell-metric"><span>Modeled next overtake</span><strong id="simNext">—</strong><small id="simNextDate">—</small></div><div class="dashboard-admin-shell-metric"><span>Modeled rank at horizon</span><strong id="simRank">—</strong><small id="simRankNote">Among observed top 50</small></div></div><p class="subtle" id="simDisclaimer">The observed official scores and actual historical data are unchanged. Simulation settings are local to this browser session; nothing is written to P2K or DMA.</p></article><div class="two" style="margin-top:14px"><article class="dashboard-admin-shell-card"><div class="head"><div><h3>Moving competitive objectives</h3><small id="chartCaption">Observed points only</small></div><label>Trend <select id="window"><option value="7">7 days</option><option value="30">30 days</option><option value="90" selected>90 days</option><option value="184">6 months (184d)</option></select></label><label>Horizon <select id="horizon"><option value="365">1 year</option><option value="1095">3 years</option><option value="1825">5 years</option></select></label></div><svg id="chart" class="chart" viewBox="0 0 640 300" role="img" aria-label="Official leaderboard points and conditional DMA projections"></svg><div class="legend"><span id="chartLegend"></span><span>Dots = actual official points · dashed = modeled future</span></div></article><article class="dashboard-admin-shell-card"><h3>Next objective</h3><strong id="objectiveTitle" style="font-size:22px">Not determined</strong><p id="objectiveDetail">The club immediately above P2K is not necessarily the next club that can be overtaken. More snapshots are needed.</p><div class="dashboard-admin-shell-meta"><span><b>Current objective points</b><em id="targetPoints">—</em></span><span><b>Projected crossing points</b><em id="crossPoints">—</em></span></div><p class="subtle">Club Progress can consume the selected historical trend. Manual simulations never modify its published projection.</p></article></div><article class="dashboard-admin-shell-card" style="margin-top:14px"><h3>Individual overtakes · known progression rates</h3><p>Crossing order uses all available trajectories, including clubs below P2K. These dates are not automatically worldwide rank milestones.</p><div class="scroll"><table><thead><tr><th>Current rank</th><th>Club</th><th>Expected date</th><th class="num">Net gain/day</th><th class="num">Crossing points</th><th>Top-50 rank range after</th></tr></thead><tbody id="milestones"></tbody></table></div></article><article class="dashboard-admin-shell-card" style="margin-top:14px"><h3>Overtaking risks · known progression rates</h3><p>Clubs currently below P2K that may pass it within the selected horizon.</p><div class="scroll"><table><thead><tr><th>Current rank</th><th>Club</th><th>Expected date</th><th class="num">Rival gain/day</th><th>Top-50 rank range after</th></tr></thead><tbody id="risks"></tbody></table></div></article><article class="dashboard-admin-shell-card" style="margin-top:14px"><h3>Worldwide rank milestones · conditional scenario</h3><label><input id="assumeFlat" type="checkbox"> Assume clubs without history remain at their observed official points</label><p id="scenarioNote">Enable this explicit assumption to see provisional rank dates. No missing rate is silently treated as zero.</p><div class="scroll"><table><thead><tr><th>Target rank</th><th>Modeled date</th><th>Crossing club</th><th>Evidence</th></tr></thead><tbody id="scenario"></tbody></table></div></article><article class="dashboard-admin-shell-card" style="margin-top:14px"><h3>DMA historical progression · points earned</h3><p>Actual daily aggregates, accumulated since the beginning of the imported seed. Not reconstructed official totals.</p><svg id="historicalChart" class="chart" viewBox="0 0 640 250" role="img" aria-label="DMA accumulated points earned"></svg><p id="historyLegend" class="legend"></p></article></div>
<div data-panel="standings" hidden class="dashboard-admin-shell-card"><h3>Official top 50</h3><p>Observed ranks and points from the latest validated snapshot. Official trend rates replace DMA-derived rates when a complete window qualifies. Missing history is unknown, not zero.</p><div class="scroll"><table><thead><tr><th>Rank</th><th>Club</th><th class="num">Official points</th><th class="num">Gap vs P2K</th><th class="num">Points/day</th><th>Top-50 rank range at horizon</th></tr></thead><tbody id="standings"></tbody></table></div></div>
<div data-panel="snapshots" hidden class="dashboard-admin-shell-card"><h3>Acquisition health</h3><div class="kpis"><div class="dashboard-admin-shell-metric"><span>Sample interval</span><strong>6 h</strong></div><div class="dashboard-admin-shell-metric"><span>Valid observations</span><strong id="lppmCount">1</strong><small>Independent official samples</small></div><div class="dashboard-admin-shell-metric"><span>Rows</span><strong>50/50</strong></div><div class="dashboard-admin-shell-metric"><span>Scheduled acquisition</span><strong id="lppmStatus">Awaiting status</strong><small>Existing maintenance worker</small></div></div><div class="kpis"><div class="dashboard-admin-shell-metric"><span>Last attempt</span><strong id="lppmLastAttempt">—</strong><small id="lppmAttemptSource"></small></div><div class="dashboard-admin-shell-metric"><span>Last production success</span><strong id="lppmLastSuccess">—</strong></div><div class="dashboard-admin-shell-metric"><span>Next eligible acquisition</span><strong id="lppmNextDue">—</strong></div><div class="dashboard-admin-shell-metric"><span>Consecutive failures</span><strong id="lppmFailures">—</strong></div></div><p id="lppmError" role="status"></p><h3>Official observation coverage</h3><div class="scroll"><table><thead><tr><th>Window</th><th>Production samples</th><th>6h slots covered</th><th>Expected</th><th>Coverage</th></tr></thead><tbody id="lppmWindowCoverage"></tbody></table></div><p>Coverage counts distinct six-hour slots, not verified continuity. Extra manual samples cannot inflate the coverage of the same slot.</p><div class="scroll"><table><thead><tr><th>Observed (local)</th><th>Source</th><th>HTTP</th><th>Rows</th><th>Origin</th></tr></thead><tbody id="lppmSnapshots"><tr><td id="snapshotTime"></td><td>Official club matches</td><td>200</td><td>50</td><td>Initial probe</td></tr></tbody></table></div><p id="seedStatus"></p><p id="unknownStatus"></p><div class="scroll"><table><thead><tr><th>DMA analytics shard</th><th>Read rows</th><th>Latest rebuilt (local)</th></tr></thead><tbody id="shardRows"></tbody></table></div><p>Official observations are retained independently. A failed acquisition preserves the last valid snapshot. Historical imports and simulations remain local to the browser.</p><div class="sim-tools"><button id="lppmReadRefresh" class="dashboard-button secondary">Refresh stored data</button><button id="lppmQueueRefresh" class="dashboard-button" type="button" disabled>Request acquisition</button></div><p id="lppmQueueMessage" role="status">Manual acquisition is queued for the existing maintenance worker, with a 30-minute minimum attempt interval.</p></div>
<div data-panel="method" hidden class="dashboard-admin-shell-card"><h3>Current forecast configuration</h3><div class="scroll"><table><tbody><tr><th>Snapshot scope</th><td>Official first 50 clubs</td></tr><tr><th>Collection cadence</th><td>Every six hours</td></tr><tr><th>Minimum preliminary history</th><td>7 days, sufficient valid coverage</td></tr><tr><th>Trend windows</th><td>7 / 30 / 90 / 184 days</td></tr><tr><th>Horizon</th><td>1 / 3 / 5 years</td></tr><tr><th>Projection basis</th><td>Official starting points + rolling DMA seed and validated official progression; sources independent</td></tr><tr><th>Simulation</th><td>Manual non-negative P2K points/day, rivals keep selected historical rates; no persistence or impact on official or DMA history</td></tr><tr><th>Widget integration</th><td>Optional LPPM automatic upper reference</td></tr></tbody></table></div><p>LPPM uses constant slopes over the selected rolling window. Complete continuous official observations take precedence; remaining seed days are weighted with valid observed growth. Gaps or corrections disqualify hybrid rates; provisional seed fallback is explicit. Missing club rates are unknown by default. Optional flat-rate scenario is explicitly conditional. All projected ranks are within the observed top 50 only; clubs outside that cohort may affect future worldwide ranks.</p></div></section></main></body></html>
