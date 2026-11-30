<?php

namespace App\Enums;

use Carbon\Carbon;

enum TrackStatus: string
{
    case Upcoming = 'upcoming';
    case Active   = 'active';
    case Expired  = 'expired';

    /**
     * Derive status purely from dates, using the user's timezone.
     *
     * @param  string|\DateTimeInterface  $startDate
     * @param  int                        $durationDays
     * @param  string                     $timezone      IANA timezone string
     */
    public static function calculate(
        string|\DateTimeInterface $startDate,
        int $durationDays,
        string $timezone = 'UTC',
    ): self {
        $tz = new \DateTimeZone($timezone);
        $todayDate = Carbon::now($tz)->toDateString();
        $startDateStr = $startDate instanceof \DateTimeInterface
            ? $startDate->format('Y-m-d')
            : Carbon::parse($startDate)->toDateString();
        $endDateStr = Carbon::createFromFormat('!Y-m-d', $startDateStr, $tz)
            ->addDays($durationDays - 1)
            ->toDateString();

        if ($todayDate < $startDateStr) {
            return self::Upcoming;
        }

        if ($todayDate > $endDateStr) {
            return self::Expired;
        }

        return self::Active;
    }
}
