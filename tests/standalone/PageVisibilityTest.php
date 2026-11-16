<?php
/**
 * Standalone test for App\Content\Visibility (draft pages were served to the public).
 * Run:
 *
 *   php tests/standalone/PageVisibilityTest.php
 *
 * Covers the rules the public routes and the sitemap now apply to page-like records. The routes
 * themselves are checked end to end on a live site after deploy (see the release notes).
 */

declare(strict_types=1);

require_once __DIR__ . '/../../app/Content/Visibility.php';

use App\Content\Visibility;

$now = new DateTimeImmutable('2026-11-15 12:00:00', new DateTimeZone('UTC'));
$cases = [
    // [description, record, expected]
    ['no status at all is published',            ['meta' => ['title' => 'About']],                                   true],
    ['status published',                         ['meta' => ['status' => 'published']],                              true],
    ['status draft is hidden',                   ['meta' => ['status' => 'draft']],                                  false],
    ['status Draft (case) is hidden',            ['meta' => ['status' => ' Draft ']],                                false],
    ['scheduled without a moment is hidden',     ['meta' => ['status' => 'scheduled']],                              false],
    ['scheduled_at in the future is hidden',     ['meta' => ['status' => 'scheduled', 'scheduled_at' => '2026-12-01']], false],
    ['scheduled_at in the past is visible',      ['meta' => ['status' => 'scheduled', 'scheduled_at' => '2026-11-01']], true],
    ['publish_at wins over date',                ['meta' => ['publish_at' => '2027-01-01', 'date' => '2020-01-01']], false],
    ['future date alone is hidden',              ['meta' => ['date' => '2027-01-01']],                               false],
    ['past date alone is visible',               ['meta' => ['date' => '2026-07-18']],                               true],
    ['unparseable date is ignored',              ['meta' => ['date' => 'last week-ish']],                            true],
    ['bare meta array works too',                ['status' => 'draft'],                                              false],
];

$failed = 0;
foreach ($cases as [$label, $record, $expected]) {
    $got = Visibility::isPublic($record, $now);
    $ok = $got === $expected;
    if (!$ok) {
        $failed++;
    }
    printf("[%s] %s\n", $ok ? 'OK' : 'FAIL', $label);
}
printf("\n%d of %d passed\n", count($cases) - $failed, count($cases));
exit($failed === 0 ? 0 : 1);
