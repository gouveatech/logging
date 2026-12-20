<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Tests;

use GouveaTech\Logging\Handler\InMemoryHandler;
use GouveaTech\Logging\Level;
use GouveaTech\Logging\LogManager;
use GouveaTech\Logging\Logger;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

final class LevelTest extends TestCase
{
    public function testSeveritiesAreStrictlyOrderedAndRoundTripThroughPsrNames(): void
    {
        $ordered = [Level::Debug, Level::Info, Level::Notice, Level::Warning, Level::Error, Level::Critical, Level::Alert, Level::Emergency];
        $previous = 0;
        foreach ($ordered as $level) {
            $this->assertGreaterThan($previous, $level->value);
            $this->assertSame($level, Level::fromPsr($level->psr()));
            $previous = $level->value;
        }
        $this->assertSame([
            LogLevel::DEBUG, LogLevel::INFO, LogLevel::NOTICE, LogLevel::WARNING,
            LogLevel::ERROR, LogLevel::CRITICAL, LogLevel::ALERT, LogLevel::EMERGENCY,
        ], array_map(static fn (Level $level): string => $level->psr(), $ordered));
    }

    public function testIsAtLeastComparesSeverity(): void
    {
        $this->assertTrue(Level::Error->isAtLeast(Level::Warning));
        $this->assertTrue(Level::Error->isAtLeast(Level::Error));
        $this->assertFalse(Level::Notice->isAtLeast(Level::Warning));
    }

    public function testAManagerCopyCanReplaceOrAddAChannelWithoutChangingTheOriginal(): void
    {
        $original = new Logger('app');
        $memory = new InMemoryHandler();
        $manager = new LogManager(['app' => $original], 'app');

        $extended = $manager->withChannel('audit', new Logger('audit', [$memory]));
        $extended->channel('audit')->info('x');

        $this->assertFalse($manager->has('audit'));
        $this->assertTrue($extended->has('audit'));
        $this->assertCount(1, $memory->records());
        $this->assertSame($original, $extended->channel('app'));
    }
}
