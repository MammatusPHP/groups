<?php

declare(strict_types=1);

namespace Mammatus\Tests\Groups\Composer;

use Mammatus\Groups\Contracts\LifeCycleHandler;

/**
 * Shares its short name with \Mammatus\LifeCycleEvents\Shutdown, which the generated classes import.
 */
final class Shutdown implements LifeCycleHandler
{
    public static function group(): string
    {
        return 'music';
    }

    public function start(): void
    {
        // No-op
    }

    public function stop(): void
    {
        // No-op
    }
}
