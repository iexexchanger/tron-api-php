<?php

declare(strict_types=1);

/**
 * TronAPI 6.0
 *
 * Copyright (c) 2018-2026 iEXBase.
 *
 * @author  Shamsudin Serderov <steein.shamsudin@gmail.com>
 * @license https://github.com/iexexchanger/tron-api-php/blob/6.x/LICENSE MIT License
 * @link    https://github.com/iexexchanger/tron-api-php
 */

namespace IEXBase\TronAPI\Exception;

/**
 * Reports an HTTP response whose status code is outside the successful range.
 */
final class HttpException extends TronApiException
{
    /**
     * Creates an HTTP exception while retaining the status and response body.
     *
     * @param int    $statusCode HTTP response status code.
     * @param string $responseBody Unmodified response body for diagnostics.
     * @param int|null $retryAfterSeconds Minimum wait requested by the server, when available.
     */
    public function __construct(
        public readonly int $statusCode,
        public readonly string $responseBody,
        public readonly ?int $retryAfterSeconds = null,
    ) {
        parent::__construct(sprintf('TRON endpoint returned HTTP %d.', $statusCode), $statusCode);
    }
}
