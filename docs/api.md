# API reference

## `Client`

### Setup

`new Client($username, $password, $appKey)` uses Vereinsflieger by default. Pass `cid:` to select a club or `host: ApiHost::FlightCenterPlus` to use FlightCenter plus. The optional `handler:` accepts a custom Guzzle handler, such as a mock for tests.

`new Client()` is enough for the public homepage calendar. Supply credentials to use `login()`.

The service HTML-encodes text in its replies. The client decodes it, so accessors and `fields()` return `"` instead of `&#34;`.

### Session lifecycle

Call `login()` before making authenticated requests. Reuse the same client for all requests in the session, then call `logout()` in `finally`.

```php
$client->login();
try {
    $members = $client->members()->list();
} finally {
    $client->logout();
}
```

### `login()`

Opens a session and returns `void`. Pass a current code with `login(twoFactorCode: $code)` if the account uses two-factor authentication. If a session is already open, the call returns without sending a request. Sign-in failures throw `ApiException`. If the service ends the session, later calls fail with `Failure::Authentication`. Call `logout()` and then `login()` to open a new session.

### `logout()`

Clears the local session and attempts sign-out. Returns `true` if sign-out was confirmed or there was no open session. Returns `false` if the service did not confirm sign-out.

## Errors

These rules apply to every operation.

- Calling an authenticated method before `login()` or after `logout()` throws `LogicException`.
- Invalid arguments throw `InvalidArgumentException` before a request is sent.
- Download failures, service errors, and malformed responses throw `ApiException`.

| `ApiException` field | Type | Meaning |
| --- | --- | --- |
| `failure` | `Failure` | `Authentication`, `Forbidden`, `Unavailable`, `Rejected`, or `MalformedResponse`. |
| `operation` | `string` | The failed step, such as `sign-in` or `member-list`. |
| `status` | `?int` | Service status code, if available. |
| `twoFactorRequired` | `bool` | Whether the service indicated that a two-factor code is required. |

`Failure::Forbidden` means the session is still valid, but the service refused this request: the record does not exist or was deleted, or the account's rights do not cover it, for example an account that may not read the member list. The service does not say which, and signing in again does not help. It sends status 401 for this too, so the library reads its exact error code `Forbidden` to tell it apart from an expired or invalid session.

## Members

Access member reads through `$client->members()`. All methods require an open session.

### `list()`

