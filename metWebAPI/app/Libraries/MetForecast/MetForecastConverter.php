<?php

namespace App\Libraries\MetForecast;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Converts a MET Norway Locationforecast 2.0 response (GeoJSON) into daily and
 * hourly rows in the shape of our daily_forecast / hourly_forecast tables.
 *
 * Port of ProcessWeather.py: same weather labels, daily min/max, time-weighted
 * humidity and wind averages, and daytime symbol selection. Wind is km/h.
 */
class MetForecastConverter
{
    private const HOUR = 3600;

    private DateTimeZone $timezone;

    public function __construct(string $timezone = 'Africa/Maseru')
    {
        $this->timezone = new DateTimeZone($timezone);
    }

    /**
     * @param array             $geojson Decoded MET response.
     * @param DateTimeImmutable $now     Hourly rows before the current hour are dropped.
     *
     * @return array{daily: list<array>, hourly: array<string, list<array>>}
     *         daily rows keyed by field name; hourly rows grouped by local date (Y-m-d).
     */
    public function convert(array $geojson, DateTimeImmutable $now): array
    {
        $records = $this->records($geojson);
        if ($records === []) {
            return ['daily' => [], 'hourly' => []];
        }

        $localNow  = $now->setTimezone($this->timezone);
        $hourStart = $localNow->setTime((int) $localNow->format('H'), 0)->getTimestamp();

        // Hourly rows: every timestep with a temperature, from the current hour on
        // (hourly for ~2.5 days, then every 6 hours).
        $hourly = [];
        foreach ($records as [$t, $data]) {
            $instant = $data['instant']['details'] ?? [];
            if ($t < $hourStart || ! isset($instant['air_temperature'])) {
                continue;
            }
            [$code, $precipitation] = $this->periodSummary($data);
            $local                  = $this->local($t);
            $hourly[$local->format('Y-m-d')][] = [
                'time'          => $local->format('H:i:s'),
                'temperature'   => $this->rounded($instant['air_temperature']),
                'humidity'      => $this->rounded($instant['relative_humidity'] ?? null),
                'wind_speed'    => isset($instant['wind_speed']) ? $this->rounded($instant['wind_speed'] * 3.6) : null,
                'precipitation' => $precipitation,
                'weather'       => $this->translate($code),
                'symbol_code'   => $code,
            ];
        }

        // Daily rows: from today until the last day the forecast fully covers.
        $daily = [];
        $day   = $localNow->setTime(0, 0);
        $last  = $this->local(end($records)[0])->setTime(0, 0);
        for (; $day <= $last; $day = $day->modify('+1 day')) {
            $start = $day->getTimestamp();
            $end   = $day->modify('+1 day')->getTimestamp();
            if (! $this->coversDay($records, $start, $end)) {
                continue;
            }
            $values = $this->dailyValues($records, $start, $end);
            if ($values['min_temperature'] === null) {
                continue;
            }
            // Late in the day MET has no period covering today's daytime: use the
            // first period symbol left in the day instead of leaving it blank.
            $code    = $this->dailySymbol($records, $start) ?? $this->firstSymbol($records, $start, $end);
            $daily[] = ['date' => $day->format('Y-m-d')] + $values + [
                'weather'     => $this->translate($code),
                'symbol_code' => $code,
            ];
        }

        return ['daily' => $daily, 'hourly' => $hourly];
    }

    /** MET symbol code -> the label our forecasters use (same mapping as ProcessWeather.py). */
    public function translate(?string $code): ?string
    {
        if (! $code) {
            return null;
        }

        return match (true) {
            str_contains($code, 'thunder')      => 'T/SHOWER',
            str_contains($code, 'sleet')        => 'SLEET',
            str_contains($code, 'snow')         => 'SNOW',
            str_contains($code, 'rain')         => 'RAIN',
            str_contains($code, 'fog')          => 'FOG',
            str_contains($code, 'partlycloudy') => 'PCLOUDY',
            str_contains($code, 'cloudy')       => 'CLOUDY',
            str_starts_with($code, 'clearsky'), str_starts_with($code, 'fair')
                => str_ends_with($code, '_night') ? 'CLEAR' : 'SUNNY',
            default => null,
        };
    }

    /** @return list<array{0:int,1:array}> [unix time, data] sorted by time. */
    private function records(array $geojson): array
    {
        $records = [];
        foreach ($geojson['properties']['timeseries'] ?? [] as $step) {
            if (! isset($step['time'], $step['data'])) {
                continue;
            }
            $time = strtotime($step['time']);
            if ($time !== false) {
                $records[] = [$time, $step['data']];
            }
        }
        usort($records, static fn ($a, $b) => $a[0] <=> $b[0]);

        return $records;
    }

