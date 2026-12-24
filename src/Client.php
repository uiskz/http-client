<?php
declare(strict_types=1);

namespace Uiskz\HttpClient;

use Composer\InstalledVersions;

/**
 * Library for sending HTTP requests using curl.
 *
 * The client logs nothing: what is sent to a supplier and what is secret in it is the
 * supplier's to log and mask. A {@see Response} carries the request as it was sent and the
 * time it took, and {@see self::onExchange()} hands every request and its response to a
 * listener as soon as it is done; Uiskz\Travel\Logging\HttpExchangeTrait logs them as
 * supplier exchanges.
 * @author Dmitriy Gritsenko <dg@uis.kz>
 * @package Uiskz\HttpClient
 * @version 1.0.0
 */
class Client
{
    const string METHOD_GET = 'get';

    const string METHOD_POST = 'post';

    private string $version;

    /** @var (callable(Response, array): void)|null */
    private $exchangeListener = null;

    const string COMPRESSION_GZIP = 'gzip';

    /** @deprecated since 1.1, removed in 2.0 with {@see self::getLastRequest()} */
    private string $lastRequest = '';

    /** @deprecated since 1.1, removed in 2.0 with {@see self::getLastRequestHeaders()} */
    private array $lastRequestHeaders = [];

    /** @deprecated since 1.1, removed in 2.0 with {@see self::getLastResponse()} */
    private string $lastResponse = '';

    /** @deprecated since 1.1, removed in 2.0 with {@see self::getLastResponseHeaders()} */
    private array $lastResponseHeaders = [];

    public function __construct()
    {
        $this->version = (string)InstalledVersions::getPrettyVersion('uiskz/http-client');
    }

    /**
     * Sets the listener called after every request, with its {@see Response} and the context
     * the caller gave the request. Null removes it. A listener that throws does not fail the
     * request.
     *
     * @param (callable(Response $response, array $context): void)|null $listener
     */
    public function onExchange(?callable $listener): static
    {
        $this->exchangeListener = $listener;

        return $this;
    }

    /**
     * Sends an HTTP request to the specified URL with the given parameters.
     *
     * @param string $url The endpoint URL to which the request should be sent.
     * @param array $params An array of request parameters, which may include:
     *                      - timeout (int): Connection timeout in seconds, 30 when not given.
     *                      - request_timeout (int): Timeout of the whole request in seconds, 300 when not given.
     *                      - resolve (string[]): Addresses to connect to instead of resolving the host, as
     *                        `host:port:address` (CURLOPT_RESOLVE; an IPv6 address in brackets): pins the
     *                        connection to the addresses the caller checked.
     *                      - method (string): HTTP method (e.g., 'get', 'post').
     *                      - auth (array): An array containing username and password for authentication.
     *                      - body (mixed): Request body data. Can be a string or array.
     *                      - json (array): JSON payload to be sent in the request body.
     *                      - compression (int): Compression type (e.g., COMPRESSION_GZIP).
     *                      - headers (array): Additional custom headers to include in the request.
     * @param array $context Passed to the {@see self::onExchange()} listener as it is: e.g. `operation`,
     *                       the supplier's name of the call, and `attributes` such as the PNR.
     * Redirects are never followed: a 3xx is the response.
     *
     * @return Response A Response object containing the HTTP status code, headers, body, and potential error information.
     */
    public function sendRequest(string $url, array $params, array $context = []): Response
    {
        $response = new Response();
        $this->lastResponse = '';
        $this->lastResponseHeaders = [];
        $method = empty($params['method']) ? 'GET' : strtoupper($params['method']);

        if (empty($params['timeout'])) {
            $timeOut = 30;
        } else {
            $timeOut = (int)$params['timeout'];
        }

        $curl = curl_init($url);
        $rawHeaders = '';
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($curl, CURLOPT_HEADER, false);
        curl_setopt($curl, CURLOPT_HEADERFUNCTION, static function ($curl, string $headerLine) use (&$rawHeaders): int {
            $rawHeaders .= $headerLine;
            return strlen($headerLine);
        });
        curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, $timeOut);
        curl_setopt($curl, CURLOPT_TIMEOUT, empty($params['request_timeout']) ? 300 : (int)$params['request_timeout']);
        curl_setopt($curl, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);
        if (!empty($params['resolve'])) {
            curl_setopt($curl, CURLOPT_RESOLVE, array_values($params['resolve']));
        }
        if (empty($params['method'])) {
            curl_setopt($curl, CURLOPT_CUSTOMREQUEST, 'GET');
        } else {
            curl_setopt($curl, CURLOPT_CUSTOMREQUEST, strtoupper($params['method']));
        }

