<?php
declare(strict_types=1);

// Public documentation only: no user identity, session, database or API acquisition.
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; img-src 'self'; frame-ancestors 'self'; base-uri 'none'; form-action 'self'");
$groups = [
    'Discover the club' => [
        'concept' => ['The Promote to King Concept', 'The spirit of the club, our activities, organisation and ways to contribute.', '♔'],
        'welcome' => ['Welcome to Promote to King', 'Your first steps on the P2K website.', '☀'],
    ],
    'Tools & Services' => [
        'dashboard' => ['Your P2K Dashboard', 'The personal panel, club showcase, navigation and My Space.', '▦'],
        'match-assistant' => ['Match Assistant', 'Find matches where you can make a difference.', '⚔'],
        'recruitment-alerts' => ['Personal Recruitment Alerts', 'Receive match recommendations by email, on your terms.', '✉'],
    ],
    'Activities & Progression' => [
        'points-ranks' => ['Daily & Live Team Points and Ranks', 'Understand your points, ranks and career progression.', '♙'],
        'achievements' => ['Achievements & Challenges', 'Discover badges, challenges and the rewards of participation.', '★'],
        'team-matches' => ['Team Matches & Leagues', 'Find your way through daily friendlies and league fixtures.', '⚑'],
        'arenas-tournaments' => ['Arenas & Internal Tournaments', 'Play live events and discover the club’s tournament competitions.', '♜'],
        'hall-profile' => ['Hall of Fame & Unified Player Profile', 'Explore rankings, medals, achievements and the story of each player.', '♛'],
    ],
];
$guides = [];
foreach ($groups as $entries) $guides += $entries;
if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    http_response_code(405); header('Allow: GET, HEAD'); exit('Method not allowed.');
}
$requested = $_GET['guide'] ?? '';
if (!is_string($requested) || ($requested !== '' && !isset($guides[$requested]))) {
    http_response_code(404); exit('Guide not found.');
}
// Enable framing only after validating the read-only public guide request.
$embedded = ($_GET['embed'] ?? null) === '1';
if ($embedded) {
    header("Content-Security-Policy: default-src 'self'; style-src 'self'; img-src 'self'; frame-ancestors https: http:; base-uri 'none'; form-action 'self'");
}
$title = $requested === '' ? 'Guides & Resources' : $guides[$requested][0];
$h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="color-scheme" content="dark light">
  <title><?= $h($title) ?> · Promote to King</title>
  <link rel="icon" href="/assets/images/p2k-logo.jpg">
  <link rel="stylesheet" href="/assets/css/guides.css?v=2.16.12-ms5">
</head>
<body<?= $embedded ? ' class="guide-embedded"' : '' ?>>
<main class="guide-shell">
  <?php if (!$embedded): ?>
  <header class="guide-header">
    <img src="/assets/images/p2k-logo.jpg" width="56" height="56" alt="">
    <div><a href="/?ui=v3">Promote to King</a><p>More than a game, more than a club.</p></div>
  </header>
  <nav aria-label="Guide navigation">
    <?php if ($requested !== ''): ?><a href="/guides/">← Guides &amp; Resources</a> · <?php endif; ?>
    <a href="/?ui=v3">Return to the website</a>
  </nav>
  <?php elseif ($requested !== ''): ?>
  <nav aria-label="Guide navigation"><a href="/guides/?embed=1">← Guides &amp; Resources</a></nav>
  <?php endif; ?>
  <h1><?= $h($title) ?></h1>
  <?php if ($requested === ''): ?>
    <p>New to Promote to King, or simply looking for something you have not tried yet? Here are our guides to the club, our activities and our website.</p>
    <?php foreach ($groups as $heading => $entries): ?>
      <section class="guide-index-group">
        <h2><?= $h($heading) ?></h2>
        <ul>
          <?php foreach ($entries as $key => [$name, $description, $icon]): ?>
            <li><a href="/guides/?guide=<?= $h($key) ?><?= $embedded ? '&amp;embed=1' : '' ?>"><span class="guide-index-icon" aria-hidden="true"><?= $h($icon) ?></span><span class="guide-index-copy"><strong><?= $h($name) ?></strong><small><?= $h($description) ?></small></span><span aria-hidden="true">›</span></a></li>
          <?php endforeach; ?>
        </ul>
      </section>
    <?php endforeach; ?>
  <?php else: ?>
    <?php
      // The marker guards direct article execution; it no longer means OAuth authorization.
      define('P2K_GUIDE_AUTHORIZED', true);
      if ($embedded) ob_start();
      require dirname(__DIR__, 2).'/server/guides/src/'.$requested.'.php';
      if ($embedded) {
          // Article templates are trusted, release-owned HTML. Preserve TOC
          // anchors, propagate embedded mode to guide links, and leave all
          // services and external destinations outside the documentation frame.
          $article = (string)ob_get_clean();
          echo preg_replace_callback('~<a\\b([^>]*?)\\bhref="([^"]*)"([^>]*)>~i', static function (array $m): string {
              $href = $m[2];
              if (str_starts_with($href, '#')) return $m[0];
              if ($href === '/guides/' || preg_match('~^/guides/\\?guide=[a-z-]+$~D', $href)) {
                  $href .= str_contains($href, '?') ? '&amp;embed=1' : '?embed=1';
                  return '<a'.$m[1].'href="'.$href.'"'.$m[3].'>';
              }
              return '<a'.$m[1].'href="'.$href.'"'.$m[3].' target="_blank" rel="noopener noreferrer">';
          }, $article);
      }
    ?>
  <?php endif; ?>
</main>
</body>
</html>
