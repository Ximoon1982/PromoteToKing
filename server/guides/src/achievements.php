<?php if (!defined('P2K_GUIDE_AUTHORIZED')) { http_response_code(404); exit; } ?>
<article class="guide-article">
<p><strong>There are many ways to shine at P2K!</strong> Your points are just one part of your story. Our achievements recognise participation, performance and milestones across our activities.</p>
<h2>Table of contents</h2>
<ol><li><a href="#catalogue">Discover the achievements</a></li><li><a href="#challenges">What are challenges?</a></li><li><a href="#awards">Performance, medals and ranks</a></li></ol>
<h2 id="catalogue" class="guide-section-title">Discover the achievements</h2>
<p>From <a href="/?ui=v3&amp;page=hall&amp;hall=achievements">Hall of Fame → Achievements</a>, explore the achievement catalogue and fellow members’ records. The catalogue groups badges by families and categories. Search by name and select an achievement to see its criterion. An earned badge records an achievement; an unearned badge describes a goal you can pursue.</p><figure class="guide-figure"><img src="/assets/guides/illustrations/ms4/achievements-f0326f766bac05c7.webp" alt="Achievement catalogue with categories, badge status and progress" loading="lazy" decoding="async"><figcaption>Example — illustrated data in the real application layout.</figcaption></figure>
<p>Here is the complete list. Open whichever family interests you to discover the achievement names and what you need to do to earn each one.</p>
<?php
// Pure release-owned definitions; no member records, database or OAuth bootstrap.
require_once dirname(__DIR__, 2).'/team-points/src/AchievementArtwork.php';
require_once dirname(__DIR__, 2).'/team-points/src/AchievementCatalog.php';
$families = [];
foreach (\P2K\TeamPoints\AchievementCatalog::all() as $achievement) {
    $key = $achievement['family'];
    $families[$key]['label'] = $achievement['family_label'];
    $families[$key]['items'][] = $achievement;
}
foreach ($families as $key => $family): ?>
<details class="guide-achievement-family" data-family="<?= $h($key) ?>">
  <summary><?= $h($family['label']) ?> · <?= count($family['items']) ?></summary>
  <ul>
    <?php foreach ($family['items'] as $entry): ?>
    <li data-achievement="<?= $h($entry['key']) ?>"><strong><?= $h($entry['label']) ?></strong> — <span><?= $h($entry['description']) ?></span></li>
    <?php endforeach; ?>
  </ul>
</details>
<?php endforeach; ?>
<h2 id="challenges" class="guide-section-title">What are challenges?</h2>
<p>Your personal dashboard shows selected achievements you are progressing towards, when supported by the available data. The progress bar is a guide to that criterion, not a general rating of your performance. Select a challenge to view its requirements. Use <a href="/guides/?guide=hall-profile">your unified player profile</a> to see earned badges and more challenges.</p>
<h2 id="awards" class="guide-section-title">Performance, medals and ranks</h2>
<p>Season Performance Awards, tournament medals and rank milestones celebrate different forms of contribution. Check <a href="/guides/?guide=concept">the club concept</a> for the seasonal and yearly awards, <a href="/guides/?guide=points-ranks">the rank thresholds</a> and <a href="/guides/?guide=arenas-tournaments">how our internal tournaments work</a>. Some awards depend on the club’s recorded results and confirmed achievements, so recent results may not appear immediately.</p>
<p><strong>See you on the boards, Promoters!</strong></p>
</article>
