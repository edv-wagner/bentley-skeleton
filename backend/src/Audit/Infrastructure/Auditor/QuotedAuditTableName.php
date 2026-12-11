<?php

declare(strict_types=1);

namespace App\Audit\Infrastructure\Auditor;

use DH\Auditor\Event\LifecycleEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Makes the history insert name a quoted table correctly.
 *
 * The auditor library builds the history table's name by appending the suffix to the entity's
 * table name as Doctrine reports it. For an entity whose table is a reserved word that name
 * carries its quotes (`"user"`), so the result is `"user"_audit`, and the insert is a syntax
 * error: every write to every audited `User` failed once the history was switched on
 * (ADR-0052's open point). Its own schema code gets this right (`"user_audit"`, which is the
 * table the migration created); only the insert path does not.
 *
 * This runs before the library's own listener persists the event and moves the suffix inside the
 * quotes, so the audit table is quoted as a whole. A name without quotes is left alone, so the
 * other audited entities are unaffected. The alternative, renaming the `user` table, would
 * touch every query and every foreign key in the application for a bug in a vendored library.
 */
#[AsEventListener(event: LifecycleEvent::class, priority: 100)]
final readonly class QuotedAuditTableName
{
    public function __invoke(LifecycleEvent $event): void
    {
        $payload = $event->getPayload();
        $table = $payload['table'] ?? null;

        if (!\is_string($table)) {
            return;
        }

        $fixed = self::quoteAsAWhole($table);

        if ($fixed !== $table) {
            $payload['table'] = $fixed;
            $event->setPayload($payload);
        }
    }

    /**
     * `public."user"_audit` becomes `public."user_audit"`; a name with no quoted part stays as it is.
     */
    public static function quoteAsAWhole(string $table): string
    {
        // An optional schema (possibly quoted) and prefix come first and stay as they are; the
        // quoted part is the entity's own table name, and what follows its closing quote is the
        // suffix the library appended.
        if (1 !== preg_match('/^(?<head>.*?)(?<q>["`])(?<name>[^"`.]+)\k<q>(?<suffix>[^"`.]+)$/', $table, $m)) {
            return $table;
        }

        return $m['head'].$m['q'].$m['name'].$m['suffix'].$m['q'];
    }
}
