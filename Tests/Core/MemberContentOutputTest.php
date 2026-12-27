<?php

namespace Tests\Core;

use Idno\Core\Idno;
use IdnoPlugins\Checkin\Checkin;
use IdnoPlugins\Like\Like;

/**
 * Values that a member types into a post (an image address in the text, the address of
 * a bookmark, the name of a place) are shown to every other member and visitor, so the
 * templates must print them escaped, and must not print an address that is not an http
 * or https one.
 */
class MemberContentOutputTest extends \Tests\IdnoTestCase
{

    /// Entities to remove after each test
    private $toDelete = [];

    /// The template type and the page in use before the test started
    private $previousTemplateType;
    private $previousPage;

    /** Nothing of its own to prepare before the class's tests. */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
    }

    /** Remember the template type and page in use, and act as the administrator. */
    public function setUp(): void
    {
        $this->previousTemplateType = Idno::site()->template()->getTemplateType();
        $this->previousPage = Idno::site()->currentPage();
        $this->swapUser($this->admin());
    }

    /** Put back the template type and page, and delete the entities the test saved. */
    public function tearDown(): void
    {
        Idno::site()->template()->setTemplateType($this->previousTemplateType);
        Idno::site()->setCurrentPage($this->previousPage ?: new \Idno\Legacy\BarePage());
        foreach ($this->toDelete as $entity) {
            $entity->delete();
        }
        $this->toDelete = [];
    }

    /** The looks a page is drawn in: the site's own templates (`default`) and the `classic` ones a feed or mail draws (`rss`); each case is a template type. */
    public static function lookProvider(): array
    {
        return [
            'Idno 2026' => ['default'],
            // What a feed or a mail draws: the `classic` templates, reached by the rss type's fallback (never selected)
            'classic, through the rss chain' => ['rss'],
        ];
    }

    /**
     * Draw a template with the given variables in one template type and return the markup.
     *
     * @param string $template     The template to draw, such as `entity/Like`
     * @param array  $vars         The variables the template is given, by name
     * @param string $templateType The template type to draw in (`default`, `rss`)
     *
     * @return string The markup the template printed
     */
    private function draw(string $template, array $vars, string $templateType): string
    {
        $t = Idno::site()->template();
        $t->setTemplateType($templateType);
        $html = $t->__($vars)->draw($template);
        foreach (array_keys($vars) as $name) {
            unset($t->vars[$name]);
        }

        return $html;
    }

    /**
     * Fail if the markup has an element or an attribute that runs script, or an
     * address that is not an http or https one.
     */
    private function assertMarkupIsSafe(string $html): void
    {
        $doc = new \DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><div id="markup-under-test">' . $html . '</div>');
        libxml_clear_errors();

        foreach ($doc->getElementById('markup-under-test')->getElementsByTagName('*') as $element) {
            $this->assertNotContains($element->nodeName, ['object', 'embed', 'svg', 'style', 'link', 'meta', 'base'], 'Unexpected element in: ' . $html);
            foreach ($element->attributes as $attribute) {
                $name = strtolower($attribute->nodeName);
                $this->assertStringStartsNotWith('on', $name, "Unexpected attribute \"$name\" in: " . $html);
                $this->assertNotContains($name, ['srcdoc', 'formaction'], "Unexpected attribute \"$name\" in: " . $html);
                if (in_array($name, ['href', 'src', 'action'])) {
                    $this->assertMatchesRegularExpression(
                        '~^($|#|/[^/]|(https?:)?//)~i',
                        trim($attribute->nodeValue),
                        "The address in $name is not an http or https one: " . $html
                    );
                }
            }
        }
    }

    // ---- content/embed -------------------------------------------------------------

    public static function hostileImageAddressProvider(): array
    {
        return [
            'quote'           => ['Look http://evil.example/a"onerror="alert(1)"x.y.png'],
            'quote and space' => ['http://evil.example/a.b.png"onload="alert(1)" x http://evil.example/c.d.png'],
            'tag'             => ['http://evil.example/a"><script>alert(1)</script>.b.png'],
            'iframe'          => ['http://evil.example/"><iframe/srcdoc="x"></iframe>.b.png'],
        ];
    }

    /**
     * @dataProvider hostileImageAddressProvider
     *
     * @param string $body Text that holds an image address with markup or a quote in it
     */
    public function testEmbeddedImageAddressIsEscaped($body)
    {
        foreach (self::lookProvider() as $look) {
            $html = $this->draw('content/embed', ['value' => $body], $look[0]);

            $this->assertMarkupIsSafe($html);
            $this->assertStringNotContainsString('<script', $html);
            $this->assertStringNotContainsString('<iframe', $html);
            $this->assertStringNotContainsString('alert(1)', $html, 'An address that holds a quote or a tag is not an image address.');
        }
    }

    public function testOrdinaryImageAddressIsEmbedded()
    {
        foreach (self::lookProvider() as $look) {
            $html = $this->draw('content/embed', ['value' => 'A cat: https://example.com/pics/cat.small.png and a video https://www.youtube.com/watch?v=abc123'], $look[0]);

            $this->assertStringContainsString('<img src="https://example.com/pics/cat.small.png"', $html);
            $this->assertStringContainsString('youtube-nocookie.com/embed/abc123', $html);
        }
    }

    /**
     * UrlValidator::httpUrl() once refused every host that begins with "s".
     */
    public function testImageOnAHostThatBeginsWithSIsEmbedded()
    {
        foreach (self::lookProvider() as $look) {
            $html = $this->draw('content/embed', ['value' => 'A cat: https://static.example.com/pics/cat.png and https://s3.example.net/dog.JPG'], $look[0]);

            $this->assertStringContainsString('<img src="https://static.example.com/pics/cat.png"', $html);
            $this->assertStringContainsString('<img src="https://s3.example.net/dog.JPG"', $html);
        }
    }

    // ---- Like ----------------------------------------------------------------------

    public static function hostileBookmarkProvider(): array
    {
        $cases = [];
        $addresses = [
            'javascript'      => 'javascript:alert(1)',
            'javascript url'  => 'javascript://example.com/%0Aalert(1)',
            'mixed case'      => 'JavaScript:alert(1)',
            'data'            => 'data:text/html,<script>alert(1)</script>',
            'quote'           => 'http://evil.example/"onmouseover="alert(1)',
            'tag'             => '"><script>alert(1)</script>',
        ];
        foreach (self::lookProvider() as $lookName => $look) {
            foreach ($addresses as $name => $address) {
                $cases["$lookName, $name"] = [$look[0], $address];
            }
        }

        return $cases;
    }

    /**
     * A bookmark that is already stored with a hostile address.
     *
     * @dataProvider hostileBookmarkProvider
     *
     * @param string $look    The template type to draw in
     * @param string $address The address stored as the bookmark's body
     */
    public function testStoredBookmarkAddressIsDrawnSafely($look, $address)
    {
        $like = new Like();
        $like->body = $address;
        $like->pageTitle = 'A "page" <b>title</b>';
        $like->description = 'Worth reading';

        $html = $this->draw('entity/Like', ['object' => $like], $look);

        $this->assertStringContainsString('A &quot;page&quot; title', $html, 'The bookmark should be drawn.');
        $this->assertMarkupIsSafe($html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('alert(1)', $html);
    }

    /**
     * @dataProvider lookProvider
     *
     * @param string $look The template type to draw in
     */
    public function testOrdinaryBookmarkIsDrawn($look)
    {
        $like = new Like();
        $like->body = 'https://example.com/a?b=1&c=2';
        $like->pageTitle = 'Example';

        $html = $this->draw('entity/Like', ['object' => $like], $look);

        $this->assertMarkupIsSafe($html);
        $this->assertStringContainsString('href="https://example.com/a?b=1&amp;c=2"', $html);
    }

    /** Input a member might send for a bookmark, each case a map of form fields to values where an address is not an http or https one or carries markup. */
    public static function hostileBookmarkInputProvider(): array
    {
        return [
            'javascript in body'    => [['body' => 'javascript://example.com/%0Aalert(1)']],
            'javascript in like-of' => [['like-of' => 'javascript://example.com/%0Aalert(1)']],
            'tag beside a real url' => [['body' => 'https://example.com/', 'like-of' => '"><script>alert(1)</script>']],
            'tag in repost-of'      => [['body' => 'https://example.com/', 'repost-of' => '"><script>alert(1)</script>']],
            'tag in bookmark-of'    => [['body' => 'https://example.com/', 'bookmark-of' => 'x" onmouseover="alert(1)']],
        ];
    }

    /**
     * @dataProvider hostileBookmarkInputProvider
     *
     * @param array<string, string> $input The form fields sent for the bookmark, by name
     */
    public function testBookmarkOfAnAddressThatIsNotHttpIsNotSaved($input)
    {
        $page = new \Idno\Legacy\BarePage();
        foreach ($input + ['title' => 'A title', 'access' => 'PUBLIC', 'publish_status' => 'draft'] as $name => $value) {
            $page->setInput($name, $value);
        }
        Idno::site()->setCurrentPage($page);

        $like = new Like();
        $saved = $like->saveDataFromInput();
        if ($like->_id) {
            $this->toDelete[] = $like;
        }

        foreach (['body', 'likeof', 'repostof', 'bookmarkof'] as $field) {
            $this->assertMatchesRegularExpression('~^($|https?://[^"<>]*$)~', (string) $like->$field, "$field should be empty or an http or https address.");
        }
        if ($saved) {
            // The other field held a real address
            $this->assertSame('https://example.com/', $like->body);
        } else {
            $this->assertEmpty($like->_id, 'The bookmark should not have been saved.');
        }
        Idno::site()->session()->getAndFlushMessages();
    }

    /** The kinds of post that can reply to an address: a status update and an article, each case a post class. */
    public static function replyingPostProvider(): array
    {
        return [
            'status update' => [\IdnoPlugins\Status\Status::class],
            'article' => [\IdnoPlugins\Text\Entry::class],
        ];
    }

    /**
     * A reply address that is not http or https (a `javascript:` one) is kept nowhere, so no feed, page or other site is handed it in a link.
     *
     * @dataProvider replyingPostProvider
     */
    public function testAReplyAddressThatIsNotHttpIsNotKept(string $class)
    {
        $page = new \Idno\Legacy\BarePage();
        foreach (['body' => 'Words', 'title' => 'T', 'access' => 'PUBLIC', 'publish_status' => 'draft', 'inreplyto' => ['javascript:alert(1)', 'data:text/html,x']] as $name => $value) {
            $page->setInput($name, $value);
        }
        Idno::site()->setCurrentPage($page);

        $post = new $class();
        $saved = $post->saveDataFromInput();
        if ($post->_id) {
            $this->toDelete[] = $post;
        }

        $this->assertNotEmpty($saved);
        $this->assertEmpty($post->inreplyto);
        $this->assertStringNotContainsString('javascript:', (string) $post->getDescription());
    }

    /**
     * A post stored before addresses were checked may hold a hostile one: the HTML a feed or the JSON is given prints only an http or https address,
     * escaped, so it cannot end an attribute or start a script.
     *
     * @dataProvider replyingPostProvider
     */
    public function testAStoredReplyAddressIsPrintedOnlyIfHttpAndEscaped(string $class)
    {
        $post = new $class();
        $post->body = 'Words';
        $post->inreplyto = ['javascript:alert(1)', 'https://example.org/a?b=1&c=2'];
        $post->syndicatedto = ['javascript:alert(2)', 'https://example.net/x'];

        $html = (string) $post->getDescription();

        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringContainsString('href="https://example.org/a?b=1&amp;c=2"', $html);
    }

    public function testBookmarkOfAnHttpAddressIsSaved()
    {
        $page = new \Idno\Legacy\BarePage();
        foreach (['body' => ' https://example.com/a?b=1&c=2 ', 'title' => 'A title', 'access' => 'PUBLIC', 'publish_status' => 'draft'] as $name => $value) {
            $page->setInput($name, $value);
        }
        Idno::site()->setCurrentPage($page);

        $like = new Like();
        $this->assertTrue($like->saveDataFromInput());
        $this->toDelete[] = $like;

        $this->assertSame('https://example.com/a?b=1&c=2', $like->body);
    }

    /**
     * UrlValidator::httpUrl() once refused every host that begins with "s", so such
     * a site could not be bookmarked, liked or reposted.
     */
    public static function bookmarkOnAnSHostProvider(): array
    {
        return [
            'body'        => ['body', 'body'],
            'bookmark-of' => ['bookmark-of', 'bookmarkof'],
            'like-of'     => ['like-of', 'likeof'],
            'repost-of'   => ['repost-of', 'repostof'],
        ];
    }

    /**
     * @dataProvider bookmarkOnAnSHostProvider
     *
     * @param string $input The form field the address is sent in
     * @param string $field The property of the bookmark that holds it once saved
     */
    public function testBookmarkOfAHostThatBeginsWithSIsSavedAndDrawn($input, $field)
    {
        $address = 'https://stackoverflow.com/questions/1?a=1&b=2';
        $page = new \Idno\Legacy\BarePage();
        foreach ([$input => $address, 'title' => 'A title', 'access' => 'PUBLIC', 'publish_status' => 'draft'] as $name => $value) {
            $page->setInput($name, $value);
        }
        Idno::site()->setCurrentPage($page);

        $like = new Like();
        $saved = $like->saveDataFromInput();
        if ($like->_id) {
            $this->toDelete[] = $like;
        }
        Idno::site()->session()->getAndFlushMessages();

        $this->assertTrue($saved, 'The bookmark should have been saved.');
        $this->assertSame($address, $like->body);
        $this->assertSame($address, $like->$field);

        foreach (self::lookProvider() as $look) {
            $html = $this->draw('entity/Like', ['object' => $like], $look[0]);
            $this->assertMarkupIsSafe($html);
            $this->assertStringContainsString('href="https://stackoverflow.com/questions/1?a=1&amp;b=2"', $html);
        }
    }

    // ---- Checkin -------------------------------------------------------------------

    public static function hostilePlaceProvider(): array
    {
        $cases = [];
        $names = [
            'quote' => 'Cafe" onmouseover="alert(1)',
            'tag'   => 'Cafe <script>alert(1)</script>',
            'both'  => '"><img src=x onerror=alert(1)>',
        ];
        foreach (self::lookProvider() as $lookName => $look) {
            foreach ($names as $name => $place) {
                $cases["$lookName, $name"] = [$look[0], $place];
            }
        }

        return $cases;
    }

    /**
     * @dataProvider hostilePlaceProvider
     *
     * @param string $look  The template type to draw in
     * @param string $place The place name, with markup or a quote in it
     */
    public function testPlaceNameIsEscaped($look, $place)
    {
        $checkin = new Checkin();
        $checkin->placename = $place;
        $checkin->lat = 51.75;
        $checkin->long = -1.25;
        $checkin->body = 'Coffee';
        $checkin->created = time() - 172800;

        $html = $this->draw('entity/Checkin', ['object' => $checkin], $look);

        // The map script (loaded by its address) is expected; nothing of the place name may be markup
        $withoutMap = preg_replace('~<script src="[^"]*checkin-map\.js(\?v=[0-9a-f]+)?"></script>~', '', $html);
        $this->assertStringNotContainsString('<script', $withoutMap);
        $this->assertStringNotContainsString('<img', $withoutMap);
        $this->assertMarkupIsSafe($withoutMap);
        $this->assertStringContainsString(htmlspecialchars($place), $html, 'The place name should be shown, escaped.');
    }

    /**
     * @dataProvider lookProvider
     *
     * @param string $look The template type to draw in
     */
    public function testOrdinaryPlaceNameIsShown($look)
    {
        $checkin = new Checkin();
        $checkin->placename = 'Fish & Chips';
        $checkin->lat = 51.75;
        $checkin->long = -1.25;
        $checkin->created = time() - 172800;

        $html = $this->draw('entity/Checkin', ['object' => $checkin], $look);

        $this->assertStringContainsString('value="Fish &amp; Chips"', $html);
        $this->assertStringContainsString('Checked into Fish &amp; Chips', $html);
        $this->assertStringContainsString('value="51.75"', $html);
    }
}
