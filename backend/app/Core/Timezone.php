<?php

namespace App\Core;

/**
 * The timezone PHP's date() and strtotime() run in.
 *
 * The backend never set one, so "today" -- for expiry checks at receiving and
 * dispensing, the near-expiry window, received dates, report ranges -- was
 * whatever php.ini said. On the development machine that is Europe/Berlin, so
 * from midnight to 07:00 in Manila the server still thought it was yesterday,
 * and the tablet (which uses the device's local date) disagreed with it.
 *
 * Applied once, from Env::load(), so the API, cron/ and bin/ all get it. In
 * order of preference:
 *   1. APP_TIMEZONE in .env, when it is a valid identifier;
 *   2. the system timezone from Administration > General Settings, as last
 *      read by GeneralSettingService (kept in the file cache, so bootstrapping
 *      never needs the database);
 *   3. Asia/Manila, GeneralSettingService::DEFAULT_TIMEZONE.
 */
class Timezone
{
    public const CACHE_KEY = 'system_timezone';

    private const DEFAULT_TIMEZONE = 'Asia/Manila';

    public static function apply(): string
    {
        $timezone = self::resolve();
        date_default_timezone_set($timezone);
        return $timezone;
    }

    public static function resolve(): string
    {
        $configured = $_ENV['APP_TIMEZONE'] ?? $_SERVER['APP_TIMEZONE'] ?? getenv('APP_TIMEZONE');
        if (is_string($configured) && self::isValid(trim($configured))) {
            return trim($configured);
        }

        try {
            $cached = Cache::get(self::CACHE_KEY);
        } catch (\Throwable $e) {
            $cached = null;
        }
        if (is_string($cached) && self::isValid($cached)) {
            return $cached;
        }

        return self::DEFAULT_TIMEZONE;
    }

    /** Remember the General Settings timezone for the next request's bootstrap. */
    public static function remember(?string $timezone): void
    {
        if (!is_string($timezone) || !self::isValid($timezone)) {
            return;
        }

        try {
            if (Cache::get(self::CACHE_KEY) !== $timezone) {
                Cache::set(self::CACHE_KEY, $timezone, 30 * 86400);
            }
        } catch (\Throwable $e) {
            // The cache folder is not writable: the default still applies.
        }
    }

    public static function isValid(string $timezone): bool
    {
        return $timezone !== '' && in_array($timezone, \DateTimeZone::listIdentifiers(), true);
    }
}
