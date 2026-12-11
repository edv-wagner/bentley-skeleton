# 0051. The address limit on sign-in counts only failed attempts

- **Status:** accepted
- **Date:** 2026-12-10
- **Deciders:** Sebastian Wagner

Amends ADR-0050, item 3: `login_ip` no longer counts every request. The other two login limits,
and everything else in ADR-0050, stand.

## Context

ADR-0050 added `login_ip`, a fixed window of 30 requests per 15 minutes per client address, to bound
one host spraying a few passwords over many usernames. It was applied like every other limit: each
request to the login endpoint consumed a token, a correct sign-in included.

ADR-0024 names warehouse, kiosk and shop-floor terminals as a target. At the start of a shift more
than 30 people can sign in behind one NAT address within 15 minutes, and everyone after the 30th was
answered with a 429 for the rest of the window. The limit made the product unusable for the people it
was written for, and it did so on an ordinary morning with no attacker anywhere.

What the limit is for is spraying, and spraying is made of failures. A guess that is right is a
sign-in. Counting the successes bought no protection: an address that signs in correctly 30 times has
not guessed anything.

## Decision

**`login_ip` spends a token only when a sign-in from the address fails.** The window, the limit (30)
and the key (the address) are unchanged. `#[RateLimit]` gains `onlyFailures`, and `LoginController`
sets it on `login_ip` alone.

How it works, all in the Api layer (`RateLimitSubscriber`):

- **Before the controller**, the limit is looked at without being spent (`consume(0)`). If no token is
  left, the request is refused with the usual 429 problem+json and `Retry-After` (ADR-0030), before
  the password is checked, the same as every other refusal.
- **After the controller**, if the response is **401 Unauthorized**, one token is consumed. Any other
  answer consumes nothing.

**Which refusals count.** The API answers 401 for exactly one thing on this endpoint: credentials
that do not check out (`AccountException::invalidCredentials()`, the same for an unknown username and
a wrong password). That is what counts. These do not:

- A success, and a correct password that stops at the second-factor challenge: 200.
- A refusal because the account or the source is locked: 422. No password is checked when a lock
  refuses, so nothing was guessed. Counting it would make everybody behind an address pay for one
  person who keeps retrying a locked account, and gives the address bucket nothing to bound: guessing
  under a lock is bounded by the lock itself and by the `login` bucket (5 per address and username).
- A correct password on an account that may not sign in (suspended, disabled): 403. The password was
  right.
- A request that fails validation (422) or is refused by another limit (429): the controller, or the
  password, was never reached.

The consequence of keying on the status is that the rule has no list of exceptions to keep in step with
the services: a new way to fail a sign-in is counted if it is answered 401, and not otherwise.
`CredentialGuessingLimitsTest::testOnlyInvalidCredentialsAreAnsweredWithTheStatusThatCounts` pins the
mapping from the exception listener, so changing what a lock or a suspended account is answered with
is a test failure and not a silent change to the limit.

**A success neither spends nor restores the budget.** The 30 failures of a window are spent whatever
else happens in it, and a success does not reset the count. An attacker who holds one valid account
(a colleague, a trial, a leaked low-privilege password) could otherwise sign in to it between rounds
and spray without end. A colleague who signs in correctly after the 30th failure in a window is
refused, like the attacker, until the window ends. That is the cost of counting by address, as it
was in ADR-0050.

## Consequences

### Positive

- A shift starting behind one address signs in however many people there are. Only failures spend the
  address's 30.
- Spraying from one host is bounded exactly as before: 30 wrong guesses per 15 minutes, 120 an hour.
  The 31st request is refused before the password is looked at, correct or not.
- `login` (address and username) and `login_account` (username) are untouched and still count every
  request.
- Nothing below the Api layer changed: no HTTP class in a service, no logic in the controller (INV-07).
  The rule that a limit counts only failures is an attribute argument, readable on the controller
  next to the policy, and usable by any other credential endpoint.

### Negative

- **The check and the charge are two steps, so the limit is soft by the number of requests in flight.**
  Requests that arrive together all pass the check and each pay afterwards. The overshoot is bounded
  by how many requests the server handles at once (each one also spends its argon2id verification) and
  closes by itself at the next window. The other limits, and the failure lock in the database, are
  atomic and unaffected, so the failures that count most are still bounded one at a time: an account is
  locked per source after five failures however the requests are timed.
- **Headers on a failed sign-in** show the budget after the charge, but the `X-RateLimit-*` of a
  successful one shows the address bucket as it was before. The value is a view of the budget and not a
  promise.
- **A burst of failures by one person refuses a whole shift.** Thirty mistyped passwords behind one
  address in 15 minutes lock everyone on it out until the window ends. Spread over a shift that is
  hard to do by accident, and it is what the limit is.
- **The limit now depends on the status code of the response.** A change that made some other failure
  answer 401 on the login endpoint would spend the budget, and one that stopped answering 401 for
  invalid credentials would stop the limit. The test above holds the second; the first is a visible
  change to the endpoint's contract.

## Alternatives rejected and why

- **Raise the limit instead** (for example to 300). Any number still has a shift larger than it, and
  the bigger it is the less it bounds. It leaves the defect, that a limit on guessing counts the
  people who do not guess, and moves its threshold.
- **Count every request, but reset on a success.** A shift would not hit it, but an attacker with one
  valid account would reset the count between rounds of spraying. See the decision above.
- **Consume up front and give the token back on success.** Symfony's limiters have no refund. Emulating
  one means writing a second limiter, with its own storage, atomicity and `Retry-After`, to replace a
  tested one.
- **Spend the token in the exception listener or the service, on `invalidCredentials`.** The service
  cannot reach an HTTP rate limiter without a port, which is a new interface with one implementer in
  a layer that must not know of HTTP (ADR-0050 rejected the same shape for the lock). The listener maps
  every domain exception, so the limit would depend on knowing which of them mean a guess; the status
  already says so.
- **Count the lock refusals as well.** They are not guesses, see above, and they would let one person
  retrying a locked account spend the address's budget for everyone behind it.
- **Drop `login_ip`.** `login` is keyed on address and username, so a new username is a new bucket
  and one host could spray the whole user list. This limit is the only thing that sees across usernames
  from one address.

## Reversal cost

**Cheap.** Remove `onlyFailures: true` from the `login_ip` attribute and every request counts again,
as in ADR-0050; no data changes, and the counters in Redis expire within 15 minutes. The attribute
argument and the subscriber's two methods can stay unused or be deleted.

## Implemented by

- `backend/src/Api/Attribute/RateLimit.php` (`onlyFailures`),
  `backend/src/Api/Listener/RateLimitSubscriber.php` (the look before, the charge after),
  `backend/src/Api/Account/LoginController.php` (`login_ip` declared with `onlyFailures: true`)
- `backend/config/packages/rate_limiter.yaml` (`login_ip`, comment)
- Tests: `backend/tests/Functional/Account/CredentialGuessingLimitsTest.php`
