<?php

declare(strict_types=1);

namespace Scumi\Vereinsflieger\Tests;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Scumi\Vereinsflieger\ApiException;
use Scumi\Vereinsflieger\ApiHost;
use Scumi\Vereinsflieger\Client;
use Scumi\Vereinsflieger\Failure;
use Scumi\Vereinsflieger\Members\Member;

final class ClientTest extends TestCase
{
    public function testLoginRequiresCredentials(): void
    {
        $this->expectException(LogicException::class);
        (new Client(handler: new MockHandler()))->login();
    }

    public function testDebugOutputOmitsCredentialsAndSessionToken(): void
    {
        $client = new Client('secret-user', 'secret-password', 'secret-app-key', 42, handler: new MockHandler([
            new Response(200, [], '{"accesstoken":"secret-token"}'),
            new Response(200),
        ]));
        $client->login();

        ob_start();
        var_dump($client);
        $output = ob_get_clean() . print_r($client, true);

        self::assertStringContainsString('loggedIn', $output);
        foreach (['secret-user', 'secret-password', md5('secret-password'), 'secret-app-key', 'secret-token'] as $secret) {
            self::assertStringNotContainsString($secret, $output);
        }
    }

    public function testListsMembersWithinOneAuthenticatedSession(): void
    {
        $mock = new MockHandler([
            static function (RequestInterface $request): Response {
                self::assertSame('GET', $request->getMethod());
                self::assertSame('/interface/rest/auth/accesstoken', $request->getUri()->getPath());

                return new Response(200, [], '{"accesstoken":"test/token"}');
            },
            static function (RequestInterface $request): Response {
                self::assertSame('/interface/rest/auth/signin', $request->getUri()->getPath());
                self::assertSame('POST', $request->getMethod());
                parse_str((string) $request->getBody(), $form);
                self::assertSame('application/x-www-form-urlencoded', $request->getHeaderLine('Content-Type'));
                self::assertSame([
                    'accesstoken' => 'test/token',
                    'username' => 'user',
                    'password' => md5('password'),
                    'appkey' => 'app-key',
                    'cid' => '42',
                    'auth_secret' => '123456',
                ], $form);

                return new Response(200);
            },
            static function (RequestInterface $request): Response {
                self::assertSame('POST', $request->getMethod());
                self::assertSame('https://www.flightcenterplus.de/interface/rest/user/list', (string) $request->getUri());
                self::assertSame('accesstoken=test%2Ftoken', (string) $request->getBody());

                return new Response(200, [], <<<'JSON'
                    {
                        "1": {"uid": "18"},
                        "httpstatuscode": 200,
                        "0": {
                            "uid": "17"
                        }
                    }
                    JSON);
            },
            new Response(200, [], '{"httpstatuscode":200}'),
        ]);

        $client = $this->client($mock);
        $client->login(twoFactorCode: '123456');
        $members = $client->members()->list();

        self::assertSame([17, 18], [$members[0]->uid(), $members[1]->uid()]);
        self::assertInstanceOf(Member::class, $members[0]);
        self::assertTrue($client->logout());
        self::assertSignedOut($mock, 'test%2Ftoken');
    }

    #[DataProvider('passwords')]
    public function testHashesThePasswordAsLatin1(string $password, string $expectedHash): void
    {
        $mock = new MockHandler([
            new Response(200, [], '{"accesstoken":"test-token"}'),
            static function (RequestInterface $request) use ($expectedHash): Response {
                parse_str((string) $request->getBody(), $form);
                self::assertSame($expectedHash, $form['password']);

                return new Response(200);
            },
        ]);

        (new Client('user', $password, 'app-key', handler: $mock))->login();
        self::assertCount(0, $mock);
    }

    public static function passwords(): iterable
    {
        yield 'ASCII' => ['password', md5('password')];
        yield 'umlauts' => ['Flugplatz-äöüß§', md5("Flugplatz-\xE4\xF6\xFC\xDF\xA7")];
        yield 'outside Latin-1' => ['Preis-€', md5('Preis-?')];
    }

    public function testReusesAnExplicitSessionUntilLogout(): void
    {
        $mock = new MockHandler([
            new Response(200, [], '{"accesstoken":"test-token"}'),
            new Response(200),
            new Response(200, [], '[{"uid":17}]'),
            new Response(200, [], '[{"uid":18}]'),
            new Response(200),
        ]);
        $client = $this->client($mock);

        $members = $client->members();
        $client->login();
        $client->login();
        self::assertSame(17, $members->list()[0]->uid());
        self::assertSame(18, $members->list()[0]->uid());
        self::assertSame('accesstoken=test-token', (string) $mock->getLastRequest()->getBody());
        self::assertTrue($client->logout());
        self::assertTrue($client->logout());
        self::assertSignedOut($mock);

        $this->expectException(LogicException::class);
        $members->list();
    }

