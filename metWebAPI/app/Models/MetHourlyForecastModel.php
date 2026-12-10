<?php

namespace App\Models;

use CodeIgniter\Model;

/** Hourly (later 6-hourly) fallback forecast from MET Norway, per met_daily_forecast row. */
class MetHourlyForecastModel extends Model
{
    protected $table         = 'met_hourly_forecast';
    protected $primaryKey    = 'id';
    protected $allowedFields = [
        'met_daily_forecast_id', 'time', 'temperature', 'humidity', 'wind_speed',
        'precipitation', 'weather', 'symbol_code',
    ];
    protected $useTimestamps = true;
}
