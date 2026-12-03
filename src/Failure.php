<?php

declare(strict_types=1);

namespace Scumi\Vereinsflieger;

enum Failure
{
    case Authentication;
    /** The session is valid, but the service refused this request: the record does not exist, or the account lacks the rights. */
    case Forbidden;
    case Unavailable;
    case Rejected;
    case MalformedResponse;
}
