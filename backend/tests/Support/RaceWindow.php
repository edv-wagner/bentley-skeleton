<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Doctrine\Common\EventManagerInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostLoadEventArgs;
use Doctrine\ORM\Events;

/**
 * Holds a concurrent request in the gap between a service's read and its write, on purpose.
 *
 * A race between two requests cannot be reproduced by timing, and a test that "usually" fails is
 * worse than none. What a race does, though, is simple: it changes a row after one request has
 * read it and before that request writes. That can be done deterministically. At a chosen point
 * in the service under test, this fires the competing request's effects as raw SQL on the same
 * connection, so the database changes while the service's identity map keeps the stale copy it
 * read. That is the state a second connection that committed in that gap leaves behind, and the
 * code under test finds out the same way a real loser does: by what its own UPDATE affects.
 *
 * Two anchors, because the code that fixes a race moves the point at which the service reads:
 *
 *  - {@see self::afterNextLoadOf()}: the first time an entity of a class is loaded.
 *  - {@see self::beforeStatement()}: the first time the service is about to execute SQL matching
 *    a pattern. Anchored on the write that records the decision, so it stays put when the read
 *    that precedes it changes shape.
 *
 * A window fires once. Tests must call {@see self::disarmAll()} in `tearDown`, so one that is
 * never reached cannot fire in the next test.
 */
final class RaceWindow
{
    /** @var list<self> */
    private static array $armed = [];

    private bool $fired = false;

    /**
     * @param class-string|null $entityClass
     * @param callable(): void  $competitor
     */
    private function __construct(
        private readonly ?string $entityClass,
        private readonly ?string $sqlPattern,
        private $competitor,
        private readonly ?EventManagerInterface $events = null,
    ) {
    }

    /**
     * @param class-string     $entityClass
     * @param callable(): void $competitor  what the other request commits in the gap
     */
    public static function afterNextLoadOf(EntityManagerInterface $em, string $entityClass, callable $competitor): self
    {
        $window = new self($entityClass, null, $competitor, $em->getEventManager());
        $em->getEventManager()->addEventListener(Events::postLoad, $window);
        self::$armed[] = $window;

        return $window;
    }

    /**
     * @param non-empty-string $sqlPattern a PCRE, matched against the statement text
     * @param callable(): void $competitor what the other request commits in the gap
     */
    public static function beforeStatement(string $sqlPattern, callable $competitor): self
    {
        $window = new self(null, $sqlPattern, $competitor);
        self::$armed[] = $window;

        return $window;
    }

    public static function disarmAll(): void
    {
        foreach (self::$armed as $window) {
            $window->disarm();
        }

        self::$armed = [];
    }

    /** Called by the DBAL middleware for every statement the connection is about to run. */
    public static function statementAbout(string $sql): void
    {
        foreach (self::$armed as $window) {
            if (!$window->fired && null !== $window->sqlPattern && 1 === preg_match($window->sqlPattern, $sql)) {
                $window->fire();
            }
        }
    }

    public function postLoad(PostLoadEventArgs $args): void
    {
        if ($this->fired || null === $this->entityClass || !$args->getObject() instanceof $this->entityClass) {
            return;
        }

        $this->fire();
    }

    public function fired(): bool
    {
        return $this->fired;
    }

    private function fire(): void
    {
        // First, so the competitor's own statements, which pass through the same middleware,
        // cannot trigger it again.
        $this->fired = true;
        $this->disarm();

        ($this->competitor)();
    }

    private function disarm(): void
    {
        $this->events?->removeEventListener(Events::postLoad, $this);
    }
}
