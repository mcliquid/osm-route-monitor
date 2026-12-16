<?php

declare(strict_types=1);

namespace App\Net;

use RuntimeException;

/**
 * Transport level failure (DNS, connect, TLS, timeout, oversized body). Maps to ErrorClass::NETWORK.
 */
final class NetworkException extends RuntimeException
{
}
