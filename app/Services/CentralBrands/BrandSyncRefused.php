<?php

namespace App\Services\CentralBrands;

use RuntimeException;

/**
 * A sync that must change nothing. The message is always a fixed line, never a reply body,
 * a URL or a token (spec 0022, AC-8).
 */
class BrandSyncRefused extends RuntimeException
{
    public function __construct(string $message, public readonly bool $isError = false, public readonly ?int $pauseSeconds = null)
    {
        parent::__construct($message);
    }
}
