<?php

declare(strict_types=1);

namespace App\Tests\Functional\Platform\Double;

use App\Platform\Application\DisposableDatabaseMarker;

/** A marker that answers whatever the test needs, without touching a database. */
final class FakeDisposableDatabaseMarker implements DisposableDatabaseMarker
{
    public ?string $markedWith = null;

    public function __construct(private bool $marked)
    {
    }

    public function isMarked(): bool
    {
        return $this->marked;
    }

    public function mark(string $note): void
    {
        $this->marked = true;
        $this->markedWith = $note;
    }
}
