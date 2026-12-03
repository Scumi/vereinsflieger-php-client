<?php

declare(strict_types=1);

namespace Scumi\Vereinsflieger\Tests;

use DateTimeImmutable;
use DateTimeZone;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Scumi\Vereinsflieger\ApiException;
use Scumi\Vereinsflieger\Calendar\CalendarEvent;
use Scumi\Vereinsflieger\Client;
use Scumi\Vereinsflieger\Failure;

final class CalendarTest extends TestCase
{
    public function testCalendarOperationsReuseOneSession(): void
    {
        $mock = new MockHandler([
            new Response(200, [], '{"accesstoken":"test&token"}'),
            new Response(200),
            static function (RequestInterface $request): Response {
                self::assertSame('GET', $request->getMethod());
                self::assertSame('/interface/rest/calendar/list', $request->getUri()->getPath());
                parse_str($request->getUri()->getQuery(), $query);
                self::assertSame([
                    'accesstoken' => 'test&token',
                    'datefrom' => '2026-09-01',
                    'dateto' => '9999-12-31',
                ], $query);
                self::assertSame('', (string) $request->getBody());

                return new Response(200, [], <<<'JSON'
                    {
                        "0": {"apoid":"123","title":"Weekend","datefrom":"2026-09-12 00:00:00","dateto":"2026-09-14 23:59:00","location":"Bronkow"},
                        "1": {"apoid":124,"title":"Club evening","datefrom":"2026-09-12 18:00","dateto":"2026-09-12 23:59","exthomepage":"1","appointmenturl":"https://example.test"},
                        "httpstatuscode":200
                    }
                    JSON);
            },
            static function (RequestInterface $request): Response {
                self::assertSame('POST', $request->getMethod());
                self::assertSame('/interface/rest/calendar/add', $request->getUri()->getPath());
                parse_str((string) $request->getBody(), $form);
                self::assertSame([
                    'accesstoken' => 'test&token',
                    'title' => 'Weekend',
                    'datefrom' => '2026-09-12 00:00',
                    'dateto' => '2026-09-14 23:59',
                    'location' => 'Bronkow',
                ], $form);

                return new Response(200, [], '{"appointment":{"apoid":"321"}}');
            },
            static function (RequestInterface $request): Response {
                self::assertSame('PUT', $request->getMethod());
                self::assertSame('/interface/rest/calendar/edit/321', $request->getUri()->getPath());
                parse_str((string) $request->getBody(), $form);
                self::assertSame('test&token', $form['accesstoken']);
                self::assertSame('2026-09-12 18:00', $form['datefrom']);
                self::assertSame('2026-09-12 23:59', $form['dateto']);
                self::assertSame('1', $form['exthomepage']);
                self::assertSame('https://example.test', $form['appointmenturl']);

                return new Response(200, [], '{"apoid":321}');
            },
            static function (RequestInterface $request): Response {
                self::assertSame('DELETE', $request->getMethod());
                self::assertSame('/interface/rest/calendar/delete/321', $request->getUri()->getPath());
                self::assertSame('accesstoken=test%26token', (string) $request->getBody());

                return new Response(200);
            },
            new Response(200),
        ]);
        $client = new Client('user', 'password', 'app-key', handler: $mock);
        $calendar = $client->calendar();
        $client->login();
        $from = new DateTimeImmutable('2026-09-01', new DateTimeZone('Europe/Berlin'));
        $events = $calendar->listEvents($from);

        self::assertSame([123, 124], array_keys($events));
        self::assertTrue($events[123]->allDay);
        self::assertNull($events[123]->externalHomepage);
        self::assertSame('2026-09-14 00:00 Europe/Berlin', $events[123]->endsAt->format('Y-m-d H:i e'));
        self::assertFalse($events[124]->allDay);
        self::assertSame('23:59', $events[124]->endsAt->format('H:i'));
        $id = $calendar->createEvent($events[123]);
        self::assertSame(321, $id);
        $calendar->updateEvent($id, $events[124]);
        $calendar->deleteEvent($id);
        self::assertTrue($client->logout());
        self::assertCount(0, $mock);

        $this->expectException(LogicException::class);
        $calendar->listEvents($from);
    }

    public function testCalendarRequiresAnOpenSession(): void
    {
        $client = new Client('user', 'password', 'app-key', handler: new MockHandler());

        $this->expectException(LogicException::class);
        $client->calendar()->listEvents(new DateTimeImmutable('2026-09-01'));
    }

