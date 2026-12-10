<?php

declare(strict_types=1);

namespace App\Shared\Application;

use App\Shared\Domain\DomainProblem;
use Doctrine\ORM\EntityManagerInterface;
use Throwable;

/**
 * Runs a unit of work in one database transaction, and keeps the entity manager usable when the
 * work is refused.
 *
 * Doctrine's own `wrapInTransaction()` closes the entity manager on ANY exception, which is right
 * for a fault and wrong for a refusal: a domain exception is an answer ("that code is not
 * valid", "that would leave no administrator"), the request carries on to render it, and a closed
 * manager would fail whatever writes after it (an audit event, the next test's query). A refusal
 * therefore rolls the transaction back and leaves the manager open; anything else is a fault and
 * closes it, as Doctrine does.
 *
 * Nested use is fine: an inner call is a savepoint, and its refusal rolls back to it.
 *
 * Whatever must survive a refusal (the audit event of a failed attempt, a revoked token family)
 * cannot be written inside the work and then refused from within it: that is rolled back with
 * everything else. Return the refusal out of the work and throw it after (ADR-0049).
 */
final class Atomically
{
    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public static function run(EntityManagerInterface $em, callable $work): mixed
    {
        $connection = $em->getConnection();
        $connection->beginTransaction();

        try {
            $result = $work();
            $em->flush();
            $connection->commit();

            return $result;
        } catch (DomainProblem $refusal) {
            $connection->rollBack();

            throw $refusal;
        } catch (Throwable $fault) {
            $em->close();
            $connection->rollBack();

            throw $fault;
        }
    }
}
