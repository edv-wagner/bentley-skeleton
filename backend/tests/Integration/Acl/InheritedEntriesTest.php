<?php

declare(strict_types=1);

namespace App\Tests\Integration\Acl;

use App\Account\Domain\User;
use App\Acl\Application\PermissionResolver;
use App\Acl\Domain\AclEffect;
use App\Acl\Domain\AclEntry;
use App\Acl\Domain\AclSubjectType;
use App\Acl\Domain\AclTier;
use App\Acl\Domain\Permission;
use App\Acl\Domain\PermissionCatalog;
use App\Shared\Domain\Clock;
use App\Tests\Unit\Acl\Double\Folder;
use App\Tests\Unit\Acl\Double\Note;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * An entry on an ancestor is stored with the ancestor's own class, and must apply (F-8ad029a7a3).
 *
 * "A grant on the folder" is an entry for (Folder, folderId). The candidate query used to
 * require the child's resource class for every row, ancestors included, so an entry stored the
 * natural way was never returned: a deny on a folder was silently ignored and an allow on it
 * never inherited. These tests run the real query, because the in-memory double shares the
 * filter's shape and cannot see the difference.
 */
final class InheritedEntriesTest extends KernelTestCase
{
    private const string PERMISSION = PermissionCatalog::USER_READ;

    private EntityManagerInterface $em;
    private PermissionResolver $resolver;
    private Clock $clock;
    private Uuid $userId;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->em = $container->get(EntityManagerInterface::class);
        $this->resolver = $container->get(PermissionResolver::class);
        $this->clock = $container->get(Clock::class);

        $user = new User(\sprintf('inherit-%s@acl.test', bin2hex(random_bytes(6))), 'x', $this->clock->now());
        $this->em->persist($user);
        $this->em->flush();
        $this->userId = $user->id();
    }

    public function testADenyOnTheParentFolderBeatsAClassLevelAllowOnTheChild(): void
    {
        $folder = new Folder();
        $note = new Note($folder);
        $this->entry(Note::class, null, AclEffect::Allow);
        $this->entry(Folder::class, $folder->id(), AclEffect::Deny);

        $decision = $this->resolver->explain($this->userId, self::PERMISSION, $note);

        self::assertFalse($decision->granted, 'A deny on the folder must reach the notes inside it.');
        self::assertSame(AclTier::Inherited, $decision->tier);
    }

    public function testAnAllowOnTheParentFolderIsInheritedByTheChild(): void
    {
        $folder = new Folder();
        $note = new Note($folder);
        $this->entry(Folder::class, $folder->id(), AclEffect::Allow);

        $decision = $this->resolver->explain($this->userId, self::PERMISSION, $note);

        self::assertTrue($decision->granted);
        self::assertSame(AclTier::Inherited, $decision->tier);
    }

    public function testTheNearerAncestorWinsAcrossClasses(): void
    {
        $grandparent = new Folder();
        $parent = new Folder($grandparent);
        $note = new Note($parent);
        $this->entry(Note::class, null, AclEffect::Allow);
        $this->entry(Folder::class, $grandparent->id(), AclEffect::Allow);
        $this->entry(Folder::class, $parent->id(), AclEffect::Deny);

        self::assertFalse($this->resolver->isGranted($this->userId, self::PERMISSION, $note));
    }

    public function testAnEntryIsKeyedByTheClassOfTheObjectItSitsOn(): void
    {
        $folder = new Folder();
        $note = new Note($folder);
        // The folder's id under the *note's* class describes no object that exists. Ids are
        // unique, so this can only be a mistake, and it must not grant anything.
        $this->entry(Note::class, $folder->id(), AclEffect::Allow);

        self::assertFalse($this->resolver->isGranted($this->userId, self::PERMISSION, $note));
    }

    /**
     * @param class-string $resourceClass
     */
    private function entry(string $resourceClass, ?Uuid $resourceId, AclEffect $effect): void
    {
        $this->em->persist(new AclEntry(
            AclSubjectType::User,
            $this->userId,
            $resourceClass,
            $resourceId,
            $this->permission(),
            $effect,
            $this->clock->now(),
        ));
        $this->em->flush();
    }

    private function permission(): Permission
    {
        $permission = $this->em->getRepository(Permission::class)->findOneBy(['name' => self::PERMISSION]);

        if (!$permission instanceof Permission) {
            $permission = new Permission(self::PERMISSION, $this->clock->now());
            $this->em->persist($permission);
            $this->em->flush();
        }

        return $permission;
    }
}