    public function testRecoversFromAnExpiredSessionWithLogoutAndLogin(): void
    {
        $mock = new MockHandler([
            new Response(200, [], '{"accesstoken":"expired-token"}'),
            new Response(200),
            new Response(401),
            new Response(401),
            new Response(200, [], '{"accesstoken":"test-token"}'),
            new Response(200),
            new Response(200, [], '[{"uid":17}]'),
        ]);
        $client = $this->client($mock);
        $client->login();

        try {
            $client->members()->list();
            self::fail('Expected the expired session to be rejected');
        } catch (ApiException $exception) {
            self::assertSame(Failure::Authentication, $exception->failure);
        }

        self::assertFalse($client->logout());
        $client->login();
        self::assertSame(17, $client->members()->list()[0]->uid());
        self::assertSame('accesstoken=test-token', (string) $mock->getLastRequest()->getBody());
        self::assertCount(0, $mock);
    }

    public function testRequiresLoginBeforeListingMembers(): void
    {
        $this->expectException(LogicException::class);
        $this->client(new MockHandler())->members()->list();
    }

    public function testFetchesTheSignedInMemberInTheOpenSession(): void
    {
        $fields = [
            'uid' => 17,
            'memberid' => '0042',
            'firstname' => 'Alex',
            'lastname' => 'Example',
            'email' => 'alex@example.test',
            'status' => 'aktiv',
            'roles' => ['Fluglehrer'],
            'sector' => ['Segelflug'],
        ];
        $mock = self::session(new Response(200, [], json_encode($fields, JSON_THROW_ON_ERROR)), new Response(200));
        $client = $this->client($mock);
        $client->login();

        $member = $client->members()->signedInMember();

        $request = $mock->getLastRequest();
        self::assertSame('POST', $request->getMethod());
        self::assertSame('/interface/rest/auth/getuser', $request->getUri()->getPath());
        self::assertSame('accesstoken=test-token', (string) $request->getBody());
        self::assertSame(17, $member->uid());
        self::assertSame('0042', $member->memberNumber());
        self::assertSame('aktiv', $member->status());
        self::assertSame(['Fluglehrer'], $member->roles());
        self::assertSame(['Segelflug'], $member->sectors());
        self::assertSame($fields, $member->fields());
        self::assertTrue($client->logout());
        self::assertSignedOut($mock);
    }

    public function testRequiresLoginBeforeFetchingTheSignedInMember(): void
    {
        $this->expectException(LogicException::class);
        $this->client(new MockHandler())->members()->signedInMember();
    }

    #[DataProvider('invalidSignedInMembers')]
    public function testRejectsMalformedSignedInMemberResponses(string $body): void
    {
        $client = $this->client(self::session(new Response(200, [], $body), new Response(200)));
        $client->login();

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('signed-in-member failed (MalformedResponse)');
        $client->members()->signedInMember();
    }

    public static function invalidSignedInMembers(): iterable
    {
        yield 'empty response' => ['{"httpstatuscode":200}'];
        yield 'list instead of a record' => ['[{"uid":17}]'];
        yield 'invalid status' => ['{"uid":17,"status":false}'];
    }

    public function testAcceptsAnExplicitEmptyList(): void
    {
        $mock = self::session(new Response(200, [], '[]'), new Response(200));

        $client = $this->client($mock);
        $client->login();
        $members = $client->members()->list();

        self::assertSame([], $members);
        self::assertTrue($client->logout());
        self::assertSignedOut($mock);
    }

    public function testOmitsTheClubIdWhenNoneIsConfigured(): void
    {
        $mock = new MockHandler([
            new Response(200, [], '{"accesstoken":"test-token"}'),
            static function (RequestInterface $request): Response {
                parse_str((string) $request->getBody(), $form);
                self::assertArrayNotHasKey('cid', $form);
                self::assertArrayNotHasKey('auth_secret', $form);

                return new Response(200);
            },
            new Response(200, [], '[{"uid":17}]'),
            new Response(200),
        ]);

        $client = new Client('user', 'password', 'app-key', handler: $mock);
        $client->login();
        $members = $client->members()->list();

        self::assertSame(17, $members[0]->uid());
        self::assertTrue($client->logout());
        self::assertCount(0, $mock);
    }

    #[DataProvider('failedSignOuts')]
    public function testLogoutReportsFailureAndClearsTheSession(Response|ConnectException $failure): void
    {
        $mock = self::session(new Response(200, [], '[{"uid":17}]'), $failure);

        $client = $this->client($mock);
        $client->login();
        $members = $client->members()->list();
        self::assertSame(17, $members[0]->uid());

        self::assertFalse($client->logout());
        self::assertTrue($client->logout());
        self::assertSignedOut($mock);
    }

