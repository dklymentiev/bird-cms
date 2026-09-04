<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Admin\MediaController;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * An upload is stored under an extension the SERVER chose.
 *
 * The media handler checked the detected MIME type and then kept whatever
 * extension the caller had typed, so a valid GIF named `shell.php` was
 * written to public/assets as `shell.php`. The bundled Nginx config sends
 * any existing `.php` path to PHP-FPM, so the stored bytes became code the
 * moment the path was requested -- a GIF/PHP polyglot passes the MIME check
 * because `GIF89a;` is a legal prefix in front of `<?php`.
 *
 * Reported privately by Ahmet Eren Yay (https://github.com/ByYay) on
 * 2026-09-04, against 3.3.4, and still present in 3.3.6.
 *
 * The upload also requires an administrator session, and the project's
 * security policy puts "an authenticated admin uploads something malicious"
 * out of scope. That is a scoping decision about credit, not a reason to
 * leave a path from CMS administration to PHP execution open, so the
 * behaviour is fixed and pinned here.
 */
final class MediaUploadFilenameTest extends TestCase
{
    private ReflectionMethod $method;
    private MediaController $controller;

    protected function setUp(): void
    {
        // The constructor builds an Auth and starts a session; none of that
        // matters to filename derivation, which is pure.
        $this->controller = (new ReflectionClass(MediaController::class))
            ->newInstanceWithoutConstructor();
        $this->method = new ReflectionMethod(MediaController::class, 'safeMediaFilename');
        $this->method->setAccessible(true);
    }

    private function stored(string $original, string $mime): string
    {
        return (string) $this->method->invoke($this->controller, $original, $mime);
    }

    /**
     * The reported case, exactly.
     */
    public function testPhpExtensionDoesNotSurviveAGifUpload(): void
    {
        $stored = $this->stored('shell.php', 'image/gif');

        self::assertSame('shell.gif', $stored);
        self::assertStringEndsNotWith('.php', $stored);
    }

    /**
     * @return iterable<string, array{0:string, 1:string, 2:string}>
     */
    public static function dangerousNames(): iterable
    {
        yield 'plain php'        => ['shell.php', 'image/gif', 'shell.gif'];
        yield 'uppercase php'    => ['SHELL.PHP', 'image/gif', 'shell.gif'];
        yield 'php variant'      => ['shell.phtml', 'image/png', 'shell.png'];
        yield 'double extension' => ['shell.php.gif', 'image/gif', 'shell-php.gif'];
        yield 'trailing dot'     => ['shell.php.', 'image/jpeg', 'shell-php.jpg'];
        yield 'no extension'     => ['photo', 'image/webp', 'photo.webp'];
        yield 'wrong extension'  => ['photo.png', 'image/jpeg', 'photo.jpg'];
    }

    /**
     * @dataProvider dangerousNames
     */
    public function testExtensionComesFromTheDetectedType(
        string $original,
        string $mime,
        string $expected
    ): void {
        self::assertSame($expected, $this->stored($original, $mime));
    }

    /**
     * A name that sanitizes away to nothing must not produce a dotfile or a
     * bare extension.
     */
    public function testNameThatSanitizesToNothingGetsAGeneratedBase(): void
    {
        foreach (['.php', '...', '---'] as $original) {
            $stored = $this->stored($original, 'image/gif');

            self::assertStringEndsWith('.gif', $stored);
            self::assertStringStartsWith('upload-', $stored);
            self::assertStringStartsNotWith('.', $stored);
        }
    }

    /**
     * Every accepted MIME type needs a mapping. If someone widens
     * $allowedTypes without widening MIME_EXTENSIONS, uploads of the new type
     * would throw at the moment a user tries one; catch that here instead.
     */
    public function testEveryAllowedTypeHasASafeExtension(): void
    {
        $allowed = (new ReflectionClass(MediaController::class))
            ->getProperty('allowedTypes');
        $allowed->setAccessible(true);

        $types = $allowed->getValue(
            (new ReflectionClass(MediaController::class))->newInstanceWithoutConstructor()
        );

        foreach ($types as $mime) {
            $stored = $this->stored('example.php', $mime);
            self::assertStringEndsNotWith(
                '.php',
                $stored,
                "Accepted MIME type {$mime} has no entry in MIME_EXTENSIONS."
            );
        }
    }
}
