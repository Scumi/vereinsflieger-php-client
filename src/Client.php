<?php

declare(strict_types=1);

namespace Scumi\Vereinsflieger;

use LogicException;
use Scumi\Vereinsflieger\Calendar\CalendarApi;
use Scumi\Vereinsflieger\Internal\Transport;
use Scumi\Vereinsflieger\Members\MembersApi;
use SensitiveParameter;

final class Client
{
    private readonly Transport $transport;
    private ?string $sessionToken = null;

    public function __construct(
        #[SensitiveParameter] private readonly string $username = '',
        #[SensitiveParameter] private readonly string $password = '',
        #[SensitiveParameter] private readonly string $appKey = '',
        private readonly ?int $cid = null,
        ApiHost $host = ApiHost::Vereinsflieger,
        ?callable $handler = null,
    ) {
        $this->transport = new Transport($handler, $host);
    }

    /** Keeps credentials and the session token out of var_dump() and print_r(). */
    public function __debugInfo(): array
    {
        return [
            'cid' => $this->cid,
            'loggedIn' => $this->sessionToken !== null,
        ];
    }

    public function login(#[SensitiveParameter] ?string $twoFactorCode = null): void
    {
        if ($this->sessionToken !== null) {
            return;
        }

        if ($this->username === '' || $this->password === '' || $this->appKey === '') {
            throw new LogicException('Supply a username, password, and REST app key before calling login().');
        }

        $token = $this->accessToken();
        try {
            $this->signIn($token, $twoFactorCode);
        } catch (ApiException $exception) {
            // After Authentication or Rejected the token never became a session, so there is nothing to sign out.
            if ($exception->failure === Failure::Unavailable || $exception->failure === Failure::MalformedResponse) {
                $this->signOut($token);
            }

            throw $exception;
        }

        $this->sessionToken = $token;
    }

    public function logout(): bool
    {
        $token = $this->sessionToken;
        $this->sessionToken = null;

        return $token === null || $this->signOut($token);
    }

    private function accessToken(): string
    {
        $response = $this->transport->request('access-token', 'GET', 'auth/accesstoken');
        $token = $response->accesstoken ?? null;
        if (!is_string($token) || trim($token) === '' || $token === '.' || $token === '..') {
            throw new ApiException(Failure::MalformedResponse, 'access-token');
        }

        return $token;
    }

    private function signIn(
        #[SensitiveParameter] string $token,
        #[SensitiveParameter] ?string $twoFactorCode,
    ): void {
        $form = [
            'accesstoken' => $token,
            'username' => $this->username,
            // The service expects md5 of the Latin-1 bytes; the spec only says md5. Characters outside Latin-1 become '?'.
            'password' => md5(mb_convert_encoding($this->password, 'ISO-8859-1', 'UTF-8')),
            'appkey' => $this->appKey,
        ];
        if ($this->cid !== null) {
            $form['cid'] = $this->cid;
        }
        if ($twoFactorCode !== null) {
            $form['auth_secret'] = $twoFactorCode;
        }

        $this->transport->acknowledge('sign-in', 'POST', 'auth/signin', $form);
    }

    private function signOut(#[SensitiveParameter] string $token): bool
    {
        try {
            $this->transport->acknowledge('sign-out', 'DELETE', 'auth/signout/' . rawurlencode($token));
        } catch (ApiException) {
            return false;
        }

        return true;
    }

    public function members(): MembersApi
    {
        return new MembersApi($this->transport, $this->requireSession(...));
    }

    public function calendar(): CalendarApi
    {
        return new CalendarApi($this->transport, $this->requireSession(...));
    }

    private function requireSession(string $method): string
    {
        if ($this->sessionToken === null) {
            throw new LogicException("Call login() before {$method}().");
        }

        return $this->sessionToken;
    }
}
