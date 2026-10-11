<?php
namespace App\Controllers;

use App\Models\MeasureModel;
use App\Models\StationModel;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\RESTful\ResourceController;

class ObservationsController extends ResourceController
{
    protected $modelName = 'App\Models\ObservationModel';
    protected $format    = 'json';

    // Reference to the model
    protected $stationModel;
    protected $measureModel;

    public function __construct()
    {
        $this->stationModel = new StationModel();
        $this->measureModel = new MeasureModel();
    }

    /**
     * Return an array of resource objects, themselves in array format.
     *
     * @return ResponseInterface
     */
    public function index()
    {
        // Retrieve query parameters
        $page      = $this->request->getVar('page') ?? 1;
        $perPage   = $this->request->getVar('perPage') ?? 'all';
        $filters   = $this->request->getGet();
        $sortField = $this->request->getVar('sortField') ?? 'created_at';
        $sortOrder = $this->request->getVar('sortOrder') ?? 'DESC';

        $where              = [];
        $observationsCount  = 0;
        $selectedThreshold  = null;
        $selectedStationId  = $filters['station_id'] ?? null;

        // Apply station_id and measure_id filters if provided
        if (isset($filters['station_id'])) {
            $where['station_id'] = $filters['station_id'];
        }
        if (isset($filters['measure_id'])) {
            $where['measure_id'] = $filters['measure_id'];
        }

        $measureIds = $this->parseMeasureIds($filters['measure_ids'] ?? null);

        $recentThresholds = $this->buildRecentThresholds();

        // Handle closest station based on latitude and longitude, but only if station_id is NOT provided
        if (! isset($filters['station_id']) && isset($filters['latitude']) && isset($filters['longitude'])) {
            $latitude  = $filters['latitude'];
            $longitude = $filters['longitude'];

            // Get all stations ordered by distance
            $stations = $this->stationModel
                ->select("id, name, lat, lng, status,
            (6371 * acos(
                cos(radians($latitude)) * cos(radians(lat)) *
                cos(radians(lng) - radians($longitude)) +
                sin(radians($latitude)) * sin(radians(lat))
            )) AS distance")
                ->having('distance <=', 30)
                ->orderBy('distance', 'ASC')
                ->findAll();

            foreach ($recentThresholds as $threshold) {
                $bestStationId    = null;
                $bestMeasureCount = -1;

                foreach ($stations as $station) {
                    if ($station['status'] !== 'N') {
                        continue;
                    }

                    $tempWhere                    = $where;
                    $tempWhere['station_id']      = $station['id'];
                    $tempWhere['record_date >=']  = $threshold;

                    $query = $this->model->where($tempWhere);
                    if (! empty($measureIds)) {
                        $query = $query->whereIn('measure_id', $measureIds);
                    }

                    $stationObservations = $query->findAll();
                    $observationsCount   = count($stationObservations);

                    if ($observationsCount > 0) {
                        if (empty($measureIds)) {
                            $selectedStationId = $station['id'];
                            $selectedThreshold = $threshold;
                            break 2;
                        }

                        $distinctMeasureCount = count(array_unique(array_column($stationObservations, 'measure_id')));

                        if ($distinctMeasureCount > $bestMeasureCount) {
                            $bestMeasureCount = $distinctMeasureCount;
                            $bestStationId    = $station['id'];
                        }
                    }
                }

                if ($bestStationId !== null) {
                    $selectedStationId = $bestStationId;
                    $selectedThreshold = $threshold;
                    break;
                }
            }

            if ($selectedStationId === null) {
                $fallbackStations = $this->stationModel
                    ->like('name', 'Mejametalana')
                    ->orderBy("CASE WHEN status = 'N' THEN 0 ELSE 1 END", 'ASC', false)
                    ->findAll();

                foreach ($recentThresholds as $threshold) {
                    $bestStationId    = null;
                    $bestMeasureCount = -1;

                    foreach ($fallbackStations as $station) {
                        $tempWhere                   = $where;
                        $tempWhere['station_id']      = $station['id'];
                        $tempWhere['record_date >=']  = $threshold;

                        $query = $this->model->where($tempWhere);
                        if (! empty($measureIds)) {
                            $query = $query->whereIn('measure_id', $measureIds);
                        }

                        $stationObservations = $query->findAll();
                        if (empty($stationObservations)) {
                            continue;
                        }

                        $measureCount = count(array_unique(array_column($stationObservations, 'measure_id')));
                        if ($measureCount > $bestMeasureCount) {
                            $bestMeasureCount = $measureCount;
                            $bestStationId    = $station['id'];
                        }
                    }

                    if ($bestStationId !== null) {
                        $selectedStationId = $bestStationId;
                        $selectedThreshold = $threshold;
                        break;
                    }
                }
            }

            if ($selectedStationId === null) {
                return $this->respond([
                    'status'  => false,
                    'message' => 'No observations found for nearby active stations or the Mejametalana fallback within the fallback time window.',
                    'data'    => [
                        'observations' => [],
                        'pagination'   => null,
                    ],
                ]);
            }

            $where['station_id'] = $selectedStationId;
        } else {
            foreach ($recentThresholds as $threshold) {
                $tempWhere                   = $where;
                $tempWhere['record_date >='] = $threshold;

                $query = $this->model->where($tempWhere);
                if (! empty($measureIds)) {
                    $query = $query->whereIn('measure_id', $measureIds);
                }

                $observationsCount = $query->countAllResults(true);

                if ($observationsCount > 0) {
                    $selectedThreshold = $threshold;
                    break;
                }
            }

            if ($selectedThreshold === null) {
                return $this->respond([
                    'status'  => false,
                    'message' => 'No observations found within the fallback time window.',
                    'data'    => [
                        'observations' => [],
                        'pagination'   => null,
                    ],
                ]);
            }
        }

        $where['record_date >='] = $selectedThreshold;

        // Determine pagination behavior
        if ($perPage === 'all') {
            // Fetch all observations within last 10 minutes without pagination
            $query = $this->model->where($where);
            if (! empty($measureIds)) {
                $query = $query->whereIn('measure_id', $measureIds);
            }
            $observations = $query
                ->orderBy($sortField, $sortOrder)
                ->findAll();
            $totalObservations = count($observations);
        } else {
            // Paginate with specified perPage
            $countQuery = $this->model->where($where);
            if (! empty($measureIds)) {
                $countQuery = $countQuery->whereIn('measure_id', $measureIds);
            }
            $totalObservations = $countQuery->countAllResults(false);

            $query = $this->model->where($where);
            if (! empty($measureIds)) {
                $query = $query->whereIn('measure_id', $measureIds);
            }
            $observations      = $query
                ->orderBy($sortField, $sortOrder)
                ->paginate((int) $perPage, 'observations', (int) $page);
        }

        // Attach station and measure details to each observation
        foreach ($observations as &$observation) {
            $observation['station'] = $this->stationModel->find($observation['station_id']);
            $observation['measure'] = $this->measureModel->find($observation['measure_id']);
        }

        // Prepare response data
        $data = [
            'status' => true,
            'data'   => [
                'observations' => $observations,
                'pagination'   => $perPage === 'all' ? null : [
                    'currentPage'       => $page,
                    'perPage'           => $perPage,
                    'totalPages'        => ceil($totalObservations / $perPage),
                    'totalObservations' => $totalObservations,
                ],
            ],
        ];

        return $this->respond($data);
    }

    private function buildRecentThresholds(): array
    {
        return [
            date('Y-m-d H:i:s', strtotime('-10 minutes')),
            date('Y-m-d H:i:s', strtotime('-30 minutes')),
            date('Y-m-d H:i:s', strtotime('-60 minutes')),
            date('Y-m-d H:i:s', strtotime('-180 minutes')),
        ];
    }

    private function parseMeasureIds($value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        $parts = is_array($value) ? $value : explode(',', (string) $value);

        $measureIds = array_map(static fn ($item) => (int) trim((string) $item), $parts);
        $measureIds = array_filter($measureIds, static fn ($item) => $item > 0);

        return array_values(array_unique($measureIds));
    }

    // public function index()
    // {
    //     // Retrieve query parameters
    //     $page      = $this->request->getVar('page') ?? 1;
    //     $perPage   = $this->request->getVar('perPage') ?? 'all'; // Default to 'all' if not provided
    //     $filters   = $this->request->getGet();
    //     $sortField = $this->request->getVar('sortField') ?? 'created_at'; // Default sort field
    //     $sortOrder = $this->request->getVar('sortOrder') ?? 'DESC';       // Default sort order

    //     $where = [];

    //     // Apply station_id and measure_id filters if provided
    //     if (isset($filters['station_id'])) {
    //         $where['station_id'] = $filters['station_id'];
    //     }
    //     if (isset($filters['measure_id'])) {
    //         $where['measure_id'] = $filters['measure_id'];
    //     }

    //     // Get timestamp for 10 minutes ago (ensure correct timezone)
    //     $tenMinutesAgo = date('Y-m-d H:i:s', strtotime('-10 minutes'));

    //     // Ensure filtering by recent data (last 10 min)
    //     $this->model->where('record_date >=', $tenMinutesAgo);

    //     // Handle closest station based on latitude and longitude, but only if station_id is NOT provided
    //     if (! isset($filters['station_id']) && isset($filters['latitude']) && isset($filters['longitude'])) {
    //         $latitude  = $filters['latitude'];
    //         $longitude = $filters['longitude'];

    //         // Get all stations ordered by distance
    //         $stations = $this->stationModel
    //             ->select("id, name, lat, lng, status,
    //         (6371 * acos(
    //             cos(radians($latitude)) * cos(radians(lat)) *
    //             cos(radians(lng) - radians($longitude)) +
    //             sin(radians($latitude)) * sin(radians(lat))
    //         )) AS distance")
    //             ->orderBy('distance', 'ASC')
    //             ->findAll();

    //         // Iterate through stations to find the first one with observations
    //         foreach ($stations as $station) {
    //             $tempWhere               = $where; // Preserve original filters
    //             $tempWhere['station_id'] = $station['id'];

    //             // Check if there are observations for this station
    //             $observationsCount = $this->model->where($tempWhere)->countAllResults(true);

    //             if ($observationsCount > 0 && $station['status'] == 'N') {
    //                 $where['station_id'] = $station['id']; // Use first station with data
    //                 break;
    //             }
    //         }

    //         // If no nearby station has observations, return an error
    //         if ($observationsCount === 0) {
    //             return $this->respond([
    //                 'status'  => false,
    //                 'message' => 'No observations found for any nearby stations.',
    //             ]);
    //         }
    //     }

    //     // Determine pagination behavior
    //     if ($perPage === 'all') {
    //         // Fetch all observations within last 10 minutes without pagination
    //         $observations = $this->model
    //             ->where($where)
    //             ->orderBy($sortField, $sortOrder)
    //             ->findAll();
    //         $totalObservations = count($observations);
    //     } else {
    //         // Paginate with specified perPage
    //         $totalObservations = $this->model->where($where)->countAllResults(false);
    //         $observations      = $this->model
    //             ->where($where)
    //             ->orderBy($sortField, $sortOrder)
    //             ->paginate((int) $perPage, 'observations', (int) $page);
    //     }

    //     // Attach station and measure details to each observation
    //     foreach ($observations as &$observation) {
    //         $observation['station'] = $this->stationModel->find($observation['station_id']);
    //         $observation['measure'] = $this->measureModel->find($observation['measure_id']);
    //     }

    //     // Prepare response data
    //     $data = [
    //         'status' => true,
    //         'data'   => [
    //             'observations' => $observations,
    //             'pagination'   => $perPage === 'all' ? null : [
    //                 'currentPage'       => $page,
    //                 'perPage'           => $perPage,
    //                 'totalPages'        => ceil($totalObservations / $perPage),
    //                 'totalObservations' => $totalObservations,
    //             ],
    //         ],
    //     ];

    //     return $this->respond($data);
    // }

//     public function index()
//     {
//         // Retrieve query parameters
//         $page      = $this->request->getVar('page') ?? 1;
//         $perPage   = $this->request->getVar('perPage') ?? 'all'; // Default to 'all' if not provided
//         $filters   = $this->request->getGet();
//         $sortField = $this->request->getVar('sortField') ?? 'created_at'; // Default sort field
//         $sortOrder = $this->request->getVar('sortOrder') ?? 'DESC';       // Default sort order

//         $where = [];
//         if (isset($filters['station_id'])) {
//             $where['station_id'] = $filters['station_id'];

//         }
//         if (isset($filters['measure_id'])) {
//             $where['measure_id'] = $filters['measure_id'];

//         }

//         // Get timestamp for 10 minutes ago
//         $tenMinutesAgo = date('Y-m-d H:i:s', strtotime('-10 minutes'));

// // Add time filter
//         $this->model->where('record_date >=', $tenMinutesAgo);

//         // Handle closest station based on latitude and longitude
//         if (isset($filters['latitude']) && isset($filters['longitude'])) {
//             $latitude  = $filters['latitude'];
//             $longitude = $filters['longitude'];

//             // Get all stations ordered by distance
//             $stations = $this->stationModel
//                 ->select("id, name, lat, lng, status,
//             (6371 * acos(
//                 cos(radians($latitude)) * cos(radians(lat)) *
//                 cos(radians(lng) - radians($longitude)) +
//                 sin(radians($latitude)) * sin(radians(lat))
//             )) AS distance")
//                 ->orderBy('distance', 'ASC')
//                 ->findAll();

//             // Iterate through stations to find the first one with observations
//             foreach ($stations as $station) {
//                 $where['station_id'] = $station['id'];

//                 // Check if there are observations for the station
//                 $observationsCount = $this->model->where($where)->countAllResults(true);

//                 if ($observationsCount > 0 && $station['status'] == 'N') {
//                     break; // Exit loop when a station with observations is found
//                 }
//             }

//             // If no station with observations is found, respond with an error
//             if ($observationsCount === 0) {
//                 return $this->respond([
//                     'status'  => false,
//                     'message' => 'No observations found for any nearby stations.',
//                 ]);
//             }
//         }

// // Determine pagination behavior
//         if ($perPage === 'all') {
//             // Fetch all observations without pagination
//             $observations = $this->model
//                 ->where($where)
//                 ->orderBy($sortField, $sortOrder)
//                 ->findAll();
//             $totalObservations = count($observations);
//         } else {
//             // Paginate with specified perPage
//             $totalObservations = $this->model->where($where)->countAllResults(false);
//             $observations      = $this->model
//                 ->where($where)
//                 ->orderBy($sortField, $sortOrder)
//                 ->paginate((int) $perPage, 'observations', (int) $page);
//         }

//         foreach ($observations as &$observation) {
//             $observation['station'] = $this->stationModel->find($observation['station_id']);
//             $observation['measure'] = $this->measureModel->find($observation['measure_id']);
//         }

// // Prepare response data
//         $data = [
//             'status' => true,
//             'data'   => [
//                 'observations' => $observations,
//                 'pagination'   => $perPage === 'all' ? null : [
//                     'currentPage'       => $page,
//                     'perPage'           => $perPage,
//                     'totalPages'        => ceil($totalObservations / $perPage),
//                     'totalObservations' => $totalObservations,
//                 ],
//             ],
//         ];

//         return $this->respond($data);

//     }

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
