<?php

declare(strict_types=1);

namespace Tests\Console;

use Idno\Config\BootConfig;
use Idno\Console\ConvertFieldCommand;
use Idno\Core\Idno;
use Idno\Entities\User;
use Idno\Http\ControllerAddresses;
use Idno\Identity\RecordResolver;
use Idno\Kernel\PluginGate;
use Idno\Core\PageHandler;
use Idno\Legacy\LegacyIdentityAddresses;
use Idno\Legacy\LegacyRecordResolver;
use Idno\Legacy\LegacyRouteLookup;
use Idno\Storage\RecordStore;
use IdnoPlugins\Status\Status;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `idno:identifiers:convert-field`, run in the rig's site over a plugin's own field (`fav`, on the bundled Status class) that holds what plugins stored before
 * records were known by id: a member's published id, an address, a list, a map of them.
 */
final class ConvertFieldCommandTest extends TestCase
{
    private const CLASS_NAME = Status::class;

    /** @var list<\Idno\Common\Entity> */
    private array $made = [];

    /** @var list<string> hand-made records of the store, removed in tearDown */
    private array $rawIds = [];

    private User $ada;

    private User $bea;

    private Status $post;

    /** Makes two members and a post that is not a member. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->ada = $this->member('ada');
        $this->bea = $this->member('bea');
        $this->post = $this->note('A post that is not a member');
    }

    /** Deletes everything the test made, and clears each deleted member's reserved handle so that the shared site is left as it was. */
    protected function tearDown(): void
    {
        $members = [];
        foreach (array_reverse($this->made) as $entity) {
            if ($entity instanceof User) {
                $members[] = [(string) $entity->getID(), (string) $entity->handle];
            }
            $entity->delete();
        }
        foreach ($this->rawIds as $id) {
            $this->store()->delete('entities', $id);
        }
        // Deleting a member reserves their handle: the shared site is left as it was found, as IdnoTestCase leaves it
        foreach ($members as [$id, $handle]) {
            \Idno\Core\AccountRegistry::releaseHandle($handle);
            $this->assertFalse(\Idno\Core\AccountRegistry::isClosedId($id), 'no closed account is left behind');
            $this->assertFalse(\Idno\Entities\ReservedHandle::forKey(\Idno\Core\AccountRegistry::normaliseHandle($handle)), 'no reserved handle is left behind');
            $this->assertFalse(\Idno\Entities\ReservedHandle::hasDeletedAccount($id));
            $this->assertNull($this->store()->findById('entities', $id), 'the member is gone');
        }
        parent::tearDown();
    }

    /**
     * A record made by hand in the store (no entity, no events): a plugin's record as an earlier release stored it.
     *
     * @param array<string, mixed> $extra the fields of the record; the defaults (a public Status owned by Ada, created now) are used for any it leaves out
     * @return string the new record's id
     */
    private function raw(array $extra): string
    {
        $id = $this->store()->save('entities', $extra + ['entity_subtype' => self::CLASS_NAME, 'owner' => $this->ada->getID(), 'access' => 'PUBLIC', 'created' => time()]);
        $this->assertIsString($id);
        $this->rawIds[] = $id;

        return $id;
    }

    /** The command under test, reading and writing the given store (the site's own when none is given). */
    private function command(?RecordStore $store = null): ConvertFieldCommand
    {
        $store ??= $this->store();
        $resolver = $this->resolver();
        $connection = Idno::container()->get('database_connection');

        return new ConvertFieldCommand(static fn (): RecordStore => $store, static fn (): RecordResolver => $resolver, static fn () => $connection);
    }

    /** Make and save a member with a random handle starting with the name. */
    private function member(string $name): User
    {
        $handle = $name . bin2hex(random_bytes(4));
        $member = new User();
        $member->handle = $handle;
        $member->email = $handle . '@example.com';
        $member->setTitle($name);
        $member->setPassword('correct-horse-battery-9');
        $member->save(true);
        $this->made[] = $member;

        return $member;
    }

    /** Make and save a note owned by Ada, with the value as its `fav` field when one is given. */
    private function note(string $body, mixed $fav = null): Status
    {
        $note = new Status();
        $note->body = $body;
        $note->setOwner($this->ada);
        $note->setAccess('PUBLIC');
        if ($fav !== null) {
            $note->fav = $fav;
        }
        $note->save(true);
        $this->made[] = $note;

        return $note;
    }

    /** The site's address. */
    private function base(): string
    {
        return Idno::site()->config()->getURL();
    }

    /** The site's record store. */
    private function store(): RecordStore
    {
        return Idno::container()->get(RecordStore::class);
    }

