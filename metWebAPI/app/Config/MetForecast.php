<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

/**
 * MET Norway Locationforecast 2.0, used as a fallback when no official forecast exists.
 * https://api.met.no/weatherapi/locationforecast/2.0/documentation
 *
 * Override in .env, e.g.:
 *   metforecast.userAgent = "LesothoMetApp/1.0 (contact@example.org)"
 */
class MetForecast extends BaseConfig
{
    /** Turn the fallback (fetching and serving MET data) on or off. */
    public bool $enabled = true;

    /**
     * Required by MET's terms of service: identify the app and give a contact
     * (email or website). Requests without it are blocked by MET.
     */
    public string $userAgent = '';

    public string $baseUrl = 'https://api.met.no/weatherapi/locationforecast/2.0/complete';

    /** Local timezone the forecast is converted to (MET returns UTC). */
    public string $timezone = 'Africa/Maseru';

    /**
     * Also fetch MET forecasts for weather stations: each station without a place
     * within $stationMergeKm is added to `locations`, so the fallback works even
     * when no official forecast has been imported.
     */
    public bool $includeStations = true;

    public float $stationMergeKm = 1.0;

    /** Never refetch a location more often than this, even if MET's Expires is earlier. */
    public int $minRefreshMinutes = 60;

    /** Pause between requests to MET, to stay well below its rate limit. */
    public int $requestDelayMs = 500;

    public int $timeoutSeconds = 45;

    /** Attribution required by MET's data licence (CC BY 4.0). */
    public string $attribution = 'Forecast data: MET Norway (CC BY 4.0)';
}
