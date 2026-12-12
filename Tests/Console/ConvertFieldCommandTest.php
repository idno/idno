<?php

declare(strict_types=1);

namespace Tests\Console;

use Idno\Config\BootConfig;
use Idno\Console\ConvertFieldCommand;
use Idno\Core\Idno;
use Idno\Entities\User;
use Idno\Identity\RecordResolver;
use Idno\Kernel\PluginGate;
use Idno\Legacy\LegacyDispatcher;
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

    private User $ada;

    private User $bea;

    private Status $post;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ada = $this->member('ada');
        $this->bea = $this->member('bea');
        $this->post = $this->note('A post that is not a member');
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->made) as $entity) {
            $entity->delete();
        }
        parent::tearDown();
    }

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

    private function base(): string
    {
        return Idno::site()->config()->getURL();
    }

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
            new LegacyRouteLookup($container->get('router'), static fn (): LegacyDispatcher => $container->get(LegacyDispatcher::class), $plugins),
            $container->get(RecordStore::class),
            $container->get('kernel'),
        );
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{0: int, 1: string, 2: string}
     */
    private function convert(array $options = [], string $field = 'fav'): array
    {
        $store = $this->store();
        $resolver = $this->resolver();
        $tester = new CommandTester(new ConvertFieldCommand(static fn (): RecordStore => $store, static fn (): RecordResolver => $resolver));
        $exit = $tester->execute(['class' => self::CLASS_NAME, 'field' => $field] + $options, ['capture_stderr_separately' => true]);

        return [$exit, $tester->getDisplay(), $tester->getErrorOutput()];
    }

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

    /** Catches: a field meant to name members "converted" to the id of a post that happened to be named, so the plugin would then treat a post as a member. */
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
        $store = $this->store();
        $resolver = $this->resolver();
        $tester = new CommandTester(new ConvertFieldCommand(static fn (): RecordStore => $store, static fn (): RecordResolver => $resolver));
        $this->assertSame(2, $tester->execute(['class' => 'No\\Such\\Class', 'field' => 'fav']));
        $this->assertSame(2, $tester->execute(['class' => \stdClass::class, 'field' => 'fav']));
        $this->assertSame(2, $tester->execute(['class' => self::CLASS_NAME, 'field' => 'fav', '--refers-to' => 'everyone']));
        $this->assertSame(2, $tester->execute(['class' => User::class, 'field' => 'following']), 'a field the upgrade owns');
    }
}