    /** The resolver as the site has it, served before at https://old.example/ too. */
    private function resolver(): RecordResolver
    {
        $container = Idno::container();
        $plugins = $this->createStub(PluginGate::class);
        $plugins->method('isEnabled')->willReturn(true);

        return new LegacyRecordResolver(
            new LegacyIdentityAddresses(new BootConfig(['previous_addresses' => 'https://old.example/'], false)),
            new LegacyRouteLookup($container->get('router'), static fn (): PageHandler => Idno::site()->routes(), $plugins, new ControllerAddresses($container->get('router'), $plugins)),
            $container->get(RecordStore::class),
            $container->get('kernel'),
        );
    }

    /**
     * Run the command on a field of the Status records and collect what it did.
     *
     * @param array<string, mixed> $options the command's options, such as `--dry-run`, added to its class and field arguments
     * @param string               $field   the field to convert
     * @param RecordStore|null     $store   the store the command works on, or null for the site's own
     *
     * @return array{0: int, 1: string, 2: string} the exit code, what the command printed and what it printed as errors
     */
    private function convert(array $options = [], string $field = 'fav', ?RecordStore $store = null): array
    {
        $tester = new CommandTester($this->command($store));
        $exit = $tester->execute(['class' => self::CLASS_NAME, 'field' => $field] + $options, ['capture_stderr_separately' => true]);

        return [$exit, $tester->getDisplay(), $tester->getErrorOutput()];
    }

    /** The stored value of one field of an entity, read straight from the store (null when absent). */
    private function stored(\Idno\Common\Entity $entity, string $field = 'fav'): mixed
    {
        return $this->store()->findById('entities', $entity->getID())[$field] ?? null;
    }

