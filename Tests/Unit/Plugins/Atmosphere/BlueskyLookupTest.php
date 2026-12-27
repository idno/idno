<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Atmosphere;

use IdnoPlugins\Atmosphere\Service\BlueskyLookup;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * What a reply or a quote asks Bluesky for, and what is believed of the answer. Another server's answer is data: a post whose answer names another
 * address, an address or identifier that is not shaped like one, an answer past its size limit, and a "picture" that is not one are refused, so a
 * hostile or broken answer never reaches a record this site writes. No request leaves the machine.
 */
final class BlueskyLookupTest extends TestCase
{
    private const POST = 'at://did:plc:z72i7hdynmk6r22z27h6tvur/app.bsky.feed.post/3kkrxs4nxvk2a';
    private const CID = 'bafyreig2fjxi3rptqdgylg7e5hmjl6mcke7rn2b6cugzlqq3i4zu6rq52q';

    /** @var list<string> the addresses asked */
    private array $asked = [];

    /** A lookup whose HTTP client answers every request with the body and status given, and records the addresses it is asked for in `$asked`. */
    private function lookup(string $body, int $status = 200): BlueskyLookup
    {
        $this->asked = [];

        return new BlueskyLookup(new MockHttpClient(function (string $method, string $url) use ($body, $status): MockResponse {
            $this->asked[] = $url;

            return new MockResponse($body, ['http_code' => $status]);
        }));
    }

    public function testAPostIsBelievedOnlyWhenTheAnswerNamesTheAddressAskedForAndItsReferencesAreShapedLikeOnes(): void
    {
        $root = ['uri' => 'at://did:plc:z72i7hdynmk6r22z27h6tvur/app.bsky.feed.post/3kkrxs4nxvk25', 'cid' => self::CID];
        $good = $this->lookup((string) json_encode(['posts' => [['uri' => self::POST, 'cid' => self::CID, 'record' => ['reply' => ['root' => $root]]]]]));
        $this->assertSame(['uri' => self::POST, 'cid' => self::CID, 'root' => $root], $good->post(self::POST));

        // Not a reply: the thread starts at the post itself
        $alone = $this->lookup((string) json_encode(['posts' => [['uri' => self::POST, 'cid' => self::CID, 'record' => []]]]));
        $this->assertSame(['uri' => self::POST, 'cid' => self::CID], $alone->post(self::POST)['root']);

        // A root that is not shaped like a reference is not used
        $badRoot = $this->lookup((string) json_encode(['posts' => [['uri' => self::POST, 'cid' => self::CID, 'record' => ['reply' => ['root' => ['uri' => 'javascript:1', 'cid' => 'x']]]]]]));
        $this->assertSame(self::POST, $badRoot->post(self::POST)['root']['uri']);

        foreach ([
            ['uri' => 'at://did:plc:other/app.bsky.feed.post/3kkrxs4nxvk2a', 'cid' => self::CID],
            ['uri' => self::POST, 'cid' => 'not a cid <script>'],
            ['uri' => self::POST],
        ] as $post) {
            $this->assertNull($this->lookup((string) json_encode(['posts' => [$post]]))->post(self::POST));
        }
        $this->assertNull($this->lookup('<html>', 200)->post(self::POST));
        $this->assertNull($this->lookup('{}', 500)->post(self::POST));
        $this->assertNull($this->lookup('{}')->post('https://example.com/not-an-at-address'));
    }

    public function testAHandleAnswersWithADidOnlyWhenWhatCameBackIsOne(): void
    {
        $this->assertSame('did:plc:z72i7hdynmk6r22z27h6tvur', $this->lookup('{"did":"did:plc:z72i7hdynmk6r22z27h6tvur"}')->resolveHandle('Bob.Example.com'));
        $this->assertStringContainsString('handle=bob.example.com', $this->asked[0]);

        $this->assertNull($this->lookup('{"did":"https://evil.example/"}')->resolveHandle('bob.example.com'));
        $this->assertNull($this->lookup('{"did":"did:plc:x\n<b>"}')->resolveHandle('bob.example.com'));

        // A value that is not a handle is never asked about
        $lookup = $this->lookup('{"did":"did:plc:z72i7hdynmk6r22z27h6tvur"}');
        $this->assertNull($lookup->resolveHandle('bob.example.com/../../x'));
        $this->assertNull($lookup->resolveHandle(['bob.example.com']));
        $this->assertSame([], $this->asked);
    }

    public function testAnAnswerPastItsLimitAndAnAddressThatIsNotHttpsAreRefused(): void
    {
        $long = $this->lookup((string) json_encode(['did' => 'did:plc:z72i7hdynmk6r22z27h6tvur', 'pad' => str_repeat('a', BlueskyLookup::MAX_ANSWER)]));
        $this->assertNull($long->resolveHandle('bob.example.com'));

        $lookup = $this->lookup('GIF');
        $this->assertNull($lookup->image('http://i.ytimg.com/vi/x/hqdefault.jpg'));
        $this->assertNull($lookup->image('file:///etc/passwd'));
        $this->assertSame([], $this->asked);
    }

    public function testAPictureIsAcceptedByItsFirstBytesAndNotByWhatTheServerCallsIt(): void
    {
        $png = "\x89PNG\r\n\x1A\n" . str_repeat('x', 20);
        $this->assertSame(['bytes' => $png, 'type' => 'image/png'], $this->lookup($png)->image('https://i.ytimg.com/vi/abc/hqdefault.jpg'));

        $this->assertNull($this->lookup('<html><script>alert(1)</script></html>')->image('https://i.ytimg.com/vi/abc/hqdefault.jpg'));
        $this->assertNull($this->lookup("\xFF\xD8\xFF" . str_repeat('x', BlueskyLookup::MAX_IMAGE))->image('https://i.ytimg.com/vi/abc/hqdefault.jpg'));
    }

    public function testAPostIsNamedByItsAtAddressOrItsAddressOnBlueskyOnly(): void
    {
        $lookup = $this->lookup('{"did":"did:plc:z72i7hdynmk6r22z27h6tvur"}');
        $this->assertSame(self::POST, $lookup->postUri(self::POST));
        $this->assertSame(self::POST, $lookup->postUri('https://bsky.app/profile/did:plc:z72i7hdynmk6r22z27h6tvur/post/3kkrxs4nxvk2a'));
        $this->assertSame([], $this->asked, 'A DID in the address needs no lookup');

        $this->assertNull($lookup->postUri('https://evil.example/profile/did:plc:z72i7hdynmk6r22z27h6tvur/post/3kkrxs4nxvk2a'));
        $this->assertNull($lookup->postUri('at://did:plc:z72i7hdynmk6r22z27h6tvur/app.bsky.actor.profile/self'));
        $this->assertNull($lookup->postUri(['x']));
    }
}
