<?php

namespace Tests\Unit\MetForecast;

use App\Libraries\MetForecast\MetForecastConverter;
use CodeIgniter\Test\CIUnitTestCase;
use DateTimeImmutable;

/**
 * Expected values come from ProcessWeather.py run on the same MET response
 * (Qacha's Nek, retrieved 2026-12-09T12:20Z), so the PHP port stays identical.
 *
 * @internal
 */
final class MetForecastConverterTest extends CIUnitTestCase
{
    private array $converted;

    protected function setUp(): void
    {
        parent::setUp();

        $fixture         = json_decode(file_get_contents(SUPPORTPATH . 'MetForecast/locationforecast_qachas_nek.json'), true);
        $this->converted = (new MetForecastConverter('Africa/Maseru'))
            ->convert($fixture['forecast'], new DateTimeImmutable($fixture['retrieved_at']));
    }

    public function testDailyRowsMatchProcessWeatherPy(): void
    {
        $daily = array_column($this->converted['daily'], null, 'date');

        // date => [min, max, humidity, wind km/h, weather]
        $expected = [
            '2026-12-10' => [11, 24, 67, 8, 'SUNNY'],
            '2026-12-11' => [13, 25, 73, 12, 'RAIN'],
            '2026-12-12' => [12, 24, 75, 9, 'RAIN'],
            '2026-12-13' => [10, 22, 83, 7, 'RAIN'],
            '2026-12-14' => [10, 19, 79, 7, 'RAIN'],
        ];
        foreach ($expected as $date => $values) {
            $this->assertArrayHasKey($date, $daily);
            $row = $daily[$date];
            $this->assertSame(
                $values,
                [$row['min_temperature'], $row['max_temperature'], $row['humidity'], $row['wind_speed'], $row['weather']],
                $date,
            );
        }
        $this->assertNotNull($daily['2026-12-10']['symbol_code']);
    }

    public function testDailyRowsStartTodayAndSkipTheIncompleteLastDay(): void
    {
        $dates = array_column($this->converted['daily'], 'date');

        $this->assertSame('2026-12-09', $dates[0]);
        // The forecast ends with a lone 00:00 step on 2026-12-19: not a full day.
        $this->assertNotContains('2026-12-19', $dates);
        $this->assertSame('2026-12-18', end($dates));
    }

    public function testHourlyRowsAreLocalTimeFromTheCurrentHour(): void
    {
        $today = $this->converted['hourly']['2026-12-09'];

        // Retrieved 12:20 UTC = 14:20 in Lesotho: the 14:00 slot is the current hour.
        $this->assertSame('14:00:00', $today[0]['time']);

        $byTime = array_column($today, null, 'time');
        // time => [temperature, humidity, wind km/h, weather] from ProcessWeather.py
        $this->assertSame([20, 59, 16, 'RAIN'], $this->hourValues($byTime['15:00:00']));
        $this->assertSame([18, 73, 17, 'RAIN'], $this->hourValues($byTime['16:00:00']));
        $this->assertSame([15, 91, 11, 'RAIN'], $this->hourValues($byTime['17:00:00']));
        $this->assertNotNull($byTime['15:00:00']['symbol_code']);
    }

    public function testLateEveningTodayStillGetsAWeatherSymbol(): void
    {
        // MET only returns timesteps from the current hour: simulate a request at 23:20 local.
        $fixture  = json_decode(file_get_contents(SUPPORTPATH . 'MetForecast/locationforecast_qachas_nek.json'), true);
        $forecast = $fixture['forecast'];
        $forecast['properties']['timeseries'] = array_values(array_filter(
            $forecast['properties']['timeseries'],
            static fn (array $step) => $step['time'] >= '2026-12-09T21:00:00Z',
        ));

        $converted = (new MetForecastConverter('Africa/Maseru'))
            ->convert($forecast, new DateTimeImmutable('2026-12-09T21:20:00Z'));
        $today = $converted['daily'][0];

        $this->assertSame('2026-12-09', $today['date']);
        $this->assertNotNull($today['symbol_code']);
        $this->assertNotNull($today['weather']);
    }

    public function testTranslateMatchesForecasterLabels(): void
    {
        $converter = new MetForecastConverter();

        $this->assertSame('T/SHOWER', $converter->translate('lightrainshowersandthunder_day'));
        $this->assertSame('SLEET', $converter->translate('sleetshowers_night'));
        $this->assertSame('SNOW', $converter->translate('heavysnow'));
        $this->assertSame('RAIN', $converter->translate('rainshowers_day'));
        $this->assertSame('FOG', $converter->translate('fog'));
        $this->assertSame('PCLOUDY', $converter->translate('partlycloudy_day'));
        $this->assertSame('CLOUDY', $converter->translate('cloudy'));
        $this->assertSame('SUNNY', $converter->translate('fair_day'));
        $this->assertSame('CLEAR', $converter->translate('clearsky_night'));
        $this->assertNull($converter->translate(null));
    }

    public function testEmptyResponseGivesNoRows(): void
    {
        $this->assertSame(
            ['daily' => [], 'hourly' => []],
            (new MetForecastConverter())->convert(['properties' => ['timeseries' => []]], new DateTimeImmutable()),
        );
    }

    private function hourValues(array $row): array
    {
        return [$row['temperature'], $row['humidity'], $row['wind_speed'], $row['weather']];
    }
}
