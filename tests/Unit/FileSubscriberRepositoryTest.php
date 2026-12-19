<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Newsletter\FileSubscriberRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FileSubscriberRepositoryTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/subscribers-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    public static function addresses(): array
    {
        return [
            'ipv4' => ['203.0.113.77', '203.0.113.0'],
            'ipv6' => ['2001:db8:1234:5678::9', '2001:db8:1234::'],
            'missing' => [null, null],
            'not an address' => ['unknown', null],
        ];
    }

    #[DataProvider('addresses')]
    public function testOnlyAShortenedAddressIsStored(?string $given, ?string $stored): void
    {
        $repository = new FileSubscriberRepository($this->dir);

        self::assertTrue($repository->subscribe('reader@example.com', $given, 'UA'));
        self::assertSame($stored, $repository->getAll()[0]['ip_address']);
        if ($given !== null) {
            self::assertStringNotContainsString($given, file_get_contents($this->dir . '/subscribers.json'));
        }
    }
}
