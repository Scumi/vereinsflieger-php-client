<?php

declare(strict_types=1);

namespace Scumi\Vereinsflieger;

final class ApiException extends \RuntimeException
{
    public function __construct(
        public readonly Failure $failure,
        public readonly string $operation,
        public readonly ?int $status = null,
        public readonly bool $twoFactorRequired = false,
    ) {
        $message = "API operation {$operation} failed ({$failure->name})";

        parent::__construct($status === null ? $message : "{$message}, status {$status}");
    }
}
