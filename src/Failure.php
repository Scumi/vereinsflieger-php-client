<?php

declare(strict_types=1);

namespace Scumi\Vereinsflieger;

enum Failure
{
    case Authentication;
    case Unavailable;
    case Rejected;
    case MalformedResponse;
}
