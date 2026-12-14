<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests;

use EnrolmentSync\Time\AucklandTimestampParser;
use PHPUnit\Framework\TestCase;

final class AucklandTimestampParserTest extends TestCase
{
    private AucklandTimestampParser $parser;

    protected function setUp(): void
    {
        $this->parser = new AucklandTimestampParser();
    }

    public function testMarchDaylightTimeConvertsToUtc(): void
    {
        $instant = $this->parser->parse('2026-03-11T09:00:00');

        self::assertNotNull($instant);
        self::assertSame(0, $instant->getOffset());
        self::assertSame('2026-03-10T20:00:00Z', $instant->format('Y-m-d\TH:i:s\Z'));
    }

    public function testFebruaryAndNovemberSampleInstantsConvertToUtc(): void
    {
        $source = $this->parser->parse('2026-02-11T08:00:00');
        $end = $this->parser->parse('2026-11-11T17:00:00');

        self::assertNotNull($source);
        self::assertNotNull($end);
        self::assertSame('2026-02-10T19:00:00Z', $source->format('Y-m-d\TH:i:s\Z'));
        self::assertSame('2026-11-11T04:00:00Z', $end->format('Y-m-d\TH:i:s\Z'));
    }

    public function testStandardTimeInJulyConvertsWithATwelveHourOffset(): void
    {
        $instant = $this->parser->parse('2026-07-01T12:00:00');

        self::assertNotNull($instant);
        self::assertSame('2026-07-01T00:00:00Z', $instant->format('Y-m-d\TH:i:s\Z'));
    }

    public function testFractionalSecondsStayOnTheSameInstant(): void
    {
        $instant = $this->parser->parse('2026-03-11T09:00:00.5');

        self::assertNotNull($instant);
        self::assertSame('2026-03-10T20:00:00Z', $instant->format('Y-m-d\TH:i:s\Z'));
        self::assertSame('500000', $instant->format('u'));
    }

    public function testAmbiguousFallbackUsesTheEarlierUtcInstant(): void
    {
        $instant = $this->parser->parse('2026-04-05T02:30:00');

        self::assertNotNull($instant);
        self::assertSame('2026-04-04T13:30:00Z', $instant->format('Y-m-d\TH:i:s\Z'));
    }

    public function testDaylightSavingGapIsRejected(): void
    {
        self::assertNull($this->parser->parse('2026-09-27T02:30:00'));
    }

    public function testOffsetsDatesWithoutTimeAndImpossibleDaysAreRejected(): void
    {
        self::assertNull($this->parser->parse('2026-03-11T09:00:00Z'));
        self::assertNull($this->parser->parse('2026-03-11T09:00:00+13:00'));
        self::assertNull($this->parser->parse('2026-03-11 09:00:00'));
        self::assertNull($this->parser->parse('2026-03-11T09:00'));
        self::assertNull($this->parser->parse('2026-02-31T10:00:00'));
        self::assertNull($this->parser->parse(''));
    }
}
