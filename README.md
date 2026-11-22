# Vereinsflieger & FlightCenter plus PHP Client

A framework-independent PHP client for the REST API shared by Vereinsflieger and FlightCenter plus. It works with Laravel, Symfony, and standalone PHP.

## Installation

Requires PHP 8.2 or later.

```sh
composer require scumi/vereinsflieger-php-client
```

## Setup

```php
use Scumi\Vereinsflieger\Client;

$client = new Client($username, $password, $appKey);
```

Use the account's username and original password. Listing the club's members requires **Mitgliederdaten bearbeiten** permission. Create a REST app key in the club settings under **Einstellungen → REST Interface**. The standard limit is **500 requests per day per app key**.

Use `cid:` for accounts in multiple clubs and `host: ApiHost::FlightCenterPlus` for FlightCenter plus.

## Client methods

- [`$client->login()`](docs/api.md#login) starts a session.
- [`$client->members()`](docs/api.md#members) gives access to member operations.
- [`$client->calendar()`](docs/api.md#calendar) gives access to calendar operations.
- [`$client->logout()`](docs/api.md#logout) ends the session.