    /** Catches: a plugin's own references to members left as URLs after the upgrade, with no way to fix them. */
    public function testAPluginsStoredPublicIdsBecomeIdsAndUnknownOnesAreListed(): void
    {
        $one = $this->note('one', $this->ada->publicId());
        $list = $this->note('list', [$this->bea->publicId(), $this->base() . 'profile/' . $this->ada->handle, 'https://old.example/profile/' . $this->bea->handle, $this->ada->getID(), 'https://elsewhere.example/profile/x', 'gone', 42, '']);
        $hostile = $this->note('hostile', "bad\x07\x1b[31m<error>value</error>" . str_repeat('x', 400));

        [$exit, $display, $errors] = $this->convert();

        $this->assertSame(0, $exit, $display . $errors);
        $this->assertSame($this->ada->getID(), $this->stored($one));
        $this->assertSame([$this->bea->getID(), $this->ada->getID(), $this->bea->getID(), $this->ada->getID(), 'https://elsewhere.example/profile/x', 'gone', 42, ''], $this->stored($list), 'ids in place, what is not a record of the site left as it was');
        $this->assertSame("bad\x07\x1b[31m<error>value</error>" . str_repeat('x', 400), $this->stored($hostile), 'a value that names no record is not touched');
        $this->assertStringContainsString('Values converted to ids: 4 ', $display);
        $this->assertStringContainsString('Values that are ids already: 1', $display);
        $this->assertStringContainsString('Values left as they are: 4', $display);
        $this->assertStringContainsString('https://elsewhere.example/profile/x', $display);
        $this->assertStringContainsString('(int)', $display, 'a value that is not text is listed by its type');
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x08\x0b-\x1f\x7f]/', $display, 'what is printed has its control characters replaced');
        foreach (explode("\n", $display) as $line) {
            $this->assertLessThan(600, strlen($line), 'a printed value is bounded');
        }
    }

    /**
     * Catches: a field meant to name members "converted" to the id of a post that happened to be named, so the plugin would then treat a post
     * as a member.
     */
    public function testAValueThatNamesARecordOfAnotherKindIsListedNotConverted(): void
    {
        $note = $this->note('wrong kind', [$this->post->publicId(), $this->bea->publicId()]);

        [$exit, $display] = $this->convert();
        $this->assertSame(0, $exit);
        $this->assertSame([$this->post->publicId(), $this->bea->getID()], $this->stored($note), 'the member is converted, the post is not');
        $this->assertStringContainsString('not of the kind the field refers to', $display);

        [$exit] = $this->convert(['--refers-to' => 'post']);
        $this->assertSame(0, $exit);
        $this->assertSame([$this->post->getID(), $this->bea->getID()], $this->stored($note), 'the same field, said to refer to posts, converts the post');
    }

    /** Catches: a second run rewriting records (or their update time), and a dry run that changes data. */
    public function testADryRunWritesNothingAndASecondRunChangesNothing(): void
    {
        $note = $this->note('twice', $this->ada->publicId());
        $before = $this->store()->findById('entities', $note->getID());

        [$exit, $display] = $this->convert(['--dry-run' => true]);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('would be converted to ids: 1', $display);
        $this->assertSame($before, $this->store()->findById('entities', $note->getID()), 'a dry run writes nothing');

        $this->assertSame(0, $this->convert()[0]);
        $converted = $this->store()->findById('entities', $note->getID());
        $this->assertSame($this->ada->getID(), $converted['fav']);
        unset($before['fav'], $converted['fav']);
        $this->assertSame($before, $converted, 'only the field changed: the update time and the rest are as they were');

        [$exit, $display] = $this->convert();
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Values converted to ids: 0 ', $display);
        $this->assertStringContainsString('Values that are ids already: 1', $display);
        unset($converted['fav']);
        $after = $this->store()->findById('entities', $note->getID());
        $this->assertSame($this->ada->getID(), $after['fav']);
        unset($after['fav']);
        $this->assertSame($converted, $after, 'a second run leaves the record as it was');
    }

    /** Catches: a map of followers or members keyed by published id being left with its old keys, or losing what each key held. */
    public function testWithKeysTheKeysAreConvertedAndTheirValuesStayInPlace(): void
    {
        $map = [$this->ada->publicId() => ['since' => 2020], 'not-a-record' => 'x', $this->bea->publicId() => ['since' => 2021]];
        $note = $this->note('map', $map);

        [$exit, $display] = $this->convert(['--keys' => true]);

        $this->assertSame(0, $exit, $display);
        $this->assertSame([$this->ada->getID() => ['since' => 2020], 'not-a-record' => 'x', $this->bea->getID() => ['since' => 2021]], $this->stored($note), 'keys converted, values and order kept');
        $this->assertStringContainsString('Values left as they are: 1', $display);
    }

    /** Catches: the command rewriting the site's own fields (owner, access) or a class that is no entity, instead of refusing them. */
    public function testArgumentsThatAreNotAPluginsOwnFieldAreRefused(): void
    {
        foreach (['uuid', '_id', 'owner', 'access', 'bad field'] as $field) {
            [$exit, , $errors] = $this->convert([], $field);
            $this->assertSame(2, $exit, $field);
            $this->assertNotSame('', $errors, $field);
        }
        $tester = new CommandTester($this->command());
        $this->assertSame(2, $tester->execute(['class' => 'No\\Such\\Class', 'field' => 'fav']));
        $this->assertSame(2, $tester->execute(['class' => \stdClass::class, 'field' => 'fav']));
        $this->assertSame(2, $tester->execute(['class' => self::CLASS_NAME, 'field' => 'fav', '--refers-to' => 'everyone']));
        $this->assertSame(2, $tester->execute(['class' => User::class, 'field' => 'following']), 'a field the upgrade owns');
        $this->assertSame(2, $tester->execute(['class' => User::class, 'field' => 'email']), 'a core record is never read: its fields hold what must not be printed');
        $this->assertSame(2, $tester->execute(['class' => \Idno\Core\Config::class, 'field' => 'fav']));
    }

    /** Catches: a collection of more than one batch being converted in part, or a second run converting (and rewriting) records again. */
    public function testMoreRecordsThanOneBatchAreAllConvertedAndASecondRunConvertsNone(): void
    {
        $count = ConvertFieldCommand::BATCH * 2 + 5;
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            $ids[] = $this->raw(['fav' => $this->ada->publicId()]);
        }

        [$exit, $display] = $this->convert();
        $this->assertSame(0, $exit, $display);
        $this->assertStringContainsString('Values converted to ids: ' . $count . ' ', $display);
        foreach ($ids as $id) {
            $this->assertSame($this->ada->getID(), $this->store()->findById('entities', $id)['fav']);
        }

        [, $display] = $this->convert();
        $this->assertStringContainsString('Values converted to ids: 0 ', $display);
    }

    /** Catches: a map in which two keys name one member losing an entry (or its value), or the second key being passed over without a word. */
    public function testWithKeysTwoKeysThatNameOneMemberAreBothKeptAndOneIsListed(): void
    {
        $address = $this->base() . 'profile/' . $this->ada->handle;
        $note = $this->note('twin keys', null);
        $note->fav = [$address => 'by address', $this->ada->getID() => 'by id'];
        $note->save(true);

        [$exit, $display] = $this->convert(['--keys' => true]);

        $this->assertSame(0, $exit, $display);
        $this->assertSame([$address => 'by address', $this->ada->getID() => 'by id'], $this->stored($note));
        $this->assertStringContainsString('Values left as they are: 1', $display);
        $this->assertStringContainsString($address, $display);
    }

    /**
     * Catches: a record edited by a member while the command ran being overwritten with the old copy, and a refused write being counted as
     * converted.
     */
    public function testARecordChangedMeanwhileOrRefusedIsLeftAndNotCounted(): void
    {
        $id = $this->raw(['fav' => $this->ada->publicId()]);

        $changing = new DelegatingStore($this->store());
        $changing->beforeFind = function (string $found) use ($id, $changing): void {
            if ($found === $id) {
                $changing->beforeFind = null;
                $record = $this->store()->findById('entities', $id);
                $record['fav'] = 'edited by someone else';
                $this->store()->save('entities', $record);
            }
        };
        [$exit, $display, $errors] = $this->convert([], 'fav', $changing);
        $this->assertSame(1, $exit);
        $this->assertSame('edited by someone else', $this->store()->findById('entities', $id)['fav'], 'the edit is not overwritten');
        $this->assertStringContainsString('Values converted to ids: 0 ', $display);
        $this->assertStringContainsString('Run the command again', $errors);

        $refusing = new DelegatingStore($this->store());
        $refusing->refuseSave = true;
        $record = $this->store()->findById('entities', $id);
        $record['fav'] = $this->ada->publicId();
        $this->store()->save('entities', $record);
        [$exit, $display] = $this->convert([], 'fav', $refusing);
        $this->assertSame(1, $exit);
        $this->assertSame($this->ada->publicId(), $this->store()->findById('entities', $id)['fav']);
        $this->assertStringContainsString('Values converted to ids: 0 ', $display);
    }

    /** Catches: a record with no stored creation time being given the time of the conversion, which would move it in every list ordered by it. */
    public function testARecordWithNoCreatedKeepsItsCreationTime(): void
    {
        $id = $this->raw(['fav' => $this->ada->publicId(), 'created' => null]);
        $connection = Idno::container()->get('database_connection');
        $connection->executeStatement('update idno_entities set created = ? where id = ?', ['1234567', $id]);

        $this->assertSame(0, $this->convert()[0]);

        $this->assertSame($this->ada->getID(), $this->store()->findById('entities', $id)['fav']);
        $this->assertSame('1234567', (string) $connection->fetchOne('select created from idno_entities where id = ?', [$id]));
    }
}

