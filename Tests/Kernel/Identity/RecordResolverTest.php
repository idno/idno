<?php

declare(strict_types=1);

namespace Tests\Kernel\Identity;

use Idno\Config\BootConfig;
use Idno\Core\Idno;
use Idno\Entities\File;
use Idno\Entities\User;
use Idno\Identity\PublicIds;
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

/**
 * Which of the site's records an address names, on the rig's site: a member, a post (public, with a short link), a post published at another address, and a file.
 */
final class RecordResolverTest extends TestCase
{
    private string $handle = '';

    private ?User $member = null;

    private ?Status $post = null;

    private ?Status $moved = null;

    private string $fileId = '';

    /** Creates a member, a public post with a short address, a post made under an earlier site address, and an image file. */
    protected function setUp(): void
    {
        parent::setUp();
        $site = Idno::site();
        $this->handle = 'resolver' . bin2hex(random_bytes(4));
        $member = new User();
        $member->handle = $this->handle;
        $member->email = $this->handle . '@example.com';
        $member->setTitle('Resolver');
        $member->setPassword('correct-horse-battery-9');
        $member->save(true);
        $this->member = $member;

        $this->post = $this->note($member, 'A note for the resolver ' . $this->handle);
        $this->post->setShortURL();
        $this->post->save(true);

        // a post made when the site was served at another address keeps the id it was published with
        $this->moved = $this->note($member, 'A note from before the move ' . $this->handle);
        $this->moved->uuid = 'https://gone.example/view/' . $this->moved->getID();
        $this->moved->save(true);

        $temporary = tempnam(sys_get_temp_dir(), 'idno');
        file_put_contents($temporary, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
        $this->fileId = (string) File::createFromFile($temporary, 'dot.png', 'image/png');
        unlink($temporary);
        $this->assertNotSame('', $this->fileId);
        $this->assertNotEmpty($site->config()->getURL());
    }

    /** Deletes the post, the moved post, the member and the file. */
    protected function tearDown(): void
    {
        foreach ([$this->post, $this->moved, $this->member] as $entity) {
            $entity?->delete();
        }
        if ($this->fileId !== '') {
            File::getByID($this->fileId)?->delete();
        }
        parent::tearDown();
    }

    /** Saves a public status owned by the member. */
    private function note(User $member, string $body): Status
    {
        $note = new Status();
        $note->body = $body;
        $note->setOwner($member);
        $note->setAccess('PUBLIC');
        $note->save(true);

        return $note;
    }

    /**
     * The resolver with the legacy application's own pieces, and the previous addresses and whether ActivityPub is on given here.
     */
    private function resolver(string $previous = '', bool $activityPub = true): RecordResolver
    {
        $container = Idno::container();
        $plugins = $this->createStub(PluginGate::class);
        $plugins->method('isEnabled')->willReturn($activityPub);

        return new LegacyRecordResolver(
            new LegacyIdentityAddresses(new BootConfig($previous === '' ? [] : ['previous_addresses' => $previous], false)),
            new LegacyRouteLookup($container->get('router'), static fn (): PageHandler => Idno::site()->routes(), $plugins, new ControllerAddresses($container->get('router'), $plugins)),
            $container->get(RecordStore::class),
            $container->get('kernel'),
        );
    }

    /** The site's address. */
    private function base(): string
    {
        return Idno::site()->config()->getURL();
    }

    /** The post's permalink path, without the site's address. */
    private function permalinkPath(): string
    {
        $this->assertNotNull($this->post);
        $address = $this->post->getURL();
        $this->assertStringStartsWith($this->base() . '20', $address, 'a post has a dated address');

        return substr($address, strlen($this->base()));
    }

    /**
     * What the resolver names for an address.
     *
     * @return array{0: string, 1: string}|null the record id and its kind; null when the address names no record
     */
    private function resolved(RecordResolver $resolver, string $address): ?array
    {
        $found = $resolver->resolve($address);

        return $found === null ? null : [$found->id, $found->kind];
    }

    /** Catches: a link to another site with a path like ours being taken for one of our posts or members. */
    public function testAnAddressOnAnotherHostResolvesToNothingEvenWithALocalPath(): void
    {
        $this->assertNotNull($this->post);
        $resolver = $this->resolver();
        $member = $this->member?->getID();
        $paths = [
            'view/' . $this->post->getID() => [$this->post->getID(), 'entity'],
            $this->permalinkPath() => [$this->post->getID(), 'entity'],
            's/' . $this->post->shorturl => [$this->post->getID(), 'entity'],
            'profile/' . $this->handle => [$member, 'entity'],
            'actor/' . $this->handle => [$member, 'entity'],
            'file/' . $this->fileId => [$this->fileId, 'file'],
        ];

        foreach ($paths as $path => $expected) {
            $this->assertSame($expected, $this->resolved($resolver, $this->base() . $path), 'on the site: ' . $path);
            $this->assertNull($this->resolved($resolver, 'https://elsewhere.example/' . $path), 'elsewhere: ' . $path);
            $this->assertFalse($resolver->isLocalAddress('https://elsewhere.example/' . $path), 'elsewhere: ' . $path);
            $this->assertTrue($resolver->isLocalAddress($this->base() . $path), 'on the site: ' . $path);
            // an address of another site that merely CONTAINS ours is not ours
            foreach (['https://elsewhere.example/?next=' . $this->base() . $path, 'https://elsewhere.example/' . $this->base() . $path] as $containing) {
                $this->assertNull($this->resolved($resolver, $containing), 'containing ours: ' . $containing);
                $this->assertFalse($resolver->isLocalAddress($containing), 'containing ours: ' . $containing);
            }
        }
        // while ActivityPub is off the actor address is the member's profile page (core registers it there), and names the member as the page does
        $this->assertSame([$member, 'entity'], $this->resolved($this->resolver('', false), $this->base() . 'actor/' . $this->handle));
    }

    /** Catches: links to a moved site's old address no longer finding their posts. */
    public function testAnAddressOnAPreviousAddressResolvesInEitherScheme(): void
    {
        $this->assertNotNull($this->post);
        $resolver = $this->resolver('https://old.example/,http://older.example/blog/');
        $expected = [$this->post->getID(), 'entity'];

        foreach (['https://old.example/', 'http://old.example/', 'https://older.example/blog/', 'http://older.example/blog/'] as $site) {
            $this->assertSame($expected, $this->resolved($resolver, $site . $this->permalinkPath()), $site . ' permalink');
            $this->assertSame($expected, $this->resolved($resolver, $site . 's/' . $this->post->shorturl), $site . ' short link');
        }
        // not an address the site was at: the host, or the directory, is wrong
        foreach (['https://older.example/' . $this->permalinkPath(), 'https://www.old.example/' . $this->permalinkPath(), 'https://old.example.evil.example/' . $this->permalinkPath()] as $address) {
            $this->assertNull($this->resolved($resolver, $address), $address);
        }
        // and without the setting, the old address is nobody's
        $this->assertNull($this->resolved($this->resolver(), 'https://old.example/' . $this->permalinkPath()));
    }

    /** Catches: an old post's published id no longer finding the post after a move. */
    public function testAStoredPublicIdResolvesWhateverTheCurrentAddress(): void
    {
        $this->assertNotNull($this->post);
        $this->assertNotNull($this->moved);
        $resolver = $this->resolver();

        $this->assertSame([$this->moved->getID(), 'entity'], $this->resolved($resolver, 'https://gone.example/view/' . $this->moved->getID()));
        $this->assertNull($this->resolved($resolver, 'https://gone.example/view/not-a-record'));
        $this->assertNull($this->resolved($resolver, 'ftp://gone.example/view/' . $this->moved->getID()));
        $this->assertNull($this->resolved($resolver, str_repeat('a', 3000)));

        // a new record's published id is minted by the rule the record stores have always used: the address, view/, the id
        $stored = Idno::site()->db()->getRecord($this->post->getID())['uuid'] ?? null;
        $this->assertSame($stored, PublicIds::mint($this->base(), $this->post->getID()));
    }

    /** Catches: a hidden post sharing a slug with a public one making the public one unfindable by its address. */
    public function testAPublicPostIsFoundBySlugWhenAHiddenOneHasTheSame(): void
    {
        $slug = 'shared-' . bin2hex(random_bytes(4));
        $hidden = $this->note($this->member, 'A draft with the same slug ' . $slug);
        $hidden->setPublishStatus('draft');
        $hidden->slug = $slug;
        $hidden->save(true);
        $public = $this->note($this->member, 'The public post with the slug ' . $slug);
        $public->slug = $slug;
        $public->created = time() - 3600; // the hidden post is the newer, so a lookup of the slug meets it first
        $public->save(true);

        try {
            $this->assertSame([$public->getID(), 'entity'], $this->resolved($this->resolver(), $this->base() . 'view/' . $slug));
        } finally {
            $hidden->delete();
            $public->delete();
        }
    }

    /** Catches: an address naming a post the asker may not read showing the post, or finding anything else, through the lookups callers use. */
    public function testAnAddressNamingAPostTheAskerMayNotReadFindsNothing(): void
    {
        $draft = $this->note($this->member, 'A draft nobody else may read ' . $this->handle);
        $draft->setPublishStatus('draft');
        $draft->save(true);

        try {
            $this->assertNotNull($this->resolved($this->resolver(), $this->base() . 'view/' . $draft->getID()), 'the address names the record, whoever asks');
            $this->assertFalse(\Idno\Common\Entity::getByURL($this->base() . 'view/' . $draft->getID(), false));
            $this->assertNotFalse(\Idno\Common\Entity::getByURL($this->base() . 'view/' . $this->post?->getID(), false));
        } finally {
            $draft->delete();
        }
    }
}
