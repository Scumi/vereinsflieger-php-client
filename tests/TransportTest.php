<?php

declare(strict_types=1);

namespace Scumi\Vereinsflieger\Tests;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Scumi\Vereinsflieger\ApiException;
use Scumi\Vereinsflieger\ApiHost;
use Scumi\Vereinsflieger\Failure;
use Scumi\Vereinsflieger\Internal\Transport;

final class TransportTest extends TestCase
{
    #[DataProvider('hosts')]
    public function testUsesTheSelectedHostAndBoundedTimeouts(ApiHost $host, string $url): void
    {
        $mock = new MockHandler([new Response(200, [], '{"httpstatuscode":"200","accesstoken":"synthetic-token"}')]);
        $transport = new Transport($mock, $host);

        $response = $transport->request('access-token', 'GET', 'auth/accesstoken');

        self::assertSame('synthetic-token', $response->accesstoken);
        self::assertSame('GET', $mock->getLastRequest()->getMethod());
        self::assertSame($url, (string) $mock->getLastRequest()->getUri());
        self::assertSame(5.0, $mock->getLastOptions()['connect_timeout']);
        self::assertSame(15.0, $mock->getLastOptions()['timeout']);
        self::assertFalse($mock->getLastOptions()['allow_redirects']);
    }

    public static function hosts(): iterable
    {
        yield [ApiHost::Vereinsflieger, 'https://www.vereinsflieger.de/interface/rest/auth/accesstoken'];
        yield [ApiHost::FlightCenterPlus, 'https://www.flightcenterplus.de/interface/rest/auth/accesstoken'];
    }

    public function testAcceptsAnEmptyAcknowledgement(): void
    {
        $transport = new Transport(new MockHandler([new Response(200)]));

        self::assertNull($transport->request('sign-out', 'DELETE', 'auth/signout/test-token'));
    }

    public function testDecodesHtmlEntitiesInReplies(): void
    {
        // Entities observed in real replies: &#34; for a quote and &#47; for a slash.
        $transport = new Transport(new MockHandler([
            new Response(200, [], '{"0":{"town":"Bad &#34;Ort&#34;","contacts":["A &#47; B"]},"httpstatuscode":200}'),
        ]));

        $response = $transport->request('member-list', 'POST', 'user/list');

        self::assertSame('Bad "Ort"', $response->{'0'}->town);
        self::assertSame(['A / B'], $response->{'0'}->contacts);
    }

    public function testEncodesQueryParametersWithoutARequestBody(): void
    {
        $mock = new MockHandler([new Response(200, [], '[]')]);
        $transport = new Transport($mock);

        self::assertSame([], $transport->request('calendar-list', 'GET', 'calendar/list', query: ['accesstoken' => 'test&token']));
        self::assertSame('accesstoken=test%26token', $mock->getLastRequest()->getUri()->getQuery());
        self::assertSame('', (string) $mock->getLastRequest()->getBody());
    }

    public function testTransportFailureOmitsUnderlyingDiagnosticsAndDoesNotRetry(): void
    {
        $request = new Request('GET', 'https://example.test/synthetic-token');
        $timeout = new ConnectException('Timeout on synthetic-token', $request, null, ['errno' => 28]);
        $mock = new MockHandler([$timeout, new Response(200)]);
        $transport = new Transport($mock);

        try {
            $transport->request('access-token', 'GET', 'auth/accesstoken');
            self::fail('Expected a client exception');
        } catch (ApiException $exception) {
            self::assertSame(Failure::Unavailable, $exception->failure);
            self::assertSame('access-token', $exception->operation);
            self::assertStringNotContainsString('synthetic-token', (string) $exception);
            self::assertNull($exception->getPrevious());
            self::assertCount(1, $mock);
        }
    }

    #[DataProvider('failedResponses')]
    public function testClassifiesFailures(
        int $status,
        string $body,
        Failure $failure,
        int $reportedStatus,
        bool $twoFactorRequired = false,
    ): void {
        $transport = new Transport(new MockHandler([new Response($status, [], $body)]));

        try {
            $transport->request('sign-in', 'POST', 'auth/signin');
            self::fail('Expected a client exception');
        } catch (ApiException $exception) {
            self::assertSame($failure, $exception->failure);
            self::assertSame('sign-in', $exception->operation);
            self::assertSame($reportedStatus, $exception->status);
            self::assertSame($twoFactorRequired, $exception->twoFactorRequired);
            self::assertStringStartsWith('API operation sign-in failed', $exception->getMessage());
            self::assertStringNotContainsString('synthetic-private-data', $exception->getMessage());
            self::assertNull($exception->getPrevious());
        }
    }

    public static function failedResponses(): iterable
    {
        yield [403, '{"need_2fa":1,"error":"synthetic-private-data"}', Failure::Authentication, 403, true];
        yield [401, '', Failure::Authentication, 401];
        // Recorded replies of 2026-12-03: an invalid token, and a deleted or never existing flight.
        yield [200, '{"httpstatuscode":401,"error":"Unauthorized"}', Failure::Authentication, 401];
        yield [200, '{"httpstatuscode":401,"error":"Forbidden"}', Failure::Forbidden, 401];
        yield [401, '{"error":"Forbidden"}', Failure::Forbidden, 401];
        yield [200, '{"httpstatuscode":401,"error":"forbidden record"}', Failure::Authentication, 401];
        yield [200, '{"httpstatuscode":"403","need_2fa":"1"}', Failure::Authentication, 403, true];
        yield [503, '<html>synthetic-private-data</html>', Failure::Unavailable, 503];
        yield [503, '{"httpstatuscode":403,"need_2fa":1}', Failure::Unavailable, 503];
        yield [200, '{"httpstatuscode":429}', Failure::Unavailable, 429];
        yield [400, '', Failure::Rejected, 400];
        yield [302, '{"httpstatuscode":200}', Failure::Unavailable, 302];
        yield [301, '', Failure::Unavailable, 301];
        yield [200, 'synthetic-private-data', Failure::MalformedResponse, 200];
        yield [200, '{"httpstatuscode":null}', Failure::MalformedResponse, 200];
        yield [200, '{"error":"synthetic-private-data"}', Failure::MalformedResponse, 200];
    }
}
