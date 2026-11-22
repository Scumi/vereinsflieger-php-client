<?php

declare(strict_types=1);

namespace Scumi\Vereinsflieger;

use LogicException;
use Scumi\Vereinsflieger\Internal\Transport;
use SensitiveParameter;
use stdClass;

final class Client
{
    private readonly Transport $transport;
    private ?string $sessionToken = null;

    public function __construct(
        #[SensitiveParameter] private readonly string $username,
        #[SensitiveParameter] private readonly string $password,
        #[SensitiveParameter] private readonly string $appKey,
        private readonly ?int $cid = null,
        ApiHost $host = ApiHost::Vereinsflieger,
        ?callable $handler = null,
    ) {
        $this->transport = new Transport($handler, $host);
    }

    public function login(#[SensitiveParameter] ?string $twoFactorCode = null): void
    {
        if ($this->sessionToken !== null) {
            return;
        }

        $token = $this->accessToken();
        try {
            $this->signIn($token, $twoFactorCode);
        } catch (ApiException $exception) {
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
            'password' => md5($this->password),
            'appkey' => $this->appKey,
        ];
        if ($this->cid !== null) {
            $form['cid'] = $this->cid;
        }
        if ($twoFactorCode !== null) {
            $form['auth_secret'] = $twoFactorCode;
        }

        $this->acknowledge('sign-in', 'POST', 'auth/signin', $form);
    }

    private function signOut(#[SensitiveParameter] string $token): bool
    {
        try {
            $this->acknowledge('sign-out', 'DELETE', 'auth/signout/' . rawurlencode($token));
        } catch (ApiException) {
            return false;
        }

        return true;
    }

    private function acknowledge(
        string $operation,
        string $method,
        #[SensitiveParameter] string $path,
        #[SensitiveParameter] array $form = [],
    ): void {
        if (is_array($this->transport->request($operation, $method, $path, $form))) {
            throw new ApiException(Failure::MalformedResponse, $operation, 200);
        }
    }

    /** @return list<Member> */
    public function listMembers(): array
    {
        $response = $this->transport->request(
            'member-list',
            'POST',
            'user/list',
            ['accesstoken' => $this->requireSession(__FUNCTION__)],
        );

        $rows = (array) $response;
        unset($rows['httpstatuscode']);
        if (!array_is_list($rows)) {
            ksort($rows);
        }

        // A status-only object does not establish that the club has no members.
        if (!array_is_list($rows) || ($rows === [] && !is_array($response))) {
            throw new ApiException(Failure::MalformedResponse, 'member-list');
        }

        $members = [];
        foreach ($rows as $row) {
            if (!$row instanceof stdClass) {
                throw new ApiException(Failure::MalformedResponse, 'member-list');
            }

            $member = Member::fromResponse($row);
            $uid = $member->uid();
            if (isset($members[$uid])) {
                throw new ApiException(Failure::MalformedResponse, 'member-list');
            }

            $members[$uid] = $member;
        }

        return array_values($members);
    }

    private function requireSession(string $method): string
    {
        if ($this->sessionToken === null) {
            throw new LogicException("Call login() before {$method}().");
        }

        return $this->sessionToken;
    }
}
