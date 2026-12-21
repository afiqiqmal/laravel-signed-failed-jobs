<?php

declare(strict_types=1);

namespace Afiqiqmal\SignedFailedJobs\Tests\Fixtures;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;

final class FailingJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    public static bool $fails = true;

    public static int $done = 0;

    public int $tries = 1;

    public function __construct(public string $name = 'Zoë 日本 😀') {}

    public function handle(): void
    {
        self::$fails ? throw new RuntimeException('It failed.') : self::$done++;
    }
}
