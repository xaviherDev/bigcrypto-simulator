<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Trading\Domain\OrderTrigger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OrderTriggerTest extends TestCase
{
    /** @return iterable<string, array{string, string, string, string, bool}> */
    public static function triggerCases(): iterable
    {
        yield 'limit buy below target' => ['LIMIT', 'BUY', '100', '99', true];
        yield 'limit buy above target' => ['LIMIT', 'BUY', '100', '101', false];
        yield 'limit sell above target' => ['LIMIT', 'SELL', '100', '101', true];
        yield 'limit sell below target' => ['LIMIT', 'SELL', '100', '99', false];
        yield 'stop loss below target' => ['STOP_LOSS', 'SELL', '100', '99', true];
        yield 'stop loss above target' => ['STOP_LOSS', 'SELL', '100', '101', false];
        yield 'buy stop loss unsupported' => ['STOP_LOSS', 'BUY', '100', '99', false];
    }

    #[DataProvider('triggerCases')]
    public function testEvaluatesOrderTrigger(
        string $type,
        string $side,
        string $target,
        string $market,
        bool $expected,
    ): void {
        self::assertSame($expected, (new OrderTrigger())->isTriggered($type, $side, $target, $market));
    }
}

