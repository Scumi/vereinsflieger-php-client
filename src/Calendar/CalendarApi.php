<?php

declare(strict_types=1);

namespace Scumi\Vereinsflieger\Calendar;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Scumi\Vereinsflieger\ApiException;
use Scumi\Vereinsflieger\Failure;
use Scumi\Vereinsflieger\Internal\Transport;
use SensitiveParameter;
use stdClass;

final readonly class CalendarApi
{
    /**
     * @internal
     * @param Closure(string): string $requireSession
     */
    public function __construct(
        private Transport $transport,
        private Closure $requireSession,
    ) {
    }

    /** @return array<int, CalendarEvent> Events keyed by appointment ID. */
    public function listEvents(DateTimeImmutable $from, ?DateTimeImmutable $to = null): array
    {
        $token = ($this->requireSession)('calendar()->' . __FUNCTION__);
        $timezone = $from->getTimezone();
        $firstDate = $from->format('Y-m-d');
        $lastDate = $to?->setTimezone($timezone)->format('Y-m-d') ?? '9999-12-31';
        if ($lastDate < $firstDate) {
            throw new InvalidArgumentException('The calendar range cannot end before it starts.');
        }

        $response = $this->transport->request('calendar-list', 'GET', 'calendar/list', query: [
            'accesstoken' => $token,
            'datefrom' => $firstDate,
            'dateto' => $lastDate,
        ]);

        $events = [];
        foreach (self::calendarRows($response, 'calendar-list') as $row) {
            $id = self::responseAppointmentId($row->apoid ?? null, 'calendar-list');
            if (isset($events[$id])) {
                throw new ApiException(Failure::MalformedResponse, 'calendar-list');
            }
            $events[$id] = self::eventFromResponse($row, $timezone, 'calendar-list');
        }

        return $events;
    }

    /** @return list<CalendarEvent> */
    public function listPublicEvents(#[SensitiveParameter] string $homepageAccessCode, DateTimeZone $timezone): array
    {
        if (trim($homepageAccessCode) === '') {
            throw new InvalidArgumentException('The public calendar requires a homepage access code.');
        }

        $operation = 'calendar-public-list';
        $response = $this->transport->request($operation, 'POST', 'calendar/list/public', [
            'hpaccesscode' => $homepageAccessCode,
        ]);

        return self::feedEvents($response, $timezone, $operation, 'comment');
    }

    /** @return list<CalendarEvent> */
    public function listPersonalEvents(DateTimeZone $timezone): array
    {
        $operation = 'calendar-personal-list';
        $response = $this->transport->request($operation, 'GET', 'calendar/list/mycalendar', query: [
            'accesstoken' => ($this->requireSession)('calendar()->' . __FUNCTION__),
        ]);

        return self::feedEvents($response, $timezone, $operation, 'description');
    }

    public function createEvent(#[SensitiveParameter] CalendarEvent $event): int
    {
        $token = ($this->requireSession)('calendar()->' . __FUNCTION__);
        $response = $this->transport->request(
            'calendar-create', 'POST', 'calendar/add', $this->calendarForm($token, $event),
        );

        return self::writtenAppointmentId($response, 'calendar-create');
    }

    public function updateEvent(int $id, #[SensitiveParameter] CalendarEvent $event): void
    {
        $token = ($this->requireSession)('calendar()->' . __FUNCTION__);
        $response = $this->transport->request(
            'calendar-update', 'PUT', 'calendar/edit/' . self::appointmentId($id), $this->calendarForm($token, $event),
        );
        if (self::writtenAppointmentId($response, 'calendar-update') !== $id) {
            throw new ApiException(Failure::MalformedResponse, 'calendar-update');
        }
    }

    public function deleteEvent(int $id): void
    {
        $token = ($this->requireSession)('calendar()->' . __FUNCTION__);
        $this->transport->acknowledge('calendar-delete', 'DELETE', 'calendar/delete/' . self::appointmentId($id), ['accesstoken' => $token]);
    }

    private function calendarForm(
        #[SensitiveParameter] string $token,
        #[SensitiveParameter] CalendarEvent $event,
    ): array {
        $start = $event->startsAt;
        $end = $event->endsAt?->setTimezone($start->getTimezone()) ?? $start;
        if (!$event->allDay && ($start->format('s.u') !== '00.000000' || $end->format('s.u') !== '00.000000')) {
            throw new InvalidArgumentException('Timed calendar writes require whole-minute start and end times.');
        }

        $dateFrom = $start->format($event->allDay ? 'Y-m-d 00:00' : 'Y-m-d H:i');
        $dateTo = $end->format($event->allDay ? 'Y-m-d 23:59' : 'Y-m-d H:i');
        if ($dateTo < $dateFrom) {
            throw new InvalidArgumentException('The event ends before it starts in calendar time.');
        }

        return array_filter([
            'accesstoken' => $token,
            'title' => $event->title,
            'datefrom' => $dateFrom,
            'dateto' => $dateTo,
            'exthomepage' => $event->externalHomepage === null ? null : (int) $event->externalHomepage,
            'location' => $event->location,
            'comment' => $event->comment,
            'appointmenturl' => $event->url,
        ], static fn (mixed $value): bool => $value !== null);
    }

    private static function writtenAppointmentId(#[SensitiveParameter] stdClass|array|null $response, string $operation): int
    {
        return self::responseAppointmentId($response->apoid ?? $response->appointment->apoid ?? null, $operation);
    }

    private static function responseAppointmentId(#[SensitiveParameter] mixed $value, string $operation): int
    {
        $id = is_int($value) || is_string($value) ? filter_var($value, FILTER_VALIDATE_INT) : false;
        if ($id === false || $id < 1) {
            throw new ApiException(Failure::MalformedResponse, $operation);
        }

        return $id;
    }

    private static function appointmentId(int $id): int
    {
        if ($id < 1) {
            throw new InvalidArgumentException('An appointment ID must be positive.');
        }

        return $id;
    }

    /** @return list<stdClass> */
    private static function calendarRows(#[SensitiveParameter] stdClass|array|null $response, string $operation): array
    {
        // Calendar uses a successful status-only object for an empty result.
        if ($response instanceof stdClass && array_keys((array) $response) === ['httpstatuscode']) {
            return [];
        }

        return Transport::listRows($response, $operation);
    }

    /** @return list<CalendarEvent> */
    private static function feedEvents(
        #[SensitiveParameter] stdClass|array|null $response,
        DateTimeZone $timezone,
        string $operation,
        string $commentField,
    ): array {
        $events = [];
        foreach (self::calendarRows($response, $operation) as $row) {
            $events[] = self::eventFromResponse($row, $timezone, $operation, $commentField);
        }

        return $events;
    }

    private static function eventFromResponse(
        #[SensitiveParameter] stdClass $row,
        DateTimeZone $timezone,
        string $operation,
        ?string $feedCommentField = null,
    ): CalendarEvent {
        $start = self::parseDateTime($row->datefrom ?? null, $timezone);
        $end = self::parseDateTime($row->dateto ?? null, $timezone);
        $title = $row->title ?? null;
        $location = $row->location ?? null;
        $comment = $row->{$feedCommentField ?? 'comment'} ?? null;
        $url = $row->appointmenturl ?? null;
        $external = $row->exthomepage ?? null;
        $wholeDay = $feedCommentField === null ? null : ($row->wholeday ?? null);
        $dateRange = $feedCommentField === null ? null : ($row->daterange ?? null);
        $duration = $feedCommentField === null ? null : ($row->duration ?? null);

        if ($start === null || $end === null || $end < $start || !is_string($title) || trim($title) === ''
            || ($location !== null && !is_string($location)) || ($comment !== null && !is_string($comment))
            || ($url !== null && !is_string($url)) || !in_array($external, [null, 0, '0', 1, '1'], true)
            || !in_array($wholeDay, [null, 0, '0', 1, '1'], true)
            || ($dateRange !== null && !is_string($dateRange)) || ($duration !== null && !is_string($duration))
        ) {
            throw new ApiException(Failure::MalformedResponse, $operation);
        }

        $allDay = match (true) {
            $wholeDay !== null => (bool) $wholeDay,
            // The personal calendar sends whole-day entries as dates without a time.
            strlen($row->datefrom) === 10 && strlen($row->dateto) === 10 => true,
            // shortcut: feeds without an all-day flag use the 00:00–23:59 convention.
            default => $start->format('H:i:s') === '00:00:00' && $end->format('H:i') === '23:59',
        };
        if ($allDay) {
            $start = $start->setTime(0, 0);
            $end = $end->setTime(0, 0);
        }

        return new CalendarEvent(
            $title, $start, $end == $start ? null : $end, $allDay,
            $location, $comment, $external === null ? null : (bool) $external, $url, $dateRange, $duration,
        );
    }

    private static function parseDateTime(#[SensitiveParameter] mixed $value, DateTimeZone $timezone): ?DateTimeImmutable
    {
        if (!is_string($value) || str_contains($value, "\0")) {
            return null;
        }

        // Validate in UTC: a local time skipped by daylight saving time does not round-trip.
        $format = match (strlen($value)) {
            10 => 'Y-m-d',
            16 => 'Y-m-d H:i',
            default => 'Y-m-d H:i:s',
        };
        $utc = DateTimeImmutable::createFromFormat('!' . $format, $value, new DateTimeZone('UTC'));
        if ($utc === false || $utc->format($format) !== $value) {
            return null;
        }

        return DateTimeImmutable::createFromFormat('!' . $format, $value, $timezone);
    }
}
