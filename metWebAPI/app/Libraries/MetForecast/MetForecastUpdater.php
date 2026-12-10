<?php

namespace App\Libraries\MetForecast;

use App\Models\MetDailyForecastModel;
use App\Models\MetForecastFetchModel;
use App\Models\MetHourlyForecastModel;
use CodeIgniter\Database\BaseConnection;
use Config\MetForecast;
use DateTimeImmutable;
use Throwable;

/**
 * Refreshes the stored MET Norway fallback forecast for one location, respecting
 * MET's Expires header (and a minimum refresh interval) between requests.
 */
class MetForecastUpdater
{
    public const UPDATED   = 'updated';
    public const UNCHANGED = 'unchanged';
    public const SKIPPED   = 'skipped';

    public function __construct(
        private readonly MetForecast $config,
        private readonly MetLocationForecastClient $client,
        private readonly MetForecastConverter $converter,
        private readonly BaseConnection $db,
        private readonly MetForecastFetchModel $fetches = new MetForecastFetchModel(),
        private readonly MetDailyForecastModel $daily = new MetDailyForecastModel(),
        private readonly MetHourlyForecastModel $hourly = new MetHourlyForecastModel(),
    ) {
    }

    /**
     * @param array $location Row from `locations` (id, latitude, longitude).
     *
     * @return string One of UPDATED, UNCHANGED (MET says 304) or SKIPPED (cached data still valid).
     *
     * @throws Throwable when the request or the conversion fails (the error is also stored).
     */
    public function update(array $location, bool $force = false): string
    {
        $now   = new DateTimeImmutable();
        $fetch = $this->fetches->where('location_id', $location['id'])->first();

        if (! $force && $fetch && $fetch['expires_at'] && strtotime($fetch['expires_at']) > $now->getTimestamp()) {
            return self::SKIPPED;
        }

        $state = [
            'location_id' => $location['id'],
            'latitude'    => round((float) $location['latitude'], 4),
            'longitude'   => round((float) $location['longitude'], 4),
            'fetched_at'  => $now->format('Y-m-d H:i:s'),
        ];
        // Only send If-Modified-Since for the same coordinates.
        $sameCoordinates = $fetch
            && (float) $fetch['latitude'] === $state['latitude']
            && (float) $fetch['longitude'] === $state['longitude'];

        try {
            $response = $this->client->fetch(
                $state['latitude'],
                $state['longitude'],
                $sameCoordinates && ! $force ? $fetch['last_modified'] : null,
            );

            $minimumNext          = $now->getTimestamp() + $this->config->minRefreshMinutes * 60;
            $state['expires_at']    = date('Y-m-d H:i:s', max($minimumNext, $response['expires'] ?? 0));
            $state['last_modified'] = $response['last_modified'];
            $state['last_error']    = null;

            if ($response['status'] === 304) {
                $this->saveState($fetch, $state);

                return self::UNCHANGED;
            }

            $converted = $this->converter->convert($response['body'], $now);
            $updatedAt = $response['body']['properties']['meta']['updated_at'] ?? null;
            $state['met_updated_at'] = $updatedAt ? date('Y-m-d H:i:s', strtotime($updatedAt)) : null;

            if ($converted['daily'] === []) {
                throw new \RuntimeException('MET Norway response contained no usable forecast days.');
            }

            // All-or-nothing: never leave a location with a half-written forecast.
            $this->db->transBegin();
            try {
                $this->store((int) $location['id'], $converted);
                $this->saveState($fetch, $state);
                if ($this->db->transStatus() === false) {
                    throw new \RuntimeException('Database error while storing the MET forecast.');
                }
                $this->db->transCommit();
            } catch (Throwable $e) {
                $this->db->transRollback();

                throw $e;
            }

            return self::UPDATED;
        } catch (Throwable $e) {
            // Retry after the minimum interval rather than hammering MET.
            $state['expires_at'] = date('Y-m-d H:i:s', $now->getTimestamp() + $this->config->minRefreshMinutes * 60);
            $state['last_error'] = substr($e->getMessage(), 0, 1000);
            unset($state['last_modified']);
            $this->saveState($fetch, $state);

            throw $e;
        }
    }

    /** Replaces the location's stored MET forecast with the converted one. */
    private function store(int $locationId, array $converted): void
    {
        // Hourly rows go with their daily rows (ON DELETE CASCADE).
        $this->daily->where('location_id', $locationId)->delete();

        foreach ($converted['daily'] as $day) {
            $dailyId = $this->daily->insert(['location_id' => $locationId] + $day, true);

            $rows = array_map(
                static fn (array $hour) => ['met_daily_forecast_id' => $dailyId] + $hour,
                $converted['hourly'][$day['date']] ?? [],
            );
            if ($rows !== []) {
                $this->hourly->insertBatch($rows);
            }
        }
    }

    private function saveState(?array $existing, array $state): void
    {
        if ($existing) {
            $this->fetches->update($existing['id'], $state);
        } else {
            $this->fetches->insert($state);
        }
    }
}
