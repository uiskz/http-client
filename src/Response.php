<?php

declare(strict_types=1);
namespace Uiskz\HttpClient;

/**
 * Library for sending HTTP requests using curl
 * @author Dmitriy Gritsenko <dg@uis.kz>
 * @package Uiskz\HttpClient
 * @version 1.0.0
 */
class Response
{
    public int $code = 200;

    public string $response = '';

    public string $body = '';

    public array $headers = [];

    public string $error = '';

    /** The request this is the response to, as sent: for a caller logging the exchange itself. */
    public string $url = '';

    public string $method = '';

    /** @var array<string, string|int> */
    public array $requestHeaders = [];

    public string $requestBody = '';

    /** Milliseconds from sending the request to receiving the whole response. */
    public float $durationMs = 0.0;

    /**
     * Method returns header value by header name. Returns null if the header is not found.
     */
    public function getHeader(string $header): ?string
    {
        foreach ($this->headers as $headerID => $value) {
            if (strtolower($headerID) == strtolower($header)) {
                return $value;
            }
        }

        return null;
    }
}