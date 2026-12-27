<?php

declare(strict_types=1);

namespace IdnoPlugins\IndiePub\Tests;

use Idno\Core\Idno;
use Idno\Entities\User;
use IdnoPlugins\IndiePub\Service\Grant;
use IdnoPlugins\IndiePub\Service\Tokens;

/**
 * A like or a reply the Micropub endpoint stores is the work of the member whose access token asked for it, whoever the person it names says they are:
 * a client cannot put words under another member's name (the other member would be shown as their author and could edit and delete them).
 *
 * These tests ask the endpoint over HTTP, so they need the site to be running (see IDNO_DOMAIN / IDNO_PORT).
 */
final class MicropubAnnotationAuthorTest extends \Tests\IdnoTestCase
{
    private static ?User $holder = null;

    private static ?User $other = null;

    private static string $token = '';

    private ?\IdnoPlugins\Status\Status $post = null;

    /** Creates the member who holds the token and the member who owns the post, and issues the holder a Micropub token. */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        foreach (['holder', 'other'] as $role) {
            $user = new User();
            $user->handle = 'microauthor' . $role . substr(md5(rand() . microtime(true)), 0, 6);
            $user->email = $user->handle . '@example.com';
            $user->setPassword(bin2hex(random_bytes(12)));
            $user->setTitle('Micropub Author ' . $role);
            $user->save(true);
            self::${$role} = $user;
        }
        static::$token = Idno::container()->get(Tokens::class)->issue(static::$holder, new Grant((string) static::$holder->getID(), 'http://client.example.com/', 'http://client.example.com/callback', 'create'));
    }

    /** Deletes the two members. */
    public static function tearDownAfterClass(): void
    {
        foreach ([static::$holder, static::$other] as $user) {
            $user?->delete();
        }
        static::$holder = static::$other = null;
        parent::tearDownAfterClass();
    }

    /** Publishes a public post owned by the other member for the annotation to answer. */
    protected function setUp(): void
    {
        if (!Idno::site()->plugins()->get('IndiePub') || !Idno::site()->plugins()->get('Status')) {
            $this->markTestSkipped('The IndiePub and Status plugins are not both enabled.');
        }
        $post = new \IdnoPlugins\Status\Status();
        $post->body = 'micropubauthor' . md5(rand() . microtime(true));
        $post->setOwner(static::$other);
        $post->setAccess('PUBLIC');
        $this->assertNotEmpty($post->save(true));
        $this->post = $post;
    }

    /** Deletes the post. */
    protected function tearDown(): void
    {
        $this->post?->delete();
    }

    /** Address of a member's profile page. */
    private function profile(User $user): string
    {
        return Idno::site()->config()->getURL() . 'profile/' . $user->handle;
    }

    /**
     * Micropub fields for a reply to the post, written by a named reader with the given profile address.
     *
     * @return array<string, string> The fields of the request, by name.
     */
    private function reply(string $userUrl): array
    {
        return [
            'h' => 'annotation',
            'type' => 'reply',
            'url' => Idno::site()->config()->getURL() . $this->post->getSlug(),
            'content' => 'Written through Micropub.',
            'username' => 'Whoever',
            'userurl' => $userUrl,
            'userphoto' => 'http://reader.example.com/photo.jpg',
        ];
    }

    /**
     * Sends a form-encoded request to the Micropub endpoint with the holder's token and returns the status and body.
     *
     * @return array{status: int, body: string} The HTTP status code and the body of the answer.
     */
    private function ask(array $fields): array
    {
        $curl = curl_init(Idno::site()->config()->getURL() . 'micropub/endpoint');
        curl_setopt($curl, CURLOPT_POST, true);
        curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($fields));
        curl_setopt($curl, CURLOPT_HTTPHEADER, ['Authorization: Bearer ' . static::$token]);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($curl, CURLOPT_TIMEOUT, 30);
        $body = (string) curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

        return ['status' => $status, 'body' => $body];
    }

    /** @return list<array<string, mixed>> the stored annotations of the post */
    private function stored(): array
    {
        $post = \IdnoPlugins\Status\Status::getByID($this->post->getID());
        $out = [];
        foreach ((array) $post->annotations as $list) {
            foreach ((array) $list as $annotation) {
                $out[] = $annotation;
            }
        }

        return $out;
    }

    /** Catches: a client with a token putting words under another member's name, who would then be shown as their author and could edit and delete them. */
    public function testAnAnnotationNamingAnotherMembersProfileIsRefusedAndStoresNothing(): void
    {
        $answer = $this->ask($this->reply($this->profile(static::$other)));

        $this->assertSame(400, $answer['status'], $answer['body']);
        $this->assertSame([], $this->stored());
    }

    /** Catches: an annotation stored as nobody's, or as another member's, instead of as the holder of the token that made it. */
    public function testAnAnnotationIsAlwaysTheTokenHoldersWhoeverItNames(): void
    {
        foreach ([$this->profile(static::$holder), 'http://reader.example.com/'] as $named) {
            $answer = $this->ask($this->reply($named));
            $this->assertSame(204, $answer['status'], $answer['body']);
        }

        $stored = $this->stored();
        $this->assertCount(2, $stored);
        foreach ($stored as $annotation) {
            $this->assertSame((string) static::$holder->getID(), $annotation['owner_id'] ?? null);
            $this->assertArrayNotHasKey('owner_url', $annotation);
        }
    }
}
