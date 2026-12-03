# Changelog

## 0.3.3 (2026-12-03)

- Fix `Client::calendar()->listPersonalEvents()` failing with `Failure::MalformedResponse` for whole-day entries, which the service sends as dates without a time. They are now all-day events.
- Fix text from the service containing HTML entities such as `&#34;` instead of `"` and `&#47;` instead of `/`. Accessors and `fields()` now return the decoded text.
- Add `Failure::Forbidden` for a request the service refuses although the session is valid, for example `Client::members()->list()` for a member whose rights do not cover the member list. Such replies used to throw `Failure::Authentication`, so callers treated a valid session as expired. **Breaking:** a `match` over `Failure` without a default arm must handle the new case.

## 0.3.2 (2026-12-03)

- Fix `var_dump()` and `print_r()` of a `Client` showing the username, password, REST app key, and session token. They now show only the club ID and whether a session is open.
- Change redirect responses to fail with `Failure::Unavailable` instead of `Failure::Rejected`. A redirect points away from the API, for example to a maintenance page, so retrying later can succeed.

## 0.3.1 (2026-11-27)

- Fix sign-in for passwords with non-ASCII characters such as umlauts. The password is now hashed as Latin-1, like the service expects. Requires `ext-mbstring`.

## 0.3.0 (2026-11-27)

- Add `Client::members()->signedInMember()` to fetch the signed-in account's member record.
- Add public homepage and signed-in personal calendar reads.
- Add computed member methods such as `fullName()`, `ageOn()`, and `yearsOfMembershipOn()`.
- `roles()`, `sectors()`, `functions()`, and `educations()` drop blank entries. A member without entries now returns `[]` instead of `[""]`.
- Fix calendar lists failing on an appointment at a local time skipped by daylight saving time.

## 0.2.0 (2026-11-22)

- Add calendar appointment listing, creation, updates, and deletion through `Client::calendar()`.
- Replace `Client::listMembers()` with `$client->members()->list()`. Import `Scumi\Vereinsflieger\Members\Member`.

## 0.1.0 (2026-11-22)

- Add explicit login, logout, and member downloads for Vereinsflieger and FlightCenter plus.
- Expose member identity, status, custom properties, and the complete decoded member record.
- Classify authentication, service, and response failures so applications can preserve their previous import.