        if (!empty($params['auth'])) {
            curl_setopt($curl, CURLOPT_USERPWD, $params['auth'][0] . ':' .$params['auth'][1]);
        }

        $headers = [
            'User-Agent' => 'UIS HTTP Client ' . $this->version
        ];

        $body = '';
        if (!empty($params['method']) && self::METHOD_GET !== strtolower($params['method'])) {
            if (!empty($params['body'])) {
                $body = $params['body'];
                if (!is_string($params['body'])) {
                    $body = http_build_query($params['body']);
                }
            } elseif (!empty($params['json'])) {
                $headers['Accept'] = 'application/json';
                $headers['Content-Type'] = 'application/json; charset=utf-8';
                $body = json_encode($params['json']);
            }
            if (!empty($body)) {
                curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
            }
            $headers['Content-Length'] = strlen($body);
        }

        if (!empty($params['headers'])) {
            $headers = array_merge($headers, $params['headers']);
        }
        $this->lastRequest = $body;
        $this->lastRequestHeaders = $headers;

        if (!empty($params['compression']) && self::COMPRESSION_GZIP == $params['compression']) {
            curl_setopt($curl, CURLOPT_ENCODING, 'gzip');
        }

        $response->url = $url;
        $response->method = $method;
        $response->requestHeaders = $headers;
        $response->requestBody = (string)$body;

        curl_setopt($curl, CURLOPT_HTTPHEADER, $this->prepareHeaders($headers));

        $started = hrtime(true);
        $result = curl_exec($curl);
        $response->durationMs = round((hrtime(true) - $started) / 1e6, 3);
        if ($result === false) {
            $result = '';
        }

        $response->code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        if (curl_errno($curl)) {
            $response->error = curl_error($curl);
        } else {
            $response->headers = $this->parseHeaders($rawHeaders);
            $response->body = $result;
            $this->lastResponse = $result;
            $this->lastResponseHeaders = $response->headers;
        }
        $this->notifyExchange($response, $context);

