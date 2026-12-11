<?php

namespace Ceneka\Arca\Tests\Unit;

use Ceneka\Arca\Tickets\FileLock;
use PHPUnit\Framework\TestCase;

final class FileLockTest extends TestCase
{
    private string $directory;

    private FileLock $lock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/arca-php-locks-'.bin2hex(random_bytes(6));
        $this->lock = new FileLock($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $file) {
            unlink($file);
        }

        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }

        parent::tearDown();
    }

    public function test_it_runs_the_callback_and_returns_its_value(): void
    {
        $this->assertSame('done', $this->lock->synchronized('ticket', fn (): string => 'done'));
    }

    public function test_it_creates_a_lock_file_per_key(): void
    {
        $this->lock->synchronized('ticket-one', fn (): null => null);
        $this->lock->synchronized('ticket-two', fn (): null => null);

        $files = glob($this->directory.'/*.lock');

        $this->assertIsArray($files);
        $this->assertCount(2, $files);
    }

    public function test_the_lock_is_released_when_the_callback_fails(): void
    {
        try {
            $this->lock->synchronized('ticket', function (): void {
                throw new \RuntimeException('boom');
            });
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertSame('again', $this->lock->synchronized('ticket', fn (): string => 'again'));
    }

    public function test_a_lock_can_be_taken_twice_sequentially(): void
    {
        $this->assertSame(1, $this->lock->synchronized('ticket', fn (): int => 1));
        $this->assertSame(2, $this->lock->synchronized('ticket', fn (): int => 2));
    }

    public function test_different_keys_can_be_nested(): void
    {
        $result = $this->lock->synchronized('outer', fn (): string => $this->lock->synchronized(
            'inner',
            fn (): string => 'nested',
        ));

        $this->assertSame('nested', $result);
    }
}