`list(): array` returns a `list<Scumi\Vereinsflieger\Members\Member>` with the full member records described in [Member fields](#member-fields). Calls `user/list`. An explicit empty list returns `[]`. A status-only response is treated as malformed. If the call throws `ApiException` during an import, keep the previous import.

### `signedInMember()`

`signedInMember(): Member` returns the member for the account that called `login()`. Calls `auth/getuser`. This endpoint returns only a short record, so only these accessors are filled: `uid()`, `memberNumber()` (if supplied), `firstName()`, `lastName()`, `email()`, `status()`, `roles()`, and `sectors()`. The others return `null`, and the computed fields work only with this data. For the full record, look up `uid()` in `list()`. `status()` reads the endpoint's `status` field, and `fields()` keeps that original key.

### Member fields

These are the fields of a `list()` record. `signedInMember()` fills only a subset of them. Nullable accessors return `null` when the field is missing. Empty strings are preserved. List accessors such as `roles()` drop blank entries, so a member without roles returns `[]`. Dates use the text supplied by the API.

| Accessor | Type | Key in `fields()` | Meaning |
| --- | --- | --- | --- |
| `uid()` | `int` | `uid` | Internal member ID. |
| `memberNumber()` | `?string` | `memberid` | Club member number, with any leading zeros preserved. |
| `firstName()` | `?string` | `firstname` | First name. |
| `lastName()` | `?string` | `lastname` | Last name. |
| `status()` | `?string` | `memberstatus` or `status` | Membership status, such as `aktiv`. |
| `title()` | `?string` | `title` | Title or honorific. |
| `nickname()` | `?string` | `nickname` | Nickname. |
| `email()` | `?string` | `email` | Email address. |
| `homePhone()` | `?string` | `homenumber` | Home phone number. |
| `mobilePhone()` | `?string` | `mobilenumber` | Personal mobile number. |
| `workPhone()` | `?string` | `phonenumber` | Work phone number. |
| `street()` | `?string` | `street` | Street address. |
| `postalCode()` | `?string` | `zipcode` | Postal code. |
| `town()` | `?string` | `town` | Town or city. |
| `country()` | `?string` | `country` | Country. |
| `birthDate()` | `?string` | `birthday` | Date of birth. |
| `memberBegin()` | `?string` | `memberbegin` | Date membership started. |
| `memberEnd()` | `?string` | `memberend` | Date membership ended. |
| `roles()` | `list<string>` or `null` | `roles` | Assigned roles. |
| `sectors()` | `list<string>` or `null` | `sector` | Assigned club sections. |
| `functions()` | `list<string>` or `null` | `functions` | Assigned club functions. |
| `educations()` | `list<string>` or `null` | `educations` | Unfinished training programs. |
| `customProperty($label)` | `mixed` | `propN` | Value of the first case-sensitive label match. Returns `null` for a missing label or a stored `null`. An empty string stays empty. |
| `customProperties()` | `array` | `propN` | Custom properties by index. Each entry has a `label` string and a `value`. An empty map is `[]`. |
| `fields()` | `array` | | Complete decoded member record. Nested JSON objects become PHP arrays. |

#### Computed fields

The date helpers use the dates stored on the member. Call them without a reference date to use today in PHP's default time zone, or pass a `DateTimeImmutable` to use its local calendar day. A malformed stored date throws `UnexpectedValueException`.

| Accessor | Type | Meaning |
| --- | --- | --- |
| `fullName(bool $reverse = false)` | `?string` | `First Last` by default or `Last, First` with `reverse: true`. Uses the available name if only one is present, and returns `null` if both are blank or missing. |
| `ageOn(?DateTimeImmutable $date = null)` | `?int` | Completed years since the member's birthday. Returns `null` for a missing birthday or a date before birth. In years without February 29, a leap-day birthday advances the age on March 1. |
| `yearsOfMembershipOn(?DateTimeImmutable $date = null)` | `?int` | Completed years from the recorded start to the reference date or the recorded end, whichever comes first. A missing or empty end means ongoing membership. Returns `null` for a missing start or a reference date before membership starts. An end before the start throws `UnexpectedValueException`. Uses the same leap-day rule as `ageOn()`. |
| `hasRole(string $role)` | `bool` | Whether a non-empty role name matches an assigned role exactly, including case. |
| `belongsToSector(string $sector)` | `bool` | Whether a non-empty sector name matches an assigned club section exactly, including case. |
| `hasFunction(string $function)` | `bool` | Whether a non-empty name matches an assigned club function exactly, including case. |
| `hasEducation(string $education)` | `bool` | Whether a non-empty name matches an unfinished training program exactly, including case. |
| `hasCustomProperty(string $label)` | `bool` | Whether a case-sensitive label exists, including when its value is `null`. |

#### Other documented keys in `fields()`

| Key | Meaning |
| --- | --- |
| `careof` | Extra address line. |
| `gender` | Gender code. |
| `birthplace` | Place of birth. |
| `phonenumber2` | Work mobile number. |
| `carlicenseplate` | Vehicle registration number. |
| `identification` | Identity document number. |
| `natoid` | NATO ID. |
| `policecert_validto` | Police clearance certificate expiry date. |
| `ice_contact1`, `ice_contact2` | Emergency contacts. |
| `lettertitle` | Salutation for letters. |
| `bankaccountname` | Bank account holder. |
| `directdebitauth` | Direct debit authorization. The API uses `1` for yes. |
| `iban` | International bank account number. |
| `bic` | Bank identifier code. |
| `mandate` | Direct debit mandate reference. |
| `mandatedate` | Direct debit mandate date. |
| `mailrecipient` | Bulk email recipient flag. |
| `accounts` | Ledger accounts. |
| `keymanagement` | Assigned keys. |
| `stateassociation` | Membership status with the regional association. |

The API can include other keys. For example, a custom property at `prop7` has `name` and `value` in `fields()`, and `label` and `value` at index `7` in `customProperties()`.

See sections 2 and 5.1 of the [REST specification](https://www.vereinsflieger.de/member/help/download.php?file=VereinsfliegerRestInterface.pdf).

## Calendar

Access calendar operations through `$client->calendar()`. Club and personal calendar methods require an open session. Create and update omit optional fields whose value is `null`. Set `externalHomepage: false` to explicitly hide an appointment from the external homepage.

### `listEvents()`

`listEvents(DateTimeImmutable $from, ?DateTimeImmutable $to = null)` returns `array<int, CalendarEvent>` keyed by appointment ID (`apoid`). The range uses calendar dates, with `9999-12-31` as the default end. Pass `$from` in the club's time zone. The client uses that zone for both the date range and returned timestamps. An empty list or an object containing only a successful calendar status returns `[]`.

| `CalendarEvent` field | Type | Meaning |
| --- | --- | --- |
| `title` | `string` | Appointment title. |
| `startsAt` | `DateTimeImmutable` | Start in the club's time zone. |
| `endsAt` | `?DateTimeImmutable` | End in the club's time zone. Equal start and end are represented by `null`. |
| `allDay` | `bool` | The API's all-day flag when supplied, otherwise inferred from midnight to 23:59. For all-day appointments, a separate end date is returned at midnight. |
| `location` | `?string` | Location. |
| `comment` | `?string` | Description. |
| `externalHomepage` | `?bool` | Whether the appointment is shown on the external homepage. `null` means unspecified. |
| `url` | `?string` | Appointment URL. |
| `dateRange` | `?string` | Display text for the date range from the public or personal calendar. |
| `duration` | `?string` | Display text for the duration from the public or personal calendar. |

### `listPublicEvents()`

`listPublicEvents(string $homepageAccessCode, DateTimeZone $timezone): array` returns a `list<CalendarEvent>` from the club's public homepage calendar. Get the code from **Administration → Homepageerweiterungen → Kalender**. This method works with `new Client()` and uses the supplied time zone for the returned dates.

### `listPersonalEvents()`

`listPersonalEvents(DateTimeZone $timezone): array` returns a `list<CalendarEvent>` for the signed-in user, using their personal calendar settings. The supplied time zone determines how returned dates are interpreted. The API's `description` is available as `$event->comment`. Entries the service sends as dates without a time, such as birthdays, are all-day events.

### `createEvent()`

`createEvent(CalendarEvent $event): int` creates an appointment and returns its ID. Build `CalendarEvent` with a title and a start in the club's time zone. Timed appointments require whole-minute start and end times. A missing end uses the start time. All-day appointments are sent from 00:00 to 23:59 across the selected dates. If creation fails before returning an ID, check the calendar before retrying. The service may have created the appointment already.

```php
use Scumi\Vereinsflieger\Calendar\CalendarEvent;

$id = $client->calendar()->createEvent(new CalendarEvent(
    title: 'Club evening',
    startsAt: new DateTimeImmutable('2026-12-05 19:00', new DateTimeZone('Europe/Berlin')),
));
```

### `updateEvent()`

`updateEvent(int $id, CalendarEvent $event): void` updates the appointment identified by `$id`. The response must identify the same appointment. The same date rules apply as for creation. Pass an empty string to clear a location, comment, or URL.

### `deleteEvent()`

`deleteEvent(int $id): void` deletes the appointment identified by `$id`.

See section 4 of the [REST specification](https://www.vereinsflieger.de/member/help/download.php?file=VereinsfliegerRestInterface.pdf).
