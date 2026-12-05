<?php
declare(strict_types=1);

require_once __DIR__ . '/../api/_common.php';
require_once __DIR__ . '/../server/events-showcase/src/ArenaDiscoveryAdminService.php';
require_once __DIR__ . '/../server/widgets/src/WidgetConfigStore.php';
require_once __DIR__ . '/../server/events-showcase/src/EventsShowcaseStore.php';

use P2K\EventsShowcase\EventsShowcaseStore;
use P2K\EventsShowcase\ArenaDiscoveryAdminService;
use P2K\Widgets\WidgetConfigStore;
use P2K\Widgets\RevisionConflict;

function verify(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$root = sys_get_temp_dir() . '/p2k-ui-v3-test-' . bin2hex(random_bytes(6));
try {
    $v2 = new WidgetConfigStore($root);
    $v3 = new WidgetConfigStore($root, true);
    $v2->save('hall-of-fame', ['title'=>'Published v2 Hall', 'theme'=>'light', 'medalPageSize'=>6], 0);
    $v2Path = $root . '/data/widgets/config.json';
    $v2Before = file_get_contents($v2Path);
    putenv('P2K_PREVIEW_ACTIVE=1');
    try {
        verify($v3->get('hall-of-fame')['title'] === 'Published v2 Hall', 'Preview can read the v2 seed.');
        verify(!is_file($root . '/data/widgets/config-v3.json'), 'Preview must not initialize public v3 settings.');
    } finally {
        putenv('P2K_PREVIEW_ACTIVE');
    }
    $seed = $v3->read();
    verify($seed['widgets'] === $v2->read()['widgets'], 'v3 must copy every existing widget setting.');
    verify($seed['revision'] === 0, 'v3 starts with its own revision.');
    $v3->save('hall-of-fame', ['title'=>'Dashboard v3 Hall', 'enabled'=>false], 0);
    verify(file_get_contents($v2Path) === $v2Before, 'A v3 save must leave v2 byte-for-byte identical.');
    $v2->save('hall-of-fame', ['title'=>'Changed later in v2'], 1);
    verify($v3->get('hall-of-fame')['title'] === 'Dashboard v3 Hall', 'Later v2 saves must not affect v3.');
    try {
        $v3->save('hall-of-fame', ['title'=>'Concurrent edit'], 0);
        throw new RuntimeException('An outdated v3 save overwrote the latest data.');
    } catch (RevisionConflict $error) {
        verify($error->current['revision'] === 1, 'The conflict must report the independent v3 revision.');
    }

    $showcaseV2 = new EventsShowcaseStore($root);
    $showcaseV3 = new EventsShowcaseStore($root, true);
    $selection = ['items'=>[['matchId'=>'1965488','enabled'=>true,'urgent'=>true]], 'arenas'=>[]];
    $showcaseV2->save($selection, 0);
    $showcasePath = $root . '/data/events-showcase.json';
    $before = file_get_contents($showcasePath);
    verify($showcaseV3->read()['items'] === $showcaseV2->read()['items'], 'The selected match must seed v3.');
    $showcaseV3->save(['items'=>[], 'arenas'=>[]], 0);
    verify(file_get_contents($showcasePath) === $before, 'The v3 Showcase save must preserve the v2 selection.');
    verify($showcaseV3->read()['items'] === [], 'An empty v3 Showcase must stay empty.');
    $discoveryV2 = new ArenaDiscoveryAdminService($root);
    $discoveryV3 = new ArenaDiscoveryAdminService($root, true);
    $organizers = [['clubId'=>'12', 'name'=>'Example club', 'enabled'=>true]];
    $discoveryV2->saveOrganizers($organizers, 0);
    $discoveryPath = $root . '/data/events-showcase-admin-discovery.json';
    $discoveryBefore = file_get_contents($discoveryPath);
    verify($discoveryV3->read()['organizers'] === $organizers, 'The organizing clubs must seed v3.');
    $discoveryV3->saveOrganizers([], 0);
    verify($discoveryV3->read()['organizers'] === [], 'v3 must keep its own organizer list.');
    verify(file_get_contents($discoveryPath) === $discoveryBefore, 'v3 must preserve the v2 organizer list.');
    echo "PASS: one-time seed, independent widget and Showcase saves, revision isolation\n";
} finally {
    if (is_dir($root)) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        rmdir($root);
    }
}
