<?php

declare(strict_types=1);

namespace Scumi\Vereinsflieger\Internal;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use Scumi\Vereinsflieger\ApiException;
use Scumi\Vereinsflieger\ApiHost;
use Scumi\Vereinsflieger\Failure;
use SensitiveParameter;
use stdClass;

/** @internal */
final class Transport
{
    private readonly Client $client;

    public function __construct(?callable $handler = null, ApiHost $host = ApiHost::Vereinsflieger)
    {
        $this->client = new Client([
            'base_uri' => $host->value . '/interface/rest/',
            'handler' => HandlerStack::create($handler ?? new CurlHandler()),
            'connect_timeout' => 5.0,
            'timeout' => 15.0,
            'allow_redirects' => false,
            'http_errors' => false,
            'headers' => ['Accept' => 'application/json'],
        ]);
    }

    public function request(
        string $operation,
        string $method,
        #[SensitiveParameter] string $path,
        #[SensitiveParameter] array $form = [],
    ): stdClass|array|null {
        try {
            $response = $this->client->request($method, $path, $form === [] ? [] : ['form_params' => $form]);
        } catch (TransferException) {
            // Guzzle exceptions can retain the request URL, credentials, and response body.
            throw new ApiException(Failure::Unavailable, $operation);
        }

        $httpStatus = $response->getStatusCode();
        $body = (string) $response->getBody();
        $data = json_decode($body, flags: JSON_BIGINT_AS_STRING);
        $status = $httpStatus;
        if ($httpStatus >= 200 && $httpStatus < 300
            && $data instanceof stdClass && property_exists($data, 'httpstatuscode')
        ) {
            $status = $data->httpstatuscode;
            if (is_string($status) && preg_match('/^[1-5][0-9]{2}$/D', $status) === 1) {
                $status = (int) $status;
            }

            if (!is_int($status) || $status < 100 || $status > 599) {
                throw new ApiException(Failure::MalformedResponse, $operation, $httpStatus);
            }
        }

        if ($status < 200 || $status >= 300) {
            $failure = match (true) {
                $status === 401, $status === 403 => Failure::Authentication,
                $status === 429, $status >= 500 => Failure::Unavailable,
                default => Failure::Rejected,
            };
            $twoFactorRequired = $operation === 'sign-in' && $status === 403
                && in_array($data->need_2fa ?? null, [1, '1'], true);

            throw new ApiException($failure, $operation, $status, $twoFactorRequired);
        }

        if ($httpStatus !== 200 || $status !== 200) {
            throw new ApiException(Failure::MalformedResponse, $operation, $httpStatus !== 200 ? $httpStatus : $status);
        }

        if (($data instanceof stdClass && !property_exists($data, 'error')) || is_array($data)) {
            return $data;
        }

        if (trim($body) === '') {
            return null;
        }

        throw new ApiException(Failure::MalformedResponse, $operation, $httpStatus);
    }
}
