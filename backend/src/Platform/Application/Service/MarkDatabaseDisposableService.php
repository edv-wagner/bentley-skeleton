<?php

declare(strict_types=1);

namespace App\Platform\Application\Service;

use App\Platform\Application\DisposableDatabaseMarker;

/**
 * @responsibility Records that the data in this database may be destroyed.
 */
final readonly class MarkDatabaseDisposableService
{
    public function __construct(
        private DisposableDatabaseMarker $marker,
    ) {
    }

    /**
     * Idempotent: marking an already-marked database refreshes the note rather than failing.
     * Running it twice is what a developer re-creating a local stack does, and that is not a
     * mistake worth an error.
     */
    public function __invoke(string $note): void
    {
        $this->marker->mark($note);
    }
}
