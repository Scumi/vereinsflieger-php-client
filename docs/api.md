# API reference

## `Client`

### Setup

`new Client($username, $password, $appKey)` uses Vereinsflieger by default. Pass `cid:` to select a club or `host: ApiHost::FlightCenterPlus` to use FlightCenter plus. The optional `handler:` accepts a custom Guzzle handler, such as a mock for tests.

### Session lifecycle

Call `login()` before making requests. Reuse the same client for all requests in the session, then call `logout()` in `finally`.

```php
$client->login();
try {
    $members = $client->members()->list();
} finally {
    $client->logout();
}
```

### `login()`

Opens a session and returns `void`. Pass a current code with `login(twoFactorCode: $code)` if the account uses two-factor authentication. If a session is already open, the call returns without sending a request. Sign-in failures throw `ApiException`.

### `logout()`

Clears the local session and attempts sign-out. Returns `true` if sign-out was confirmed or there was no open session. Returns `false` if the service did not confirm sign-out.

## Members

### `list()`

`$client->members()->list()` returns a `list<Scumi\Vereinsflieger\Members\Member>`. An explicit empty list returns `[]`. Calling this method before `login()` or after `logout()` throws `LogicException`.

#### Member fields

Nullable accessors return `null` when the field is missing. Empty strings and empty lists are preserved. Dates use the text supplied by the API.

| Accessor | Type | Key in `fields()` | Meaning |
| --- | --- | --- | --- |
| `uid()` | `int` | `uid` | Internal member ID. |
| `memberNumber()` | `?string` | `memberid` | Club member number, with any leading zeros preserved. |
| `firstName()` | `?string` | `firstname` | First name. |
| `lastName()` | `?string` | `lastname` | Last name. |
| `status()` | `?string` | `memberstatus` | Membership status, such as `aktiv`. |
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

##### Other documented keys in `fields()`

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

#### Errors

If the download or validation fails, `list()` throws `ApiException`. Keep the previous import. A status-only response is treated as malformed.

| Exception field | Type | Meaning |
| --- | --- | --- |
| `failure` | `Failure` | `Authentication`, `Unavailable`, `Rejected`, or `MalformedResponse`. |
| `operation` | `string` | The failed step, such as `sign-in` or `member-list`. |
| `status` | `?int` | Service status code, if available. |
| `twoFactorRequired` | `bool` | Whether the service indicated that a two-factor code is required. |
