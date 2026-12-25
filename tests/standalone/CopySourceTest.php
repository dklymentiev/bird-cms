<?php
/**
 * Standalone test for copy_source(): off unless the site asks for it, safe with any site name.
 * What the script does in a browser is covered by tests/browser/copy_source.py.
 *
 *   php tests/standalone/CopySourceTest.php
 */

declare(strict_types=1);

namespace App\Support {
    final class Config
    {
        /** @var array<string, mixed> */
        public static array $values = [];

        public static function get(string $key, mixed $default = null): mixed
        {
            return self::$values[$key] ?? $default;
        }
    }
}

namespace {
    use App\Support\Config;

    define('ENGINE_THEMES_PATH', dirname(__DIR__, 2) . '/themes');
    require_once dirname(__DIR__, 2) . '/app/Support/helpers.php';

    $failed = 0;
    $check = static function (string $name, bool $ok) use (&$failed): void {
        echo ($ok ? '[OK]   ' : '[FAIL] ') . $name . "\n";
        $failed += $ok ? 0 : 1;
    };

    Config::$values = ['site_name' => 'My Site'];
    $check('no setting: nothing on the page', copy_source() === '');

    Config::$values['copy_source'] = false;
    $check('set to false: nothing on the page', copy_source() === '');

    Config::$values['copy_source'] = true;
    $check('set to true: script with the label and the site name', str_contains(copy_source(), '{"label":"Source","site":"My Site"}'));
    $check('label in another language', str_contains(copy_source('Quelle'), '"label":"Quelle"'));

    Config::$values['site_name'] = '</script><b>"Tom & Co"';
    $check('a site name cannot close the script tag', substr_count(copy_source(), '</script>') === 1);

    $layout = (string) file_get_contents(ENGINE_THEMES_PATH . '/tailwind/layouts/base.php');
    $check('the default theme calls the helper', str_contains($layout, '<?= copy_source() ?>'));

    exit($failed === 0 ? 0 : 1);
}
