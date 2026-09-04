<?php

declare(strict_types=1);

/**
 * Anti-bot ingest configuration.
 *
 * The visits.db SQLite database is fed by scripts/parse-access-log.php from
 * the nginx access log and is read by scripts/auto-blacklist.php to identify
 * scanner patterns. It powers /admin/blacklist + /admin/sandbox.
 *
 * It is NOT a user-facing analytics dashboard -- those live in Statio
 * (see STATIO_* in .env). This config only controls retention so the
 * SQLite file does not grow without bound.
 */

$env = static function (string $key) {
    $v = $_ENV[$key] ?? getenv($key);
    if ($v === false || $v === "") {
        return null;
    }
    return $v;
};

return [
    // Number of rows kept in visits.db. Enforced by a SQLite trigger AFTER
    // INSERT, so the cap holds even under spike traffic. Set 0 for unlimited
    // (only on disks with room to spare). Required.
    "retention_visits" => $env("ANALYTICS_RETENTION_VISITS") !== null
        ? (int) $env("ANALYTICS_RETENTION_VISITS")
        : null,

    // Number of rows kept in the events table of the same database, written
    // by public/api/track-event.php. Same trigger mechanism as visits.
    //
    // Unlike retention_visits this has a default and is NOT required: the
    // table predates the cap, so demanding a new env var would turn every
    // existing site's tracking endpoint into a 500 on upgrade. The events
    // table went uncapped until 2026-09 and that was the bug -- an
    // unauthenticated caller could grow the file until the disk ran out.
    "retention_events" => $env("ANALYTICS_RETENTION_EVENTS") !== null
        ? (int) $env("ANALYTICS_RETENTION_EVENTS")
        : 50000,
];
