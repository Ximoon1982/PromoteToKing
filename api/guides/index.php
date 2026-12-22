<?php
declare(strict_types=1);

use P2K\TeamPoints\OAuthSession;
use P2K\TeamPoints\PreviewIsolation;

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; img-src 'self'; frame-ancestors 'self'; base-uri 'none'; form-action 'self'");

$guides = [
    'recruitment-alerts' => [
        'title' => 'Personal Recruitment Alerts',
        'file' => dirname(__DIR__, 2).'/server/guides/src/recruitment-alerts.php',
    ],
    'match-assistant'=>['title'=>'Match Assistant','file'=>dirname(__DIR__,2).'/server/guides/src/match-assistant.php'],
    'welcome'=>['title'=>'Welcome to Promote to King','file'=>dirname(__DIR__,2).'/server/guides/src/welcome.php'],
    'dashboard'=>['title'=>'Your P2K Dashboard','file'=>dirname(__DIR__,2).'/server/guides/src/dashboard.php'],
    'concept'=>['title'=>'The Promote to King Concept','file'=>dirname(__DIR__,2).'/server/guides/src/concept.php'],
    'points-ranks'=>['title'=>'Daily & Live Team Points and Ranks','file'=>dirname(__DIR__,2).'/server/guides/src/points-ranks.php'],
    'achievements'=>['title'=>'Achievements & Challenges','file'=>dirname(__DIR__,2).'/server/guides/src/achievements.php'],
    'team-matches'=>['title'=>'Team Matches & Leagues','file'=>dirname(__DIR__,2).'/server/guides/src/team-matches.php'],
    'arenas-tournaments'=>['title'=>'Arenas & Internal Tournaments','file'=>dirname(__DIR__,2).'/server/guides/src/arenas-tournaments.php'],
    'hall-profile'=>['title'=>'Hall of Fame & Unified Player Profile','file'=>dirname(__DIR__,2).'/server/guides/src/hall-profile.php'],
];
$requested = $_GET['guide'] ?? 'recruitment-alerts';
if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    http_response_code(405);
    header('Allow: GET, HEAD');
    exit('Method not allowed.');
}
if (!is_string($requested) || !isset($guides[$requested])) {
    http_response_code(404);
    exit('Guide not found.');
}
$guide = $guides[$requested];
$return = '/api/guides/?guide='.rawurlencode($requested);
$login = '/server/team-points/public/oauth.php?action=login&return='.rawurlencode($return);
$authorized = false;
$unavailable = false;
try {
    require_once dirname(__DIR__, 2).'/server/team-points/src/bootstrap.php';
    $authorized = PreviewIsolation::active()
        ? PreviewIsolation::adminReadAuthorized()
        : OAuthSession::authenticatedUsername() !== '';
} catch (\Throwable) {
    $unavailable = true;
}
if (!$authorized) http_response_code($unavailable ? 503 : 401);
$h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="color-scheme" content="dark light">
  <title><?= $h($guide['title']) ?> — Guide · Promote to King</title>
  <link rel="icon" href="/assets/images/p2k-logo.jpg">
  <link rel="stylesheet" href="/assets/css/guides.css?v=2.16.12-ms1">
</head>
<body>
<main class="guide-shell">
  <header class="guide-header">
    <img src="/assets/images/p2k-logo.jpg" width="56" height="56" alt="">
    <div><a href="/?ui=v3&amp;page=my-space&amp;tab=guides">Promote to King</a><p>More than a game, more than a club.</p></div>
  </header>
  <nav aria-label="Guide navigation"><a href="/?ui=v3&amp;page=my-space&amp;tab=guides">← Guides &amp; Resources</a></nav>
  <h1><?= $h($guide['title']) ?></h1>
  <?php if ($authorized): ?>
    <?php define('P2K_GUIDE_AUTHORIZED', true); require $guide['file']; ?>
  <?php elseif ($unavailable): ?>
    <p>The guide is temporarily unavailable. Please try again shortly.</p>
  <?php else: ?>
    <p>Sign in with Chess.com to read this illustrated member guide.</p>
    <a class="guide-action" href="<?= $h($login) ?>">Sign in with Chess.com</a>
  <?php endif; ?>
</main>
</body>
</html>
