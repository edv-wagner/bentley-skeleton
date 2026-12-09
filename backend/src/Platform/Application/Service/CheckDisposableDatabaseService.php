<?php

declare(strict_types=1);

namespace App\Platform\Application\Service;

use App\Platform\Application\DisposableDatabaseMarker;

/**
 * @responsibility Reports whether this database is marked as disposable.
 */
final readonly class CheckDisposableDatabaseService
{
    public function __construct(
        private DisposableDatabaseMarker $marker,
    ) {
    }

    /**
     * @return array{disposable: bool}
     */
    public function __invoke(): array
    {
        return ['disposable' => $this->marker->isMarked()];
    }
}
