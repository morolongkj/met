<?php

namespace App\Models;

use CodeIgniter\Model;

/** HTTP caching state (Last-Modified / Expires) per location for MET Norway requests. */
class MetForecastFetchModel extends Model
{
    protected $table         = 'met_forecast_fetches';
    protected $primaryKey    = 'id';
    protected $allowedFields = [
        'location_id', 'latitude', 'longitude', 'last_modified', 'expires_at',
        'fetched_at', 'met_updated_at', 'last_error',
    ];
    protected $useTimestamps = true;
}
