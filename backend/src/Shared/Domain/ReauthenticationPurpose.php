<?php

declare(strict_types=1);

namespace App\Shared\Domain;

/**
 * What a signed-in user is asked to prove who they are again for (ADR-0052).
 *
 * Recorded with a refused attempt, so the audit trail says which action someone with a session
 * tried to take and could not. Lives in Shared for the reason {@see SecurityEventType} does: it
 * appears in a facade's signature, which is a contract between contexts.
 */
enum ReauthenticationPurpose: string
{
    case DisableMfa = 'disable_mfa';
    case EraseAccount = 'erase_account';
}
