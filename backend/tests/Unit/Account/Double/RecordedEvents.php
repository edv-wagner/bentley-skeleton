<?php

declare(strict_types=1);

namespace App\Tests\Unit\Account\Double;

use App\Audit\Application\AuditFacade;
use App\Audit\Application\RequestContext;
use App\Audit\Application\Service\RecordSecurityEventService;
use App\Audit\Application\Service\RequestContextProvider;
use App\Audit\Domain\SecurityEvent;
use App\Audit\Domain\SecurityEventRepository;
use App\Tests\Unit\Acl\Double\FixedClock;
use Symfony\Component\Uid\Uuid;

/**
 * A real audit facade over an in-memory log, so a unit test can read what a service recorded.
 *
 * The facade is final, so it cannot be doubled; what it is built from can.
 */
final class RecordedEvents
{
    /** @var list<SecurityEvent> */
    public array $all = [];

    public function facade(): AuditFacade
    {
        $log = new readonly class($this) implements SecurityEventRepository {
            public function __construct(private RecordedEvents $events)
            {
            }

            public function append(SecurityEvent $event): void
            {
                $this->events->all[] = $event;
            }

            public function findForActor(Uuid $actorId, int $limit = 50): array
            {
                return [];
            }

            public function findRecent(array $types = [], ?string $query = null, int $offset = 0, int $limit = 50): array
            {
                return [];
            }

            public function countRecent(array $types = [], ?string $query = null): int
            {
                return 0;
            }

            public function countAll(): int
            {
                return \count($this->events->all);
            }
        };

        $context = new class implements RequestContextProvider {
            public function current(): RequestContext
            {
                return RequestContext::none();
            }
        };

        return new AuditFacade(new RecordSecurityEventService($log, $context, new FixedClock()));
    }
}
