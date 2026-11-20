<?php

declare(strict_types=1);

namespace Scumi\Vereinsflieger;

enum ApiHost: string
{
    case Vereinsflieger = 'https://www.vereinsflieger.de';
    case FlightCenterPlus = 'https://www.flightcenterplus.de';
}