        return $response;
    }

    /**
     * Calls the {@see self::onExchange()} listener; for a subclass, e.g. a test double that
     * answers without the network.
     */
    protected function notifyExchange(Response $response, array $context): void
    {
        if ($this->exchangeListener === null) {
            return;
        }

        try {
            ($this->exchangeListener)($response, $context);
        } catch (\Throwable) {
            // A listener logs: that must not cost the request.
        }
    }

    /**
     * Method sends multiple simultaneous requests to the URLs provided in the array.
     * A request's `context` is passed to the {@see self::onExchange()} listener with its response.
     * @param array $requests
     * @param array $customHeaders
     * @return Response[]
     */
    public function sendMultiRequest(array $requests, array $customHeaders = []): array
    {
        $responses = [];

        $curlHandles = [];
        $master = curl_multi_init();
        foreach ($requests as $i => $request) {
            if (empty($request['responseAttributes'])) {
                $request['responseAttributes'] = [
                    'url' => $request['url'],
                ];
            }
            $curlHandles[$i] = [
                'attributes' => $request['responseAttributes'],
                'handle' => $this->getCurlHandle($request, $customHeaders),
                'headers' => $this->multiRequestHeaders($customHeaders, (string)json_encode($request['json'] ?? null)),
                'body' => (string)json_encode($request['json'] ?? null),
                'url' => (string)$request['url'],
                'context' => is_array($request['context'] ?? null) ? $request['context'] : [],
            ];
            curl_multi_add_handle($master, $curlHandles[$i]['handle']);
        }

        $running = 0;
        do {
            curl_multi_exec($master, $running);
            if ($running > 0) {
                curl_multi_select($master, 0.1);
            }
        } while ($running > 0);

        foreach ($curlHandles as $i => $curlHandle) {
            $handle = $curlHandle['handle'];
            $response = new Response();
            $response->url = $curlHandle['url'];
            $response->method = 'POST';
            $response->requestHeaders = $curlHandle['headers'];
            $response->requestBody = $curlHandle['body'];
            $response->code = curl_getinfo($handle, CURLINFO_HTTP_CODE);
            $response->durationMs = round((float)curl_getinfo($handle, CURLINFO_TOTAL_TIME) * 1000, 3);
            if (curl_errno($handle)) {
                $response->error = curl_error($handle);
            } else {
                $result = curl_multi_getcontent($handle);
                $header_size = curl_getinfo($handle, CURLINFO_HEADER_SIZE);
                $header = substr($result, 0, $header_size);
                $body = substr($result, $header_size);
                $response->headers = $this->parseHeaders($header);
                $response->body = $body;
            }
            $this->notifyExchange($response, $curlHandle['context']);
            $responses[$i] = [
                'attributes' => $curlHandle['attributes'],
                'response' => $response,
            ];
            curl_multi_remove_handle($master, $handle); // Remove the handle
        }

        curl_multi_close($master); // Close the multi handle

        return $responses;
    }

    /**
     * The headers of a request of {@see self::sendMultiRequest()}.
     * @return array<string, string|int>
     */
    private function multiRequestHeaders(array $customHeaders, string $body): array
    {
        $headers = [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json; charset=utf-8',
            'User-Agent' => 'UIS HTTP Client ' . $this->version
        ];

        if (!empty($customHeaders)) {
            $headers = array_merge($headers, $customHeaders);
        }
        $headers['Content-Length'] = strlen($body);

        return $headers;
    }

    protected function getCurlHandle(array $request, array $customHeaders = []): \CurlHandle|bool
    {
        $timeOut = 15;

        $headers = [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json; charset=utf-8',
            'User-Agent' => 'UIS HTTP Client ' . $this->version
        ];

        if (!empty($customHeaders)) {
            $headers = array_merge($headers, $customHeaders);
        }

        $ch = curl_init($request['url']);
        if ($ch) {
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_HEADER, 1);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $timeOut);
            curl_setopt($ch, CURLOPT_TIMEOUT, 300);
            curl_setopt($ch, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'POST');
            curl_setopt($ch, CURLOPT_ENCODING, 'gzip');
            $body = json_encode($request['json']);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            $headers['Content-Length'] = mb_strlen($body);
            $headers = $this->prepareHeaders($headers);
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }

        return $ch;
    }

    /**
     * Prepares headers for HTTP request by formatting them into an array of strings.
     *
     * @param array $headers Associative array of headers where keys are header names and values are header values.
     * @return array Array of formatted headers as strings.
     */
    protected function prepareHeaders(array $headers): array
    {
        $data = [];
        foreach ($headers as $header => $value) {
            $data[] = $header . ': ' . $value;
        }

        return $data;
    }

    /**
     * Parses the raw HTTP headers string into an associative array.
     *
     * @param string $headers The raw headers string to be parsed.
     *                        Each header should be separated by a newline character.
     * @return array An associative array of parsed headers where the keys are the header names
     *               and the values are the corresponding header values. If multiple 'Set-Cookie'
     *               headers are present, they are grouped as an array under the 'Set-Cookie' key.
     */
    protected function parseHeaders(string $headers): array
    {
        $data = [];
        $temp = explode("\n", $headers);
        array_shift($temp);
        foreach ($temp as $headerStr) {
            if (!empty($headerStr)) {
                $headerVal = explode(':', $headerStr, 2);
                if (count($headerVal) == 2) {
                    if (strtolower($headerVal[0]) == 'set-cookie') {
                        $data[$headerVal[0]][] = trim($headerVal[1]);
                    } else {
                        $data[$headerVal[0]] = trim($headerVal[1]);
                    }
                }
            }
        }

        return $data;
    }

    /**
     * The body of the last {@see self::sendRequest()}; not set by {@see self::sendMultiRequest()}.
     * @deprecated since 1.1, removed in 2.0: use {@see Response::$requestBody} of the response,
     *             or log with {@see self::onExchange()}.
     */
    public function getLastRequest(): string
    {
        return $this->lastRequest;
    }

    /**
     * The headers of the last {@see self::sendRequest()}; not set by {@see self::sendMultiRequest()}.
     * @deprecated since 1.1, removed in 2.0: use {@see Response::$requestHeaders} of the response,
     *             or log with {@see self::onExchange()}.
     */
    public function getLastRequestHeaders(): array
    {
        return $this->lastRequestHeaders;
    }

    /**
     * The body of the response to the last {@see self::sendRequest()}, empty on a transport error;
     * not set by {@see self::sendMultiRequest()}.
     * @deprecated since 1.1, removed in 2.0: use {@see Response::$body} of the response,
     *             or log with {@see self::onExchange()}.
     */
    public function getLastResponse(): string
    {
        return $this->lastResponse;
    }

    /**
     * The headers of the response to the last {@see self::sendRequest()}, empty on a transport error;
     * not set by {@see self::sendMultiRequest()}.
     * @deprecated since 1.1, removed in 2.0: use {@see Response::$headers} of the response,
     *             or log with {@see self::onExchange()}.
     */
    public function getLastResponseHeaders(): array
    {
        return $this->lastResponseHeaders;
    }
}