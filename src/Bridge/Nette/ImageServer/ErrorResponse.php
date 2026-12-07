<?php

declare(strict_types=1);

namespace SixtyEightPublishers\ImageStorage\Bridge\Nette\ImageServer;

use JsonException;
use Nette\Application\IResponse as ApplicationResponse;
use Nette\Http\IRequest;
use Nette\Http\IResponse;
use SixtyEightPublishers\ImageStorage\Exception\ResponseException;
use function json_encode;

final class ErrorResponse implements ApplicationResponse
{
    public function __construct(
        private readonly ResponseException $exception,
    ) {}

    public function getException(): ResponseException
    {
        return $this->exception;
    }

    /**
     * @throws JsonException
     */
    public function send(IRequest $httpRequest, IResponse $httpResponse): void
    {
        $httpResponse->setCode($this->exception->getHttpCode());
        $httpResponse->setHeader('Content-Type', 'application/json; charset=utf-8');
        $httpResponse->setHeader('X-Content-Type-Options', 'nosniff');

        if (null !== $this->exception->getRetryAfter()) {
            $httpResponse->setHeader('Retry-After', (string) $this->exception->getRetryAfter());
        }

        echo json_encode([
            'code' => $this->exception->getHttpCode(),
            'message' => $this->exception->getMessage(),
        ], JSON_THROW_ON_ERROR);
    }
}
