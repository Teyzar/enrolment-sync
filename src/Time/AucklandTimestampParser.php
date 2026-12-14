<?php

declare(strict_types=1);

namespace EnrolmentSync\Time;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Parses institution-local timestamps and returns UTC instants.
 *
 * Accepted values are ISO-8601 local datetimes with no offset: YYYY-MM-DDTHH:MM:SS
 * and an optional fraction of up to six digits. A wall time that does not exist
 * in Pacific/Auckland is rejected. When a wall time occurs twice because clocks
 * go back, the earlier UTC instant is kept.
 */
final readonly class AucklandTimestampParser
{
    private const string PATTERN = '/^(?<wall>\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.(?<fraction>\d{1,6}))?$/';

    private DateTimeZone $auckland;

    private DateTimeZone $utc;

    public function __construct()
    {
        $this->auckland = new DateTimeZone('Pacific/Auckland');
        $this->utc = new DateTimeZone('UTC');
    }

    public function parse(string $value): ?DateTimeImmutable
    {
        $value = trim($value);
        if (preg_match(self::PATTERN, $value, $matches) !== 1) {
            return null;
        }

        $wall = $matches['wall'];
        $fraction = $matches['fraction'] ?? '';
        $local = DateTimeImmutable::createFromFormat(
            '!Y-m-d\TH:i:s.u',
            $wall . '.' . str_pad($fraction, 6, '0'),
            $this->auckland,
        );

        if (!$local instanceof DateTimeImmutable) {
            return null;
        }

        if ($local->format('Y-m-d\TH:i:s') !== $wall) {
            return null;
        }

        $instant = $local->setTimezone($this->utc);
        $earlier = $instant->modify('-1 hour')->setTimezone($this->auckland);
        if ($earlier->format('Y-m-d\TH:i:s') === $wall) {
            return $earlier->setTimezone($this->utc);
        }

        return $instant;
    }
}
