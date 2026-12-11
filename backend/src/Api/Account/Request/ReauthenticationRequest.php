<?php

declare(strict_types=1);

namespace App\Api\Account\Request;

use SensitiveParameter;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The body of the two requests that ask a signed-in user to prove who they are again: removing
 * the second factor (DELETE /api/v1/account/mfa) and erasing the account (DELETE /api/v1/me).
 *
 * The password is always needed. The code is the six digits of the authenticator app and is
 * needed when a second factor is enrolled; whether one is, is the service's to know, so it is
 * optional here and a missing one is refused there (ADR-0052).
 */
final readonly class ReauthenticationRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[SensitiveParameter]
        public string $password = '',
        #[Assert\Regex('/^[0-9]{6}$/')]
        public ?string $code = null,
    ) {
    }
}
