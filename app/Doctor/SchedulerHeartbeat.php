<?php

declare(strict_types=1);

namespace App\Doctor;

use Illuminate\Support\Facades\Cache;

class SchedulerHeartbeat
{
    public const string CACHE_KEY = 'doctor.scheduler-heartbeat';

    /**
     * Record that the scheduler ran now; the scheduler calls this every minute.
     */
    public function __invoke(): void
    {
        Cache::forever(self::CACHE_KEY, now()->getTimestamp());
    }

    /**
     * Seconds since the last heartbeat, or null when none was ever recorded.
     */
    public static function ageInSeconds(): ?int
    {
        $timestamp = Cache::get(self::CACHE_KEY);

        // Redis gives numbers back as strings
        return is_numeric($timestamp) ? max(0, now()->getTimestamp() - (int) $timestamp) : null;
    }
}