    /**
     * Symbol and precipitation for the period starting at a timestep: the shortest
     * period available (1 h while the forecast is hourly, then 6 h, then 12 h).
     *
     * @return array{0: ?string, 1: ?float}
     */
    private function periodSummary(array $data): array
    {
        foreach ([1, 6, 12] as $hours) {
            $period = $data["next_{$hours}_hours"] ?? null;
            $code   = $period['summary']['symbol_code'] ?? null;
            if ($code) {
                $precipitation = $period['details']['precipitation_amount'] ?? null;

                return [$code, $precipitation === null ? null : (float) $precipitation];
            }
        }

        return [null, null];
    }

    /** A day is kept if the forecast reaches its evening (avoids a lone 00:00 step at the end). */
    private function coversDay(array $records, int $start, int $end): bool
    {
        foreach ($records as [$t]) {
            if ($t >= $start + 18 * self::HOUR && $t < $end) {
                return true;
            }
        }

        return false;
    }

    /** Port of daily_values(): min/max temperature, time-weighted humidity and wind (km/h). */
    private function dailyValues(array $records, int $start, int $end): array
    {
        $temps   = [];
        $sums    = ['relative_humidity' => 0.0, 'wind_speed' => 0.0];
        $weights = ['relative_humidity' => 0.0, 'wind_speed' => 0.0];
        $count   = count($records);

        foreach ($records as $i => [$t, $data]) {
            $instant = $data['instant']['details'] ?? [];
            if ($t >= $start && $t < $end && isset($instant['air_temperature'])) {
                $temps[] = $instant['air_temperature'];
            }
            if ($t >= $start && $t + 6 * self::HOUR <= $end) {
                $six = $data['next_6_hours']['details'] ?? [];
                foreach (['air_temperature_min', 'air_temperature_max'] as $key) {
                    if (isset($six[$key])) {
                        $temps[] = $six[$key];
                    }
                }
            }
            if ($i + 1 < $count) {
                $hours = max(0, (min($end, $records[$i + 1][0]) - max($start, $t)) / self::HOUR);
                foreach (array_keys($sums) as $key) {
                    if (isset($instant[$key])) {
                        $sums[$key] += $hours * $instant[$key];
                        $weights[$key] += $hours;
                    }
                }
            }
        }

        return [
            'min_temperature' => $temps ? $this->rounded(min($temps)) : null,
            'max_temperature' => $temps ? $this->rounded(max($temps)) : null,
            'humidity'        => $weights['relative_humidity'] ? $this->rounded($sums['relative_humidity'] / $weights['relative_humidity']) : null,
            'wind_speed'      => $weights['wind_speed'] ? $this->rounded(3.6 * $sums['wind_speed'] / $weights['wind_speed']) : null,
        ];
    }

    /**
     * Port of daily_symbol(): the 12-hour summary that best overlaps 06:00-18:00
     * local time, preferring periods starting at/after 06:00 and closest to it.
     */
    private function dailySymbol(array $records, int $start): ?string
    {
        $target = $start + 6 * self::HOUR;
        $end    = $target + 12 * self::HOUR;
        $best   = null;

        foreach ($records as [$t, $data]) {
            $code    = $data['next_12_hours']['summary']['symbol_code'] ?? null;
            $overlap = min($end, $t + 12 * self::HOUR) - max($target, $t);
            if (! $code || $overlap <= 0) {
                continue;
            }
            $key = [$overlap, $t >= $target ? 1 : 0, -abs($t - $target), $t];
            if ($best === null || $key > $best[0]) {
                $best = [$key, $code];
            }
        }

        return $best[1] ?? null;
    }

    /** Symbol of the first timestep in [start, end), preferring its longest period summary. */
    private function firstSymbol(array $records, int $start, int $end): ?string
    {
        foreach ($records as [$t, $data]) {
            if ($t < $start || $t >= $end) {
                continue;
            }
            foreach ([12, 6, 1] as $hours) {
                $code = $data["next_{$hours}_hours"]['summary']['symbol_code'] ?? null;
                if ($code) {
                    return $code;
                }
            }
        }

        return null;
    }

    private function local(int $timestamp): DateTimeImmutable
    {
        return (new DateTimeImmutable('@' . $timestamp))->setTimezone($this->timezone);
    }

    private function rounded(int|float|null $value): ?int
    {
        return $value === null ? null : (int) round($value, 0, PHP_ROUND_HALF_UP);
    }
}
