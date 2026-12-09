<?php

declare(strict_types=1);

namespace App\Tests\Functional\Account;

use App\Account\Domain\User;
use App\Acl\Domain\AclEffect;
use App\Acl\Domain\PermissionCatalog;
use App\Tests\Functional\ApiTestCase;

/**
 * GET /api/v1/admin/users.
 *
 * The interesting test here is not that the list works — it is that the list agrees with a
 * single-item permission check on every row. A collection endpoint that filters in PHP after
 * the query passes a naive happy-path test and still leaks, or hides, rows.
 */
final class ListUsersControllerTest extends ApiTestCase
{
    private const string ADMIN_ROLE = 'ROLE_TEST_USER_ADMIN';

    public function testItRejectsAnAnonymousCaller(): void
    {
        $this->json('GET', '/api/v1/admin/users');

        self::assertResponseStatusCodeSame(401);
    }

    /**
     * A signed-in caller holding only the baseline role. `account.*` does not imply `user.*`
     * — reading your own profile is not reading everyone's.
     */
    public function testItRejectsACallerWithoutThePermission(): void
    {
        $this->logIn($this->createUser('nobody'));

        $this->json('GET', '/api/v1/admin/users');

        self::assertResponseStatusCodeSame(403);
        self::assertSame('application/problem+json', $this->client->getResponse()->headers->get('Content-Type'));
    }

    public function testItReturnsThePageAndItsEnvelopeForAPermittedCaller(): void
    {
        $caller = $this->permittedCaller();
        $this->logIn($caller);

        $this->json('GET', '/api/v1/admin/users?perPage=100');

        self::assertResponseIsSuccessful();
        $body = $this->pageJson();

        self::assertSame(1, $body['page']);
        self::assertSame(100, $body['perPage']);
        self::assertNotEmpty($body['items']);

        $row = $body['items'][0];
        self::assertSame(
            ['id', 'username', 'status', 'lockedUntil', 'createdAt'],
            array_keys($row),
        );

        // INV-05: the entity is not the contract. These two must never appear, whatever gets
        // added to the User entity later.
        self::assertArrayNotHasKey('passwordHash', $row);
        self::assertArrayNotHasKey('totpSecretEncrypted', $row);
    }

    /**
     * The test this endpoint exists to survive.
     *
     * An explicit object-level DENY must remove the row from the list, not merely from a
     * single-item check — and the total must agree, or the pager promises rows it cannot show.
     */
    public function testAnObjectLevelDenyRemovesThatUserFromTheList(): void
    {
        $caller = $this->permittedCaller();
        $hidden = $this->createUser('hidden');

        $this->logIn($caller);
        $this->json('GET', '/api/v1/admin/users?perPage=100');
        $before = $this->pageJson();
        self::assertContains($hidden->username(), $this->column($before['items'], 'username'));

        $this->grantOnObject($caller, User::class, $hidden->id(), PermissionCatalog::USER_READ, AclEffect::Deny);

        $this->logOut();
        $this->logIn($caller);
        $this->json('GET', '/api/v1/admin/users?perPage=100');
        $after = $this->pageJson();

        self::assertNotContains($hidden->username(), $this->column($after['items'], 'username'));
        self::assertSame(
            $before['total'] - 1,
            $after['total'],
            'The total must be computed over the same predicate as the rows, or the pager lies.',
        );
    }

    public function testItSearchesByUsername(): void
    {
        $caller = $this->permittedCaller();
        $needle = $this->createUser('findme');

        $this->logIn($caller);
        $this->json('GET', '/api/v1/admin/users?q='.urlencode($needle->username()));

        self::assertResponseIsSuccessful();
        self::assertSame([$needle->username()], $this->column($this->pageJson()['items'], 'username'));
    }