    public function testPublicCalendarUsesTheHomepageCodeWithoutASession(): void
    {
        $mock = new MockHandler([new Response(200, [], <<<'JSON'
            [{"title":"Open day","datefrom":"2026-09-12 00:00","dateto":"2026-09-12 23:59","wholeday":0},
             {"title":"Fly-in","datefrom":"2026-09-13 00:00","dateto":"2026-09-14 23:59","wholeday":1,
              "location":"Clubhouse","comment":"Visitors welcome","daterange":"13.–14. September","duration":"2 Tage"}]
            JSON)]);
        $client = new Client(handler: $mock);
        $timezone = new DateTimeZone('Europe/Berlin');

        $events = $client->calendar()->listPublicEvents('homepage&code', $timezone);

        $request = $mock->getLastRequest();
        self::assertSame('POST', $request->getMethod());
        self::assertSame('/interface/rest/calendar/list/public', $request->getUri()->getPath());
        self::assertSame('hpaccesscode=homepage%26code', (string) $request->getBody());
        self::assertSame([0, 1], array_keys($events));
        self::assertFalse($events[0]->allDay);
        self::assertTrue($events[1]->allDay);
        self::assertSame('2026-09-14 00:00 Europe/Berlin', $events[1]->endsAt->format('Y-m-d H:i e'));
        self::assertSame('Visitors welcome', $events[1]->comment);
        self::assertSame('13.–14. September', $events[1]->dateRange);
        self::assertSame('2 Tage', $events[1]->duration);
    }

    public function testPersonalCalendarUsesTheSessionAndMapsTheDescription(): void
    {
        $client = $this->client(static function (RequestInterface $request): Response {
            self::assertSame('GET', $request->getMethod());
            self::assertSame('/interface/rest/calendar/list/mycalendar', $request->getUri()->getPath());
            self::assertSame('accesstoken=test-token', $request->getUri()->getQuery());
            self::assertSame('', (string) $request->getBody());

            return new Response(200, [], <<<'JSON'
                {"0":{"title":"Clubabend","datefrom":"2026-09-12 19:00","dateto":"2026-09-12 21:00",
                "description":"Members only","daterange":"12. September","duration":"2 Stunden"},"httpstatuscode":200}
                JSON);
        });

        $events = $client->calendar()->listPersonalEvents(new DateTimeZone('Europe/Berlin'));

        self::assertCount(1, $events);
        self::assertSame('Clubabend', $events[0]->title);
        self::assertSame('Members only', $events[0]->comment);
        self::assertSame('12. September', $events[0]->dateRange);
        self::assertSame('2 Stunden', $events[0]->duration);
    }

    public function testPersonalCalendarReadsDateOnlyEntriesAsAllDayEvents(): void
    {
        // Shape observed in a real calendar/list/mycalendar reply: whole-day entries carry no time.
        $client = $this->client(new Response(200, [], <<<'JSON'
            {"0":{"id":"bir1234","group":1,"datefrom":"2026-12-24","dateto":"2026-12-24","title":"Geburtstag - Muster, Alex",
            "mode":1,"daterange":"24.12.2026","duration":""},
            "1":{"id":"res5678","group":2,"datefrom":"2026-12-27","dateto":"2026-12-29","title":"Reservierung",
            "mode":2,"daterange":"27.12.2026 - 29.12.2026","duration":""},"httpstatuscode":200}
            JSON));

        $events = $client->calendar()->listPersonalEvents(new DateTimeZone('Europe/Berlin'));

        self::assertCount(2, $events);
        self::assertTrue($events[0]->allDay);
        self::assertSame('2026-12-24 00:00 Europe/Berlin', $events[0]->startsAt->format('Y-m-d H:i e'));
        self::assertNull($events[0]->endsAt);
        self::assertTrue($events[1]->allDay);
        self::assertSame('2026-12-29 00:00', $events[1]->endsAt?->format('Y-m-d H:i'));
    }

    public function testPersonalCalendarRequiresAnOpenSession(): void
    {
        $client = new Client(handler: new MockHandler());

        $this->expectException(LogicException::class);
        $client->calendar()->listPersonalEvents(new DateTimeZone('Europe/Berlin'));
    }

