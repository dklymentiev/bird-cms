<?php

declare(strict_types=1);

/**
 * Lead capture -- RETIRED engine endpoint.
 *
 * Lead forwarding is no longer the engine's concern. It used to POST to a
 * Statio backend with bearer auth from inside the shared engine; that coupled
 * the open-source engine to one vendor AND broke when the backend moved to
 * HMAC signing. Lead capture now lives at the SITE level: a real, git-tracked,
 * replaceable `public/lead-proxy.php` that install-site.sh scaffolds into every
 * new site (and that a site owner can rewrite for any vendor).
 *
 * This stub stays only so legacy themes that still POST to /api/lead.php fail
 * loudly and discoverably instead of silently 401-ing against the old contract.
 * Point your form at `/lead-proxy.php`.
 */

header('Content-Type: application/json; charset=UTF-8');
http_response_code(501);
echo json_encode([
    'ok'      => false,
    'success' => false,
    'error'   => 'endpoint_retired',
    'hint'    => 'Engine no longer forwards leads. Point the form at /lead-proxy.php (site-level proxy).',
], JSON_UNESCAPED_SLASHES);
