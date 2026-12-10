<?php

namespace App\Models;

use CodeIgniter\Model;

/** Daily fallback forecast from MET Norway (see Config\MetForecast). */
class MetDailyForecastModel extends Model
{
    protected $table         = 'met_daily_forecast';
    protected $primaryKey    = 'id';
    protected $allowedFields = [
        'location_id', 'date', 'min_temperature', 'max_temperature', 'humidity',
        'wind_speed', 'weather', 'symbol_code',
    ];
    protected $useTimestamps = true;
}