    /**
     * What the caller typed is a term, not a LIKE pattern: `_` matches only an underscore, and
     * whitespace pasted around the name is dropped.
     */
    public function testTheSearchTermIsTakenLiterallyAndTrimmed(): void
    {
        $caller = $this->permittedCaller();
        $needle = $this->createUser('literal');

        $this->logIn($caller);
        // `literal_` would match every `literal-<suffix>` if `_` were a wildcard; no username
        // holds an underscore right after the label, so a literal match finds nobody.
        $this->json('GET', '/api/v1/admin/users?q='.urlencode('literal_'));
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->column($this->pageJson()['items'], 'username'));

        $this->json('GET', '/api/v1/admin/users?q='.urlencode('  '.strtoupper($needle->username())."\n"));
        self::assertResponseIsSuccessful();
        self::assertSame([$needle->username()], $this->column($this->pageJson()['items'], 'username'));
    }

    /**
     * The whole point of searching by id: a fragment, not the full value.
     *
     * The tail is used deliberately. UUIDv7 ids are time-ordered, so accounts created in the
     * same moment share their leading characters — a search that only matched a prefix would
     * return every one of them and look like it worked.
     */
    public function testItSearchesByAFragmentOfTheId(): void
    {
        $caller = $this->permittedCaller();
        $needle = $this->createUser('id-search-target');
        $this->createUser('id-search-other');

        $this->logIn($caller);
        $fragment = substr($needle->id()->toRfc4122(), -12);
        $this->json('GET', '/api/v1/admin/users?q='.urlencode($fragment));

        self::assertResponseIsSuccessful();
        self::assertSame([$needle->username()], $this->column($this->pageJson()['items'], 'username'));
    }

    public function testItSearchesByTheWholeId(): void
    {
        $caller = $this->permittedCaller();
        $needle = $this->createUser('whole-id-target');

        $this->logIn($caller);
        $this->json('GET', '/api/v1/admin/users?q='.urlencode($needle->id()->toRfc4122()));

        self::assertResponseIsSuccessful();
        self::assertSame([$needle->username()], $this->column($this->pageJson()['items'], 'username'));
    }

    /** PostgreSQL renders a uuid in lowercase; an id pasted from elsewhere may not be. */
    public function testItSearchesByAnUppercasedId(): void
    {
        $caller = $this->permittedCaller();
        $needle = $this->createUser('upper-id-target');

        $this->logIn($caller);
        $this->json('GET', '/api/v1/admin/users?q='.urlencode(strtoupper($needle->id()->toRfc4122())));

        self::assertResponseIsSuccessful();
        self::assertSame([$needle->username()], $this->column($this->pageJson()['items'], 'username'));
    }

    /**
     * Searching must not become a way around the ACL.
     *
     * The id is the one search term a caller can hold for a record they were explicitly denied
     * — it is in their audit log — so this asserts the filter still wins over the match.
     */
    public function testSearchingByIdCannotSurfaceADeniedUser(): void
    {
        $caller = $this->permittedCaller();
        $hidden = $this->createUser('hidden-from-search');
        $this->grantOnObject($caller, User::class, $hidden->id(), PermissionCatalog::USER_READ, AclEffect::Deny);

        $this->logIn($caller);
        $this->json('GET', '/api/v1/admin/users?q='.urlencode($hidden->id()->toRfc4122()));

        self::assertResponseIsSuccessful();
        $body = $this->pageJson();

        self::assertSame([], $body['items']);
        self::assertSame(0, $body['total']);
    }

    public function testItRefusesAPageSizeAboveTheCap(): void
    {
        $this->logIn($this->permittedCaller());

        $this->json('GET', '/api/v1/admin/users?perPage=1000');

        self::assertResponseStatusCodeSame(422);
    }

    /** A caller holding `user.read` at class level, which is what a list endpoint requires. */
    private function permittedCaller(): User
    {
        $caller = $this->createUser('user-admin');
        $this->assignRole($caller, self::ADMIN_ROLE);
        $this->grantRolePermission(self::ADMIN_ROLE, PermissionCatalog::USER_READ);

        return $caller;
    }
}
