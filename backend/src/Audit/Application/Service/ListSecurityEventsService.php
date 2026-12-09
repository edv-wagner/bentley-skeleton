<?php

declare(strict_types=1);

namespace App\Audit\Application\Service;

use App\Account\Application\AccountFacade;
use App\Audit\Domain\SecurityEvent;
use App\Audit\Domain\SecurityEventRepository;
use App\Shared\Domain\SecurityEventType;
use DateTimeInterface;
use Symfony\Component\Uid\Uuid;

/**
 * @responsibility Lists the recorded security events matching a filter.
 *
 * Deliberately not ACL-filtered. A SecurityEvent is not an ACL resource — per-object
 * permissions on an append-only log would mean an audit trail that shows different histories to
 * different auditors, which is the opposite of what an audit trail is for. `audit.read` is a
 * class-level question and the whole answer.
 */
final readonly class ListSecurityEventsService
{
    public function __construct(
        private SecurityEventRepository $events,
        private AccountFacade $accounts,
    ) {
    }

    /**
     * @param list<SecurityEventType> $types
     *
     * @return array{items: list<array{id: string, type: string, occurredAt: string, actorId: string|null, actorUsername: string|null, ipAddress: string|null, requestId: string|null, highSeverity: bool}>, total: int}
     */
    public function __invoke(array $types, ?string $query, int $offset, int $limit): array
    {
        $events = $this->events->findRecent($types, $query, $offset, $limit);
        $usernames = $this->usernamesFor($events);

        $items = array_map(static fn (SecurityEvent $event): array => [
            'id' => $event->id()->toRfc4122(),
            'type' => $event->type()->value,
            'occurredAt' => $event->occurredAt()->format(DateTimeInterface::ATOM),
            'actorId' => $event->actorId()?->toRfc4122(),
            'actorUsername' => $usernames[$event->actorId()?->toRfc4122() ?? ''] ?? null,
            'ipAddress' => $event->ipAddress(),
            'requestId' => $event->requestId(),
            'highSeverity' => $event->type()->isHighSeverity(),
        ], $events);

        // countRecent, not countAll: a total computed without the type filter would page the
        // caller through positions that do not exist in the filtered result.
        return ['items' => $items, 'total' => $this->events->countRecent($types, $query)];
    }

    /**
     * Actor id → username for one page of events, resolved once per DISTINCT id.
     *
     * A raw UUID answers "was it always the same person?" and nothing else; the operator
     * reading this log wants a name. Null survives on purpose — an event about a user erased
     * under GDPR keeps its actor id but has no account left to name (see {@see SecurityEvent}).
     *
     * Built as a local map rather than memoised on the service, because a service is
     * `final readonly` (INV-09) and holds no state between calls. A page is usually a handful
     * of people doing many things, so this is a few lookups rather than one per row.
     *
     * @param list<SecurityEvent> $events
     *
     * @return array<string, string|null>
     */
    private function usernamesFor(array $events): array
    {
        $usernames = [];

        foreach ($events as $event) {
            $actorId = $event->actorId();
            if (!$actorId instanceof Uuid) {
                continue;
            }

            $usernames[$actorId->toRfc4122()] ??= $this->accounts->usernameOf($actorId);
        }

        return $usernames;
    }
}
