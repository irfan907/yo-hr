<?php

namespace App\Modules\Business;

use App\Models\Location;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Lets the owner of a test copy pretend it is another time or place.
 * It can never be switched on in production.
 */
class TestTools
{
    private const SECONDS_AHEAD = 'test-tools.seconds-ahead';

    private const PLACE = 'test-tools.place';

    public static function isEnabled(): bool
    {
        return config('app.test_tools') && ! app()->isProduction();
    }

    /**
     * Middleware. It runs inside the session middleware, so logins keep using the real time.
     */
    public function handle(Request $request, Closure $next): mixed
    {
        return self::atPretendTime(fn () => $next($request));
    }

    public static function atPretendTime(Closure $work): mixed
    {
        $secondsAhead = self::isEnabled() ? (int) Cache::get(self::SECONDS_AHEAD) : 0;

        if ($secondsAhead === 0) {
            return $work();
        }

        $before = Carbon::getTestNow();
        Carbon::setTestNow(now()->addSeconds($secondsAhead));

        try {
            return $work();
        } finally {
            Carbon::setTestNow($before);
        }
    }

    /**
     * @param  CarbonImmutable|null  $time  null goes back to the real time
     */
    public static function pretendTime(?CarbonImmutable $time): void
    {
        $realTime = now()->subSeconds((int) Cache::get(self::SECONDS_AHEAD));

        Cache::forever(self::SECONDS_AHEAD, $time ? (int) $realTime->diffInSeconds($time) : 0);
    }

    public static function isPretendingTime(): bool
    {
        return (int) Cache::get(self::SECONDS_AHEAD) !== 0;
    }

    /**
     * @param  string|null  $place  a location's id, "far_away", "inaccurate", or null for where the phone really is
     */
    public static function pretendPlace(?string $place): void
    {
        Cache::forever(self::PLACE, $place);
    }

    public static function place(): ?string
    {
        return Cache::get(self::PLACE);
    }

    /**
     * @param  array{latitude: float, longitude: float, accuracy: float}  $position  where the phone says it is
     * @return array{latitude: float, longitude: float, accuracy: float}
     */
    public static function position(array $position): array
    {
        $place = self::isEnabled() ? self::place() : null;

        return match (true) {
            $place === null => $position,
            $place === 'far_away' => ['latitude' => 0.0, 'longitude' => 0.0, 'accuracy' => 5.0],
            $place === 'inaccurate' => [...$position, 'accuracy' => 50_000_000.0],
            default => [...Location::query()->whereKey($place)->firstOrFail()->only(['latitude', 'longitude']), 'accuracy' => 5.0],
        };
    }
}