    public static function failedSignOuts(): iterable
    {
        yield 'accepted without confirmation' => [new Response(202)];
        yield 'unexpected list' => [new Response(200, [], '[]')];
        yield 'service error' => [new Response(503)];
        yield 'timeout' => [new ConnectException('Synthetic timeout', new Request('DELETE', 'https://example.test/'))];
    }

    public function testDoesNotDownloadOrSignOutAfterRejectedSignIn(): void
    {
        $mock = new MockHandler([
            new Response(200, [], '{"accesstoken":"test-token"}'),
            new Response(403, [], '{"need_2fa":1,"error":"private-marker"}'),
            new Response(200),
        ]);

        try {
            $this->client($mock)->login();
            self::fail('Expected an authentication failure');
        } catch (ApiException $exception) {
            self::assertSame(Failure::Authentication, $exception->failure);
            self::assertSame('sign-in', $exception->operation);
            self::assertTrue($exception->twoFactorRequired);
            self::assertStringNotContainsString('private-marker', (string) $exception);
            self::assertCount(1, $mock);
        }
    }

    public function testAttemptsSignOutWhenSignInTimesOut(): void
    {
        $mock = new MockHandler([
            new Response(200, [], '{"accesstoken":"test-token"}'),
            new ConnectException('Synthetic timeout', new Request('POST', 'https://example.test/')),
            new Response(503),
        ]);

        try {
            $this->client($mock)->login();
            self::fail('Expected the original sign-in failure');
        } catch (ApiException $exception) {
            self::assertSame(Failure::Unavailable, $exception->failure);
            self::assertSame('sign-in', $exception->operation);
            self::assertSignedOut($mock);
        }
    }

    #[DataProvider('badTokenResponses')]
    public function testRejectsMalformedTokens(string $body): void
    {
        $mock = new MockHandler([new Response(200, [], $body)]);

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('access-token failed (MalformedResponse)');
        $this->client($mock)->login();
    }

    public static function badTokenResponses(): iterable
    {
        yield ['{'];
        yield ['{}'];
        yield ['{"accesstoken":""}'];
        yield ['{"accesstoken":42}'];
    }

    #[DataProvider('failedDownloads')]
    public function testFailedDownloadLeavesSessionOpenWithoutLeakingPayload(
        int $status,
        string $body,
        Failure $failure,
    ): void {
        $mock = self::session(new Response($status, [], $body), new Response(200));
        $client = $this->client($mock);
        $client->login();

        try {
            $client->members()->list();
            self::fail('Expected the original download failure');
        } catch (ApiException $exception) {
            self::assertSame($failure, $exception->failure);
            self::assertSame('member-list', $exception->operation);
            self::assertStringNotContainsString('private-marker', (string) $exception);
            self::assertStringNotContainsString('test-token', (string) $exception);
            self::assertCount(1, $mock);
            self::assertTrue($client->logout());
        }
        self::assertSignedOut($mock);
    }

    public static function failedDownloads(): iterable
    {
        yield [401, '{"error":"private-marker"}', Failure::Authentication];
        yield [200, '{"httpstatuscode":503,"error":"private-marker"}', Failure::Unavailable];
        yield [206, '[{"uid":17}]', Failure::MalformedResponse];
        yield [206, '{"0":{"uid":17},"httpstatuscode":200}', Failure::MalformedResponse];
        yield [200, '{"0":{"uid":17},"httpstatuscode":206}', Failure::MalformedResponse];
        yield [200, '<html>private-marker</html>', Failure::MalformedResponse];
        yield [200, '{"httpstatuscode":200}', Failure::MalformedResponse];
        yield [200, '{}', Failure::MalformedResponse];
        yield [200, '{"0":{"uid":17},"2":{"uid":18}}', Failure::MalformedResponse];
        yield [200, '{"0":{"uid":17},"unexpected":{"uid":18}}', Failure::MalformedResponse];
        yield [200, '[{"uid":17},{"firstname":"private-marker"}]', Failure::MalformedResponse];
        yield [200, '[{"uid":17},{"uid":"17"}]', Failure::MalformedResponse];
    }

    private function client(MockHandler $mock): Client
    {
        return new Client('user', 'password', 'app-key', 42, ApiHost::FlightCenterPlus, $mock);
    }

    private static function session(Response $download, Response|ConnectException $signOut): MockHandler
    {
        return new MockHandler([new Response(200, [], '{"accesstoken":"test-token"}'), new Response(200), $download, $signOut]);
    }

    private static function assertSignedOut(MockHandler $mock, string $encodedToken = 'test-token'): void
    {
        self::assertSame('DELETE', $mock->getLastRequest()->getMethod());
        self::assertSame(
            'https://www.flightcenterplus.de/interface/rest/auth/signout/' . $encodedToken,
            (string) $mock->getLastRequest()->getUri(),
        );
        self::assertCount(0, $mock);
    }
}