    public function testRejectsReversedRangeAndInvalidAppointmentIdBeforeSendingRequests(): void
    {
        $client = $this->client();
        try {
            $client->calendar()->listEvents(new DateTimeImmutable('2026-09-14'), new DateTimeImmutable('2026-09-12'));
            self::fail('Expected an invalid range');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('range', $exception->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $client->calendar()->deleteEvent(0);
    }

    public function testAcceptsTheCalendarStatusOnlyEmptyResponse(): void
    {
        $client = $this->client(new Response(200, [], '{"httpstatuscode":200}'));

        self::assertSame([], $client->calendar()->listEvents(new DateTimeImmutable('2026-09-01')));
    }

    public function testAcceptsLocalTimesSkippedByDaylightSavingTime(): void
    {
        $client = $this->client(new Response(200, [], '[{"apoid":123,"title":"Nachtflug","datefrom":"2026-03-29 02:30","dateto":"2026-03-29 04:00"}]'));

        $events = $client->calendar()->listEvents(new DateTimeImmutable('2026-03-01', new DateTimeZone('Europe/Berlin')));

        self::assertSame('2026-03-29 03:30 +02:00', $events[123]->startsAt->format('Y-m-d H:i P'));
    }

    #[DataProvider('malformedLists')]
    public function testRejectsMalformedCalendarLists(string $body): void
    {
        $client = $this->client(new Response(200, [], $body));

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('calendar-list failed (MalformedResponse)');
        $client->calendar()->listEvents(new DateTimeImmutable('2026-09-01'));
    }

    public static function malformedLists(): iterable
    {
        yield 'ambiguous empty object' => ['{}'];
        yield 'missing ID' => ['[{"title":"Clubabend","datefrom":"2026-09-12 19:00","dateto":"2026-09-12 21:00"}]'];
        yield 'invalid date' => ['[{"apoid":123,"title":"Clubabend","datefrom":"2026-02-30 19:00","dateto":"2026-09-12 21:00"}]'];
        yield 'reversed event' => ['[{"apoid":123,"title":"Clubabend","datefrom":"2026-09-12 21:00","dateto":"2026-09-12 19:00"}]'];
        $event = '{"apoid":123,"title":"Clubabend","datefrom":"2026-09-12 19:00","dateto":"2026-09-12 21:00"}';
        yield 'duplicate ID' => ["[{$event},{$event}]"];
    }

    #[DataProvider('invalidCreationIds')]
    public function testRejectsInvalidIdsAfterCreatingAnEvent(string $body): void
    {
        $client = $this->client(new Response(200, [], $body));

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('calendar-create failed (MalformedResponse)');
        $client->calendar()->createEvent(new CalendarEvent('Clubabend', new DateTimeImmutable('2026-09-12'), allDay: true));
    }

    public static function invalidCreationIds(): iterable
    {
        yield ['{"httpstatuscode":200}'];
        yield ['{"apoid":0}'];
        yield ['{"apoid":1.5}'];
        yield ['{"apoid":true}'];
        yield ['{"apoid":"1e3"}'];
        yield ['{"appointment":{"apoid":"' . PHP_INT_MAX . '0"}}'];
    }

    public function testAcceptsAppointmentIdsUpToThePhpIntegerLimit(): void
    {
        $client = $this->client(new Response(200, [], '{"apoid":"' . PHP_INT_MAX . '"}'), new Response(200));
        $id = $client->calendar()->createEvent(new CalendarEvent('Clubabend', new DateTimeImmutable('2026-09-12')));

        self::assertSame(PHP_INT_MAX, $id);
        $client->calendar()->deleteEvent($id);
    }

    #[DataProvider('homepageVisibility')]
    public function testUpdatesOnlySendExplicitHomepageVisibility(?bool $visibility, ?string $expected): void
    {
        $client = $this->client(static function (RequestInterface $request) use ($expected): Response {
            parse_str((string) $request->getBody(), $form);
            self::assertSame($expected, $form['exthomepage'] ?? null);

            return new Response(200, [], '{"apoid":123}');
        });

        $client->calendar()->updateEvent(123, new CalendarEvent(
            'Clubabend', new DateTimeImmutable('2026-09-12 19:00'), externalHomepage: $visibility,
        ));
    }

    public static function homepageVisibility(): iterable
    {
        yield 'unspecified' => [null, null];
        yield 'explicitly hidden' => [false, '0'];
    }

    #[DataProvider('invalidUpdateResponses')]
    public function testRejectsUpdatesWithoutTheRequestedAppointmentId(string $body): void
    {
        $client = $this->client(new Response(200, [], $body));

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('calendar-update failed (MalformedResponse)');
        $client->calendar()->updateEvent(123, new CalendarEvent('Clubabend', new DateTimeImmutable('2026-09-12 19:00')));
    }

    public static function invalidUpdateResponses(): iterable
    {
        yield 'empty body' => [''];
        yield 'missing ID' => ['{"httpstatuscode":200}'];
        yield 'wrong appointment' => ['{"apoid":999}'];
    }

    #[DataProvider('timedRangesWithSubMinutePrecision')]
    public function testRejectsTimedWritesThatWouldLosePrecision(string $start, string $end): void
    {
        $client = $this->client();
        $event = new CalendarEvent(
            'Clubabend',
            new DateTimeImmutable('2026-09-12 ' . $start),
            new DateTimeImmutable('2026-09-12 ' . $end),
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Timed calendar writes require whole-minute start and end times.');
        $client->calendar()->createEvent($event);
    }

    public static function timedRangesWithSubMinutePrecision(): iterable
    {
        yield 'duration would collapse' => ['19:00:30', '19:00:59'];
        yield 'end seconds' => ['19:00:00', '21:00:15'];
        yield 'start fractions' => ['19:00:00.500000', '21:00:00'];
    }

    public function testRejectsFailedCalendarWrites(): void
    {
        $client = $this->client(new Response(200, [], '{"httpstatuscode":403}'));

        try {
            $client->calendar()->deleteEvent(123);
            self::fail('Expected the service failure');
        } catch (ApiException $exception) {
            self::assertSame('calendar-delete', $exception->operation);
            self::assertSame(Failure::Authentication, $exception->failure);
        }
    }

    private function client(Response|callable ...$responses): Client
    {
        $mock = new MockHandler([new Response(200, [], '{"accesstoken":"test-token"}'), new Response(200), ...$responses]);
        $client = new Client('user', 'password', 'app-key', handler: $mock);
        $client->login();

        return $client;
    }
}
