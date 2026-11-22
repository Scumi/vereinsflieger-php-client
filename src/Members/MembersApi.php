<?php

declare(strict_types=1);

namespace Scumi\Vereinsflieger\Members;

use Closure;
use Scumi\Vereinsflieger\ApiException;
use Scumi\Vereinsflieger\Failure;
use Scumi\Vereinsflieger\Internal\Transport;

final readonly class MembersApi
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

    /** @return list<Member> */
    public function list(): array
    {
        $response = $this->transport->request(
            'member-list',
            'POST',
            'user/list',
            ['accesstoken' => ($this->requireSession)('members()->list')],
        );

        $members = [];
        foreach (Transport::listRows($response, 'member-list') as $row) {
            $member = Member::fromResponse($row);
            $uid = $member->uid();
            if (isset($members[$uid])) {
                throw new ApiException(Failure::MalformedResponse, 'member-list');
            }

            $members[$uid] = $member;
        }

        return array_values($members);
    }
}