/** A record store that asks a hook before a read by id and can refuse every write. */
final class DelegatingStore implements RecordStore
{
    public ?\Closure $beforeFind = null;

    public bool $refuseSave = false;

    /** Wraps the store the calls are passed on to. */
    public function __construct(private readonly RecordStore $inner)
    {
    }

    /** Saves the record, or refuses when `refuseSave` is set. */
    public function save(string $collection, array $record): string|false
    {
        return $this->refuseSave ? false : $this->inner->save($collection, $record);
    }

    /** Reads the record, after calling `beforeFind` with its id when that is set, so a test can change the record between the command's reads. */
    public function findById(string $collection, string $id): ?array
    {
        $found = $this->inner->findById($collection, $id);
        if ($this->beforeFind !== null) {
            // after the first read of the record (the command's own read of the batch is by find()), the second is the command's check before writing
            ($this->beforeFind)($id);
            return $this->inner->findById($collection, $id);
        }

        return $found;
    }

    /** Passed on to the wrapped store. */
    public function findByUuid(string $collection, string $uuid): ?array
    {
        return $this->inner->findByUuid($collection, $uuid);
    }

    /** Passed on to the wrapped store. */
    public function findLatest(string $collection): ?array
    {
        return $this->inner->findLatest($collection);
    }

    /** Passed on to the wrapped store. */
    public function find(string $collection, \Idno\Storage\Criteria $criteria, int $limit, int $offset): array
    {
        return $this->inner->find($collection, $criteria, $limit, $offset);
    }

    /** Passed on to the wrapped store. */
    public function count(string $collection, \Idno\Storage\Criteria $criteria): int
    {
        return $this->inner->count($collection, $criteria);
    }

    /** Passed on to the wrapped store. */
    public function delete(string $collection, string $id): bool
    {
        return $this->inner->delete($collection, $id);
    }

    /** Passed on to the wrapped store. */
    public function claim(string $collection, string $id): bool
    {
        return $this->inner->claim($collection, $id);
    }

    /** Passed on to the wrapped store. */
    public function deleteAll(string $collection): bool
    {
        return $this->inner->deleteAll($collection);
    }
}
