<?php

declare(strict_types=1);

namespace App\Http;

enum LoginResult
{
    case Success;
    case InvalidCredentials;
    case Throttled;
}
