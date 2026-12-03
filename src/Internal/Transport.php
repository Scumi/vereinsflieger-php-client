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
            // Only curl applies `timeout` to the whole request; the stream handler applies it per read.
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
        #[SensitiveParameter] array $query = [],
    ): stdClass|array|null {
        $options = $form === [] ? [] : ['form_params' => $form];
        if ($query !== []) {
            $options['query'] = $query;
        }

        try {
            $response = $this->client->request($method, $path, $options);
        } catch (TransferException) {
            // Guzzle exceptions can retain the request URL, credentials, and response body.
            throw new ApiException(Failure::Unavailable, $operation);
        }

        $httpStatus = $response->getStatusCode();
        $body = (string) $response->getBody();
        $data = self::decodeEntities(json_decode($body, flags: JSON_BIGINT_AS_STRING));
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
                // Observed: the service also answers 401 for a deleted or unknown record, telling it apart only by
                // the exact error code "Forbidden"; an invalid token sends "Unauthorized".
                $status === 401 && $data instanceof stdClass && ($data->error ?? null) === 'Forbidden' => Failure::Forbidden,
                $status === 401, $status === 403 => Failure::Authentication,
                // A redirect points away from the API, for example to a maintenance page.
                $status >= 300 && $status < 400,
                $status === 429,
                $status >= 500 => Failure::Unavailable,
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

    public function acknowledge(
        string $operation,
        string $method,
        #[SensitiveParameter] string $path,
        #[SensitiveParameter] array $form = [],
    ): void {
        if (is_array($this->request($operation, $method, $path, $form))) {
            throw new ApiException(Failure::MalformedResponse, $operation, 200);
        }
    }

    /** @return list<stdClass> */
    public static function listRows(#[SensitiveParameter] stdClass|array|null $response, string $operation): array
    {
        $rows = (array) $response;
        unset($rows['httpstatuscode']);
        if (!array_is_list($rows)) {
            ksort($rows);
        }

        // A status-only object does not establish that a list is empty.
        if (!array_is_list($rows) || ($rows === [] && !is_array($response))) {
            throw new ApiException(Failure::MalformedResponse, $operation);
        }

        foreach ($rows as $row) {
            if (!$row instanceof stdClass) {
                throw new ApiException(Failure::MalformedResponse, $operation);
            }
        }

        return $rows;
    }

    /** The service HTML-encodes text in its replies, for example `"` as `&#34;` and `/` as `&#47;`. */
    private static function decodeEntities(#[SensitiveParameter] mixed $value): mixed
    {
        if (is_string($value)) {
            return html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        if (is_array($value)) {
            return array_map(self::decodeEntities(...), $value);
        }
        if ($value instanceof stdClass) {
            foreach (get_object_vars($value) as $key => $entry) {
                $value->$key = self::decodeEntities($entry);
            }
        }

        return $value;
    }
}
