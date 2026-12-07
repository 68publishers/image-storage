<?php

declare(strict_types=1);

namespace SixtyEightPublishers\ImageStorage\Exception;

use Exception;
use Throwable;

final class ResponseException extends Exception implements ExceptionInterface
{
    /**
     * @param bool     $expected   an expected condition that should not be logged (an earlier failure of a variant repeated, a busy variant)
     * @param int|null $retryAfter seconds for the Retry-After header
     */
    public function __construct(
        string $message,
        int $code = 500,
        ?Throwable $previous = null,
        private readonly bool $expected = false,
        private readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public function getHttpCode(): int
    {
        return $this->getCode();
    }

    public function isExpected(): bool
    {
        return $this->expected;
    }

    public function getRetryAfter(): ?int
    {
        return $this->retryAfter;
    }
}
