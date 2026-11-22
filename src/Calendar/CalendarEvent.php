<?php

declare(strict_types=1);

namespace Scumi\Vereinsflieger\Calendar;

use DateTimeImmutable;
use InvalidArgumentException;
use SensitiveParameter;

final readonly class CalendarEvent
{
    public function __construct(
        #[SensitiveParameter] public string $title,
        public DateTimeImmutable $startsAt,
        public ?DateTimeImmutable $endsAt = null,
        public bool $allDay = false,
        #[SensitiveParameter] public ?string $location = null,
        #[SensitiveParameter] public ?string $comment = null,
        public ?bool $externalHomepage = null,
        #[SensitiveParameter] public ?string $url = null,
        public ?string $dateRange = null,
        public ?string $duration = null,
    ) {
        if (trim($title) === '' || ($endsAt !== null && $endsAt < $startsAt)) {
            throw new InvalidArgumentException('An event needs a title and cannot end before it starts.');
        }
    }
}
