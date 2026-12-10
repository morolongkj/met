<?php
namespace App\Controllers;

use App\Models\DailyForecastModel;
use App\Models\DistrictModel;
use App\Models\HourlyForecastModel;
use App\Models\LocationModel;
use App\Models\MetDailyForecastModel;
use App\Models\MetHourlyForecastModel;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\RESTful\ResourceController;
use Config\MetForecast;

class ForecastController extends ResourceController
{
    protected $modelName = 'App\Models\ForecastModel';
    protected $format    = 'json';

    // Reference to the model
    protected $districtModel;
    protected $locationModel;
    protected $dailyForecastModel;
    protected $hourlyForecastModel;
    protected $metDailyForecastModel;
    protected $metHourlyForecastModel;

    /** Values of the `source` field in forecast responses. */
    private const SOURCE_OFFICIAL = 'lms';
    private const SOURCE_MET      = 'met';

    /** Fallback place for requests with no place within 30 km (e.g. outside Lesotho). */
    private const FALLBACK_PLACE     = 'Maseru';
    private const FALLBACK_LATITUDE  = -29.31;
    private const FALLBACK_LONGITUDE = 27.48;

    public function __construct()
    {
        $this->districtModel       = new DistrictModel();
        $this->locationModel       = new LocationModel();
        $this->dailyForecastModel  = new DailyForecastModel();
        $this->hourlyForecastModel = new HourlyForecastModel();
        $this->metDailyForecastModel  = new MetDailyForecastModel();
        $this->metHourlyForecastModel = new MetHourlyForecastModel();
    }

