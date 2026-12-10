<?php

namespace Tests\Unit\MetForecast;

use App\Libraries\MetForecast\MetLocationForecastClient;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\URI;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\Mock\MockCURLRequest;
use Config\App;
use Config\MetForecast;
use RuntimeException;

/**
 * @internal
 */
final class MetLocationForecastClientTest extends CIUnitTestCase
{
    private MockCURLRequest $http;
    private MetForecast $config;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config            = new MetForecast();
        $this->config->userAgent = 'TestApp/1.0 (test@example.org)';
        $this->http              = new MockCURLRequest(config(App::class), new URI(), new Response(config(App::class)));
    }

    public function testSendsRequiredHeadersAndRoundsCoordinates(): void
    {
        $this->http->setOutput($this->httpResponse(200, ['Last-Modified' => 'Wed, 09 Dec 2026 11:18:48 GMT'], '{"properties":{"timeseries":[]}}'));

        $result = $this->client()->fetch(-29.312345678, 27.487654321, 'Tue, 08 Dec 2026 10:00:00 GMT');

        $options = $this->http->curl_options;
        $this->assertStringContainsString('lat=-29.3123&lon=27.4877', $options[CURLOPT_URL]);
        $this->assertContains('User-Agent: TestApp/1.0 (test@example.org)', $options[CURLOPT_HTTPHEADER]);
        $this->assertContains('If-Modified-Since: Tue, 08 Dec 2026 10:00:00 GMT', $options[CURLOPT_HTTPHEADER]);

        $this->assertSame(200, $result['status']);
        $this->assertSame(['properties' => ['timeseries' => []]], $result['body']);
        $this->assertSame('Wed, 09 Dec 2026 11:18:48 GMT', $result['last_modified']);
    }

    public function testNotModifiedKeepsPreviousLastModified(): void
    {
        $this->http->setOutput($this->httpResponse(304, ['Expires' => 'Wed, 09 Dec 2026 13:00:00 GMT']));

        $result = $this->client()->fetch(-29.31, 27.48, 'Tue, 08 Dec 2026 10:00:00 GMT');

        $this->assertSame(304, $result['status']);
        $this->assertNull($result['body']);
        $this->assertSame('Tue, 08 Dec 2026 10:00:00 GMT', $result['last_modified']);
        $this->assertSame(strtotime('2026-12-09 13:00:00 UTC'), $result['expires']);
    }

    public function testRefusesToCallMetWithoutUserAgent(): void
    {
        $this->config->userAgent = '';

        $this->expectException(RuntimeException::class);
        $this->client()->fetch(-29.31, 27.48);
    }

    public function testErrorStatusThrows(): void
    {
        $this->http->setOutput($this->httpResponse(403, [], 'Forbidden'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 403');
        $this->client()->fetch(-29.31, 27.48);
    }

    private function client(): MetLocationForecastClient
    {
        return new MetLocationForecastClient($this->config, $this->http);
    }

    private function httpResponse(int $status, array $headers = [], string $body = ''): string
    {
        $lines = ["HTTP/1.1 {$status} X"];
        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }

        return implode("\r\n", $lines) . "\r\n\r\n" . $body;
    }
}
