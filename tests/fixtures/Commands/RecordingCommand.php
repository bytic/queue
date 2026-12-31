<?php

namespace ByTIC\Queue\Tests\Fixtures\Commands;

/**
 * Remembers its calls and fails as often as asked.
 */
class RecordingCommand
{
    public static array $calls = [];

    public static int $failures = 0;

    public static function handle(...$arguments)
    {
        self::$calls[] = $arguments;
        if (self::$failures > 0) {
            self::$failures--;
            throw new \RuntimeException('Not this time');
        }
    }
}