    public function getForecast()
    {
   // Get request parameters
$latitude  = $this->request->getGet('latitude');
$longitude = $this->request->getGet('longitude');
$dateFrom  = $this->request->getGet('date_from') ?? date('Y-m-d');
$dateTo    = $this->request->getGet('date_to') ?? date('Y-m-d');


        // Validate required parameters
        if (! $latitude || ! $longitude || ! $dateFrom || ! $dateTo) {
            return $this->fail("Missing required parameters: latitude, longitude, date_from, date_to.");
        }

        if (! is_numeric($latitude) || ! is_numeric($longitude)) {
            return $this->fail("Parameters latitude and longitude must be numeric.");
        }

        // Cast to float: these values are interpolated into the distance SQL below
        $latitude  = (float) $latitude;
        $longitude = (float) $longitude;

        // Places within 30 km, nearest first (Haversine). LEAST() keeps acos() in
        // range so a request at a place's exact coordinates does not give NULL.
        $nearby = $this->locationModel
            ->select("id, place, latitude, longitude,
                 (6371 * acos(LEAST(1, cos(radians($latitude)) * cos(radians(latitude))
                 * cos(radians(longitude) - radians($longitude)) + sin(radians($latitude))
                 * sin(radians(latitude))))) AS distance")
            ->having('distance <=', 30)
            ->orderBy('distance', 'ASC')
            ->findAll(25);

        if ($nearby === []) {
            $maseru = $this->maseruLocation();
            $nearby = $maseru ? [$maseru] : [];
        }

        if ($nearby === []) {
            return $this->failNotFound("No nearby location or Maseru fallback found.");
        }

        // Official forecasts (from the forecasters' CSVs) win; MET Norway fills any
        // date they do not cover. Each comes from the nearest place that has it:
        // places also include weather stations, which only have MET data.
        [$officialLocation, $official] = $this->nearestWith(
            $nearby,
            fn (int $id) => $this->officialForecasts($id, $dateFrom, $dateTo),
        );
        [$metLocation, $met] = $this->nearestWith(
            $nearby,
            fn (int $id) => $this->metForecasts($id, $dateFrom, $dateTo),
        );
        $location = $officialLocation ?? $metLocation ?? $nearby[0];

        $dates = array_unique(array_merge(array_keys($official), array_keys($met)));
        sort($dates);

        if ($dates === []) {
            return $this->failNotFound("No forecast data available for the given date range.");
        }

        $forecastData = [];
        $sourcesUsed  = [];

        foreach ($dates as $date) {
            $day = $official[$date] ?? $met[$date];

            // An official day without hourly rows borrows MET's hourly rows.
            if ($day['hourly'] === [] && isset($official[$date], $met[$date])) {
                $day['hourly'] = $met[$date]['hourly'];
            }

            $sourcesUsed[$day['source']] = true;
            foreach ($day['hourly'] as $hour) {
                $sourcesUsed[$hour['source']] = true;
            }
            $forecastData[] = $day;
        }

        // Final API Response
        $response = [
            'location' => [
                'place'     => $location['place'],
                'latitude'  => (float) $location['latitude'],
                'longitude' => (float) $location['longitude'],
            ],
            'forecast' => $forecastData,
            'sources'  => array_keys($sourcesUsed),
            'unit'     => [
                'temperature' => "Celsius",
                'wind_speed'  => "km/h",
                'humidity'    => "%",
            ],
        ];

        if (isset($sourcesUsed[self::SOURCE_MET])) {
            // Required by MET Norway's data licence.
            $response['attribution'] = config(MetForecast::class)->attribution;
        }

        return $this->respond($response);
    }

    /**
     * The Maseru forecast place: the one named exactly "Maseru" or, failing that,
     * the place at/nearest Maseru's coordinates (the forecast seeder reuses an
     * existing place with the same coordinates, e.g. the "Maseru (MOBILE)" station).
     * As the fallback it is always reported as "Maseru".
     */
    private function maseruLocation(): ?array
    {
        $location = $this->locationModel->where('place', self::FALLBACK_PLACE)->first();

        if (! $location) {
            $lat      = self::FALLBACK_LATITUDE;
            $lng      = self::FALLBACK_LONGITUDE;
            $location = $this->locationModel
                ->select("id, place, latitude, longitude,
                     (6371 * acos(LEAST(1, cos(radians($lat)) * cos(radians(latitude))
                     * cos(radians(longitude) - radians($lng)) + sin(radians($lat))
                     * sin(radians(latitude))))) AS distance")
                ->having('distance <=', 5)
                ->orderBy('distance', 'ASC')
                ->first();
        }

        if ($location) {
            $location['place'] = self::FALLBACK_PLACE;
        }

        return $location;
    }

    /**
     * First place (nearest first) for which $load returns forecast days.
     *
     * @return array{0: ?array, 1: array} [place, days]; [null, []] when none has data.
     */
    private function nearestWith(array $places, callable $load): array
    {
        foreach ($places as $place) {
            $days = $load((int) $place['id']);
            if ($days !== []) {
                return [$place, $days];
            }
        }

        return [null, []];
    }

    /** @return array<string, array> Official forecast days keyed by date, each with its hourly rows. */
    private function officialForecasts(int $locationId, string $dateFrom, string $dateTo): array
    {
        $days = $this->dailyForecastModel
            ->where('location_id', $locationId)
            ->where('date >=', $dateFrom)
            ->where('date <=', $dateTo)
            ->orderBy('date', 'ASC')
            ->findAll();

        $result = [];
        foreach ($days as $daily) {
            $hourly = $this->hourlyForecastModel
                ->where('daily_forecast_id', $daily['id'])
                ->orderBy('time', 'ASC')
                ->findAll();

            $result[$daily['date']] = $this->formatDay($daily, $hourly, self::SOURCE_OFFICIAL);
        }

        return $result;
    }

    /** @return array<string, array> MET Norway fallback days keyed by date (empty when disabled). */
    private function metForecasts(int $locationId, string $dateFrom, string $dateTo): array
    {
        if (! config(MetForecast::class)->enabled) {
            return [];
        }

        try {
            return $this->loadMetForecasts($locationId, $dateFrom, $dateTo);
        } catch (\Throwable $e) {
            // The fallback must never break the official forecast (e.g. migration not run yet).
            log_message('error', 'MET fallback forecast unavailable: {message}', ['message' => $e->getMessage()]);

            return [];
        }
    }

    private function loadMetForecasts(int $locationId, string $dateFrom, string $dateTo): array
    {
        $days = $this->metDailyForecastModel
            ->where('location_id', $locationId)
            ->where('date >=', $dateFrom)
            ->where('date <=', $dateTo)
            ->orderBy('date', 'ASC')
            ->findAll();

        $hourlyByDay = [];
        if ($days !== []) {
            $rows = $this->metHourlyForecastModel
                ->whereIn('met_daily_forecast_id', array_column($days, 'id'))
                ->orderBy('time', 'ASC')
                ->findAll();
            foreach ($rows as $row) {
                $hourlyByDay[$row['met_daily_forecast_id']][] = $row;
            }
        }

        $result = [];
        foreach ($days as $daily) {
            $result[$daily['date']] = $this->formatDay($daily, $hourlyByDay[$daily['id']] ?? [], self::SOURCE_MET);
        }

        return $result;
    }

    /** Shapes a daily row and its hourly rows into the API format (same for both sources). */
    private function formatDay(array $daily, array $hourlyRows, string $source): array
    {
        $hourly = [];
        foreach ($hourlyRows as $hour) {
            $hourly[] = [
                'time'        => $hour['time'],
                'temperature' => $this->toFloat($hour['temperature']),
                'humidity'    => $this->toInt($hour['humidity']),
                'wind_speed'  => $this->toFloat($hour['wind_speed']),
                'weather'     => $hour['weather'],
                'symbol_code' => $hour['symbol_code'] ?? null,
                'source'      => $source,
            ];
        }

        return [
            'date'        => $daily['date'],
            'temperature' => [
                'min' => $this->toFloat($daily['min_temperature']),
                'max' => $this->toFloat($daily['max_temperature']),
            ],
            'humidity'    => $this->toInt($daily['humidity']),
            'wind_speed'  => $this->toFloat($daily['wind_speed']),
            'weather'     => $daily['weather'],
            'symbol_code' => $daily['symbol_code'] ?? null,
            'source'      => $source,
            'hourly'      => $hourly,
        ];
    }

    private function toFloat($value): ?float
    {
        return $value === null ? null : (float) $value;
    }

    private function toInt($value): ?int
    {
        return $value === null ? null : (int) $value;
    }

    // public function getForecast()
    // {
    //     // Get request parameters
    //     $latitude = $this->request->getGet('latitude');
    //     $longitude = $this->request->getGet('longitude');
    //     $dateFrom = $this->request->getGet('date_from');
    //     $dateTo = $this->request->getGet('date_to');

    //     // Validate required parameters
    //     if (!$latitude || !$longitude || !$dateFrom || !$dateTo) {
    //         return $this->fail("Missing required parameters: latitude, longitude, date_from, date_to.");
    //     }

    //     // Find location by latitude and longitude
    //     $location = $this->locationModel->where(['latitude' => $latitude, 'longitude' => $longitude])->first();

    //     if (!$location) {
    //         return $this->failNotFound("Location not found.");
    //     }

    //     // Get daily forecasts within the date range
    //     $dailyForecasts = $this->dailyForecastModel
    //         ->where('location_id', $location['id'])
    //         ->where('date >=', $dateFrom)
    //         ->where('date <=', $dateTo)
    //         ->orderBy('date', 'ASC')
    //         ->findAll();

    //     if (empty($dailyForecasts)) {
    //         return $this->failNotFound("No forecast data available for the given date range.");
    //     }

    //     $forecastData = [];

    //     foreach ($dailyForecasts as $daily) {
    //         // Get hourly forecast for each day
    //         $hourlyForecasts = $this->hourlyForecastModel
    //             ->where('daily_forecast_id', $daily['id'])
    //             ->orderBy('time', 'ASC')
    //             ->findAll();

    //         // Format hourly forecast
    //         $hourlyData = [];
    //         foreach ($hourlyForecasts as $hourly) {
    //             $hourlyData[] = [
    //                 'time' => $hourly['time'],
    //                 'temperature' => (float) $hourly['temperature'],
    //                 'humidity' => (int) $hourly['humidity'],
    //                 'wind_speed' => (float) $hourly['wind_speed'],
    //                 'weather' => $hourly['weather'],
    //             ];
    //         }

    //         // Format daily forecast
    //         $forecastData[] = [
    //             'date' => $daily['date'],
    //             'temperature' => [
    //                 'min' => (float) $daily['min_temperature'],
    //                 'max' => (float) $daily['max_temperature']
    //             ],
    //             'humidity' => (int) $daily['humidity'],
    //             'wind_speed' => (float) $daily['wind_speed'],
    //             'weather' => $daily['weather'],
    //             'hourly' => $hourlyData
    //         ];
    //     }

    //     // Final API Response
    //     $response = [
    //         'location' => [
    //             'place' => $location['place'],
    //             'latitude' => (float) $location['latitude'],
    //             'longitude' => (float) $location['longitude']
    //         ],
    //         'forecast' => $forecastData,
    //         'unit' => [
    //             'temperature' => "Celsius",
    //             'wind_speed' => "km/h",
    //             'humidity' => "%"
    //         ]
    //     ];

    //     return $this->respond($response);
    // }

    /**
     * Return an array of resource objects, themselves in array format.
     *
     * @return ResponseInterface
     */
    public function index($id = null)
    {
        if ($id !== null) {
            $forecast = $this->model->find($id);
            if (! $forecast) {
                return $this->failNotFound('Forecast not found');
            }

            return $this->respond($forecast, 200);
        }

        $perPage   = $this->request->getGet('perPage') ?? 'all';
        $page      = $this->request->getGet('page') ?? 1;
        $filters   = $this->request->getGet();
        $sortField = $this->request->getGet('sortField') ?? 'created_at';
        $sortOrder = $this->request->getGet('sortOrder') ?? 'desc';

        $builder = $this->model;

        // Apply filters
        if (isset($filters['district_id'])) {
            $builder = $builder->where('district_id', $filters['district_id']);
        }
        if (isset($filters['day'])) {
            // filter by date from [date_for_forecast] field
        }
        if (isset($filters['hour'])) {
            //  filter by date and hour from [date_for_forecast] field
        }
        if (isset($filters['date_from']) && isset($filters['date_to'])) {
            $builder = $builder->where('date_for_forecast >=', $filters['date_from'])
                ->where('date_for_forecast <=', $filters['date_to']);
        }

        $builder = $builder->orderBy($sortField, $sortOrder);

        if ($perPage === 'all') {
            // Fetch all forecasts without pagination
            $forecasts      = $builder->get()->getResultArray();
            $totalForecasts = count($forecasts);
        } else {
                                                                // Fetch paginated forecasts
            $totalForecasts = $builder->countAllResults(false); // Count without applying limits
            $forecasts      = $builder->limit((int) $perPage, ((int) $page - 1) * (int) $perPage)->get()->getResultArray();
        }

        $data = [
            'status' => true,
            'data'   => [
                'forecasts'  => $forecasts,
                'pagination' => $perPage === 'all' ? null : [
                    'currentPage'    => $page,
                    'perPage'        => $perPage,
                    'totalPages'     => ceil($totalForecasts / $perPage),
                    'totalForecasts' => $totalForecasts,
                ],
            ],
        ];

        return $this->respond($data, 200);
    }

    /**
     * Return the properties of a resource object.
     *
     * @param int|string|null $id
     *
     * @return ResponseInterface
     */
    public function show($id = null)
    {
        //
    }

    /**
     * Return a new resource object, with default properties.
     *
     * @return ResponseInterface
     */
    public function new ()
    {
        //
    }

    /**
     * Create a new resource object, from "posted" parameters.
     *
     * @return ResponseInterface
     */
    public function create()
    {
        //
    }

    /**
     * Return the editable properties of a resource object.
     *
     * @param int|string|null $id
     *
     * @return ResponseInterface
     */
    public function edit($id = null)
    {
        //
    }

    /**
     * Add or update a model resource, from "posted" properties.
     *
     * @param int|string|null $id
     *
     * @return ResponseInterface
     */
    public function update($id = null)
    {
        //
    }

    /**
     * Delete the designated resource object from the model.
     *
     * @param int|string|null $id
     *
     * @return ResponseInterface
     */
    public function delete($id = null)
    {
        //
    }
}
