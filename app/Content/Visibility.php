<?php

declare(strict_types=1);

namespace App\Content;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Is a page-like record (a page, or an item of a site-local content type served by PageRepository)
 * visible to the public?
 *
 * WHY THIS EXISTS. The admin offers `status: draft | published | scheduled` for pages (URL Inventory
 * edit modal) and the dashboard counts "pages with status = draft", but until 3.3.13 no public route
 * looked at it: PageRepository::find returned the file and PageController / ContentTypeController
 * rendered it, so a page saved as a draft was live at its address and listed in sitemap.xml.
 * Articles never had this problem because ArticleRepository::isPublished filters them; this applies
 * the same rules to everything else, in one place, so the controllers and the sitemap agree.
 *
 * Rules, the same as ArticleRepository::isPublished:
 *   - status draft                      -> hidden
 *   - a publish moment in the future    -> hidden (publish_at, then scheduled_at, then date)
 *   - status scheduled with no moment   -> hidden
 *   - anything else                     -> visible
 * The filter is applied by the public callers, NOT inside PageRepository: the admin lists and edits
 * drafts through the same repository and must keep seeing them.
 */
final class Visibility
{
    /**
     * @param array<string, mixed> $item A repository record (with `meta`) or a bare meta array.
     */
    public static function isPublic(array $item, ?DateTimeImmutable $now = null): bool
    {
        $meta = is_array($item['meta'] ?? null) ? $item['meta'] + $item : $item;
        $status = strtolower(trim((string) ($meta['status'] ?? 'published')));
        if ($status === 'draft') {
            return false;
        }

        $tz = new DateTimeZone('UTC');
        $now ??= new DateTimeImmutable('now', $tz);
        $moment = null;
        foreach (['publish_at', 'scheduled_at', 'date'] as $key) {
            $moment = self::parse($meta[$key] ?? null, $tz);
            if ($moment !== null) {
                break;
            }
        }

        if ($moment === null) {
            return $status !== 'scheduled';
        }
        return $moment <= $now;
    }

    /**
     * Does the current request carry a valid signed preview link for this path?
     * `$path` is the URL path without slashes at either end ("about", "use-cases/training"), the same
     * string the token was signed over: PreviewToken::sign($path, $expires), as the admin does for
     * articles with "<category>/<slug>".
     */
    public static function previewAllowed(string $path): bool
    {
        if ((string) ($_GET['preview'] ?? '') !== '1') {
            return false;
        }
        return \App\Support\PreviewToken::verify(
            trim($path, '/'),
            (string) ($_GET['token'] ?? ''),
            (int) ($_GET['expires'] ?? 0),
        );
    }

    private static function parse(mixed $value, DateTimeZone $tz): ?DateTimeImmutable
    {
        if ($value instanceof DateTimeImmutable) {
            return $value;
        }
        if (is_int($value)) {
            return (new DateTimeImmutable('@' . $value))->setTimezone($tz);
        }
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return new DateTimeImmutable(trim($value), $tz);
        } catch (\Exception) {
            return null;
        }
    }
}
