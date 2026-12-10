<?php

namespace App\Commands;

use App\Libraries\MetForecast\MetForecastConverter;
use App\Libraries\MetForecast\MetForecastUpdater;
use App\Libraries\MetForecast\MetLocationForecastClient;
use App\Models\LocationModel;
use App\Models\StationModel;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\MetForecast;
use Config\Services;
use Throwable;

/**
 * Fetches the MET Norway fallback forecast for every location (or one location).
 * Locations whose cached forecast has not expired yet are skipped unless --force.
 */
class FetchMetForecast extends BaseCommand
{
    protected $group       = 'custom';
    protected $name        = 'forecast:fetch-met';
    protected $description = 'Fetch the MET Norway fallback forecast for all locations.';
    protected $usage       = 'forecast:fetch-met [--location <id>] [--force]';
    protected $options     = [
        '--location' => 'Only fetch this location id.',
        '--force'    => 'Ignore the cached Expires time and download again.',
    ];

    public function run(array $params)
    {
        $config = config(MetForecast::class);
        if (! $config->enabled) {
            CLI::write('MET Norway fallback is disabled (metforecast.enabled).', 'yellow');

            return EXIT_SUCCESS;
        }

        $updater = new MetForecastUpdater(
            $config,
            new MetLocationForecastClient($config, Services::curlrequest([], null, null, false)),
            new MetForecastConverter($config->timezone),
            db_connect(),
        );

        if ($config->includeStations && ! ($params['location'] ?? CLI::getOption('location'))) {
            $added = $this->addStationsAsLocations($config->stationMergeKm);
            if ($added > 0) {
                CLI::write("Added {$added} weather station(s) as forecast locations.", 'green');
            }
        }

        $locations = new LocationModel();
        $only      = $params['location'] ?? CLI::getOption('location');
        if ($only) {
            $locations->where('id', (int) $only);
        }
        $force = array_key_exists('force', $params) || CLI::getOption('force');

        $counts = [MetForecastUpdater::UPDATED => 0, MetForecastUpdater::UNCHANGED => 0, MetForecastUpdater::SKIPPED => 0, 'failed' => 0];
        foreach ($locations->orderBy('id')->findAll() as $location) {
            try {
                $result = $updater->update($location, (bool) $force);
            } catch (Throwable $e) {
                $result = 'failed';
                CLI::error("{$location['place']}: {$e->getMessage()}");
                log_message('error', 'MET forecast fetch failed for {place}: {message}', [
                    'place' => $location['place'], 'message' => $e->getMessage(),
                ]);
            }
            $counts[$result]++;

            if ($result !== MetForecastUpdater::SKIPPED) {
                usleep($config->requestDelayMs * 1000);
            }
        }

        $summary = implode(', ', array_map(static fn ($k, $v) => "{$v} {$k}", array_keys($counts), $counts));
        CLI::write("MET forecast: {$summary}.", $counts['failed'] ? 'yellow' : 'green');
        log_message('info', "MET forecast fetch finished: {$summary}");

        return $counts['failed'] && ! array_filter([$counts['updated'], $counts['unchanged'], $counts['skipped']])
            ? EXIT_ERROR
            : EXIT_SUCCESS;
    }

    /**
     * Adds every station with valid coordinates as a location, unless a location
     * already exists within $mergeKm (so official places and stations are not duplicated).
     *
     * @return int Number of locations added.
     */
    private function addStationsAsLocations(float $mergeKm): int
    {
        $locationModel = new LocationModel();
        $known         = array_map(
            static fn (array $l) => [(float) $l['latitude'], (float) $l['longitude']],
            $locationModel->select('latitude, longitude')->findAll(),
        );

        $added = 0;
        foreach ((new StationModel())->select('name, lat, lng')->findAll() as $station) {
            if (! is_numeric($station['lat']) || ! is_numeric($station['lng'])) {
                continue;
            }
            $lat = round((float) $station['lat'], 4);
            $lng = round((float) $station['lng'], 4);
            if (abs($lat) > 90 || abs($lng) > 180 || ($lat === 0.0 && $lng === 0.0)) {
                continue;
            }
            foreach ($known as [$kLat, $kLng]) {
                if (self::distanceKm($lat, $lng, $kLat, $kLng) <= $mergeKm) {
                    continue 2;
                }
            }

            $locationModel->insert(['place' => trim((string) $station['name']), 'latitude' => $lat, 'longitude' => $lng]);
            $known[] = [$lat, $lng];
            $added++;
        }

        return $added;
    }

    private static function distanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a    = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 6371 * 2 * asin(min(1, sqrt($a)));
    }
}
