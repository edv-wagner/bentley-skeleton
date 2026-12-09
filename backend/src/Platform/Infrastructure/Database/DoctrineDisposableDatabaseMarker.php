<?php

declare(strict_types=1);

namespace App\Platform\Infrastructure\Database;

use App\Platform\Application\DisposableDatabaseMarker;
use App\Shared\Domain\Clock;
use Doctrine\DBAL\Connection;
use Throwable;

/**
 * The mark as a single row in `disposable_database`.
 *
 * A row rather than a table: migrations create the table everywhere, production included, so
 * the presence of the *table* proves nothing. The row is what a human wrote, and only a
 * scratch database ever has one.
 *
 * No entity and no repository interface in Domain, because there is no domain concept here —
 * this is a fact about the installation, not about the business. Raw DBAL also keeps the
 * check working when the ORM mapping cannot be built, which is one of the states an
 * unfinished database can be in.
 */
final readonly class DoctrineDisposableDatabaseMarker implements DisposableDatabaseMarker
{
    private const string TABLE = 'disposable_database';

    public function __construct(
        private Connection $connection,
        private Clock $clock,
    ) {
    }

    public function isMarked(): bool
    {
        try {
            $marked = $this->connection
                ->executeQuery(\sprintf('SELECT COUNT(*) FROM %s', self::TABLE))
                ->fetchOne();
        } catch (Throwable) {
            // No table, no database, no connection — all of them mean the same thing here:
            // nothing has told us these data may be destroyed. See the port's docblock for
            // why this direction is the safe one.
            return false;
        }

        return is_numeric($marked) && (int) $marked > 0;
    }

    public function mark(string $note): void
    {
        $this->connection->executeStatement(
            \sprintf(
                'INSERT INTO %s (id, marked_at, note) VALUES (1, :markedAt, :note)'
                .' ON CONFLICT (id) DO UPDATE SET marked_at = :markedAt, note = :note',
                self::TABLE,
            ),
            [
                'markedAt' => $this->clock->now()->format('Y-m-d H:i:s'),
                'note' => $note,
            ],
        );
    }
}
