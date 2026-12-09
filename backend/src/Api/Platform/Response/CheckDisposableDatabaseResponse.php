<?php

declare(strict_types=1);

namespace App\Api\Platform\Response;

/**
 * Response view for GET /health/disposable.
 *
 * One boolean, and nothing about the database behind it — no name, no host, no counts. The
 * endpoint is unauthenticated, like the other two health routes, so everything it says is
 * said to the internet.
 */
final readonly class CheckDisposableDatabaseResponse
{
    public function __construct(
        public bool $disposable,
    ) {
    }

    /**
     * @param array{disposable: bool} $result
     */
    public static function from(array $result): self
    {
        return new self($result['disposable']);
    }
}
