<?php

namespace App\Libraries\MetForecast;

use CodeIgniter\HTTP\CURLRequest;
use Config\MetForecast;
use RuntimeException;

/**
 * HTTP client for MET Norway Locationforecast 2.0, following MET's terms of service:
 * identifying User-Agent, coordinates with at most 4 decimals, and conditional
 * requests (If-Modified-Since) so unchanged forecasts are not downloaded again.
 */
class MetLocationForecastClient
{
    public function __construct(
        private readonly MetForecast $config,
        private readonly CURLRequest $http,
    ) {
    }

    /**
     * @return array{status: int, body: ?array, last_modified: ?string, expires: ?int}
     *         status is 200 (new data in body) or 304 (unchanged since $lastModified).
     *
     * @throws RuntimeException on network errors, other HTTP statuses or invalid JSON.
     */
    public function fetch(float $latitude, float $longitude, ?string $lastModified = null): array
    {
        if (trim($this->config->userAgent) === '') {
            throw new RuntimeException('metforecast.userAgent is not set: MET Norway requires an identifying User-Agent with a contact.');
        }

        $headers = ['User-Agent' => $this->config->userAgent, 'Accept' => 'application/json'];
        if ($lastModified) {
            $headers['If-Modified-Since'] = $lastModified;
        }

        $response = $this->http->get($this->config->baseUrl, [
            'query'       => ['lat' => round($latitude, 4), 'lon' => round($longitude, 4)],
            'headers'     => $headers,
            'timeout'     => $this->config->timeoutSeconds,
            'http_errors' => false,
        ]);

        $status  = $response->getStatusCode();
        $expires = $response->getHeaderLine('Expires');
        $result  = [
            'status'        => $status,
            'body'          => null,
            'last_modified' => $response->getHeaderLine('Last-Modified') ?: $lastModified,
            'expires'       => $expires !== '' ? (strtotime($expires) ?: null) : null,
        ];

        if ($status === 304) {
            return $result;
        }
        if ($status !== 200) {
            throw new RuntimeException("MET Norway returned HTTP {$status}: " . substr((string) $response->getBody(), 0, 200));
        }

        $body = json_decode((string) $response->getBody(), true);
        if (! is_array($body) || ! isset($body['properties']['timeseries'])) {
            throw new RuntimeException('MET Norway returned an invalid forecast document.');
        }
        $result['body'] = $body;

        return $result;
    }
}
