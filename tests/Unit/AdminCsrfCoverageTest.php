<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Every authenticated POST route in the admin must validate its CSRF token.
 *
 * This is written against the ROUTE TABLE rather than against a list of
 * controllers, on purpose. The gap it exists to catch was not a controller
 * anyone forgot to protect on its own -- App\Admin\SecurityController had
 * seven POST handlers and not one call to validateCsrf(), while every
 * sibling controller checked it, so the codebase looked consistent from any
 * single file. Reported privately by Ahmet Eren Yay (https://github.com/ByYay)
 * on 2026-09-04.
 *
 * Reading the route table means the next controller added without a token is
 * caught by an existing test instead of by the next reporter. There is no
 * central CSRF middleware in the router, so this test is what stands in for
 * one until there is.
 *
 * The check is a source-level assertion, which is coarse: it proves the call
 * is present, not that it guards every branch. That is deliberate -- a
 * behavioural test per handler would need a live session per route, and the
 * failure being guarded against is an ABSENT check, which is exactly what
 * this sees.
 */
final class AdminCsrfCoverageTest extends TestCase
{
    /**
     * Routes that legitimately have no CSRF token to check, with the reason.
     * Keep this empty unless a genuine case appears; an entry here is a hole
     * somebody has to justify in review.
     *
     * @var array<string, string>
     */
    private const EXEMPT = [];

    public function testEveryAdminPostRouteValidatesCsrf(): void
    {
        $routes = $this->postRoutes();

        self::assertNotEmpty(
            $routes,
            'No POST routes parsed out of public/admin/index.php -- the parser '
            . 'has drifted from the route table and this test is now blind.'
        );

        $unprotected = [];
        foreach ($routes as [$path, $class, $action]) {
            if (isset(self::EXEMPT[$path])) {
                continue;
            }
            if (!$this->methodValidatesCsrf($class, $action)) {
                $unprotected[] = sprintf('POST %s -> %s::%s', $path, $class, $action);
            }
        }

        self::assertSame(
            [],
            $unprotected,
            "Admin POST routes reachable without a CSRF token:\n  "
            . implode("\n  ", $unprotected)
        );
    }

    /**
     * The seven SecurityController routes specifically, named so a regression
     * points at the report instead of at a count.
     */
    public function testSecurityControllerPostRoutesValidateCsrf(): void
    {
        $handlers = [
            'unblock',
            'sandboxVerdict',
            'sandboxBulkBot',
            'sandboxBlacklist',
            'runSitecheck',
            'runLinkCheck',
            'runPagespeed',
        ];

        foreach ($handlers as $action) {
            self::assertTrue(
                $this->methodValidatesCsrf(\App\Admin\SecurityController::class, $action),
                "SecurityController::{$action}() changes state and must call validateCsrf()."
            );
        }
    }

    /**
     * Parse `$router->post('/path', SomeController::class, 'action')` out of
     * the admin front controller.
     *
     * @return list<array{0:string,1:class-string,2:string}>
     */
    private function postRoutes(): array
    {
        $source = file_get_contents(BIRD_PROJECT_ROOT . '/public/admin/index.php');
        self::assertIsString($source, 'Cannot read public/admin/index.php');

        preg_match_all(
            '/\$router->post\(\s*\'([^\']*)\'\s*,\s*([A-Za-z_\\\\]+)::class\s*,\s*\'([A-Za-z_]+)\'/',
            $source,
            $matches,
            PREG_SET_ORDER
        );

        $routes = [];
        foreach ($matches as $m) {
            $class = $m[2];
            if (!str_contains($class, '\\')) {
                $class = 'App\\Admin\\' . $class;
            }
            $routes[] = [$m[1], $class, $m[3]];
        }
        return $routes;
    }

    /**
     * Whether the handler's own body calls validateCsrf().
     */
    private function methodValidatesCsrf(string $class, string $action): bool
    {
        if (!class_exists($class) || !method_exists($class, $action)) {
            self::fail("Route points at {$class}::{$action}(), which does not exist.");
        }

        $method = new ReflectionMethod($class, $action);
        $file = $method->getFileName();
        if ($file === false) {
            self::fail("Cannot locate the source of {$class}::{$action}().");
        }

        $lines = file($file);
        if ($lines === false) {
            self::fail("Cannot read {$file}.");
        }

        $body = implode(
            '',
            array_slice(
                $lines,
                $method->getStartLine() - 1,
                $method->getEndLine() - $method->getStartLine() + 1
            )
        );

        return str_contains($body, 'validateCsrf');
    }
}
