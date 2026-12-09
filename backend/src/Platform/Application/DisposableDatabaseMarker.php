<?php

declare(strict_types=1);

namespace App\Platform\Application;

/**
 * The mark that says "the data in this database may be destroyed".
 *
 * A port, because the answer has to come from the database itself rather than from the
 * process asking. Every other candidate — `APP_ENV`, an environment variable, which compose
 * file was used — describes the *container*, and the accident this exists to prevent is a
 * development container whose `DATABASE_URL` points at a production database. In that
 * situation every container-level signal says "disposable" and the data still matters.
 *
 * So the mark travels with the data it permits destroying. A production database was never
 * marked, cannot be marked by accident (it takes `app:database:mark-disposable`, run
 * deliberately), and therefore refuses fixtures, a reset and the e2e suite no matter who asks
 * or how. Forgetting to mark a scratch database costs a clear error; the opposite mistake
 * would cost the data, so the two failures are deliberately not symmetric.
 */
interface DisposableDatabaseMarker
{
    /**
     * Is this database marked as disposable?
     *
     * Implementations answer false for anything they cannot establish — a missing table, an
     * unreadable row, a database that is not there. "We could not tell" must never read as
     * "go ahead".
     */
    public function isMarked(): bool;

    /** Mark this database as disposable, recording who said so and why. */
    public function mark(string $note): void;
}
