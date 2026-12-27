<?php

namespace Tests\Core;

use Idno\Core\Idno;

/**
 * What a feed draws for the tags of a post is text: a tag sent with markup must not become an element in an RSS item,
 * a JSON Feed, an ActivityPub object or a KML placemark, which other servers and feed readers show.
 */
class TagOutputTest extends \Tests\IdnoTestCase
{
    private $previousTemplateType;

    /**
     * Keeps the template type the site is using, to put back after the test.
     */
    public function setUp(): void
    {
        $this->previousTemplateType = Idno::site()->template()->getTemplateType();
    }

    /**
     * Puts the site's template type back.
     */
    public function tearDown(): void
    {
        Idno::site()->template()->setTemplateType($this->previousTemplateType);
    }

    /**
     * Draws the tag output template for some tags, in the given template type.
     *
     * @param mixed $tags The tags to draw: a string or a list that may hold anything a stored post could.
     * @param string $type The template type to draw in, such as default or rss.
     * @return string The drawn markup.
     */
    private function draw(mixed $tags, string $type): string
    {
        $t = Idno::site()->template();
        $t->setTemplateType($type);
        $html = $t->__(['tags' => $tags])->draw('forms/output/tags');
        unset($t->vars['tags']);

        return $html;
    }

    /**
     * The template types the feeds are drawn in.
     *
     * @return array<string, array{string}> Each case is a template type: the default and the rss chain.
     */
    public static function looks(): array
    {
        return ['Idno 2026' => ['default'], 'classic, through the rss chain' => ['rss']];
    }

    /** @dataProvider looks */
    /**
     * Tags that carry markup are drawn as text, in each template type.
     *
     * @dataProvider looks
     */
    public function testTheFeedPrintsATagAsText(string $type): void
    {
        $canary = '"><x-canary a="1">x</x-canary><b>';
        foreach ([$canary, [$canary, 'ok']] as $hostile) {
            $html = $this->draw($hostile, $type);

            $doc = \Dom\HTMLDocument::createFromString('<div id="r">' . $html . '</div>', LIBXML_NOERROR);
            $this->assertSame(0, $doc->getElementsByTagName('x-canary')->length, $html);
            foreach ($doc->getElementById('r')->getElementsByTagName('a') as $a) {
                $this->assertSame(['class', 'href', 'rel'], (static function () use ($a): array { $names = array_map(static fn ($attr) => $attr->name, iterator_to_array($a->attributes)); sort($names); return array_values($names);
                })(), $html);
            }
        }
    }

    /** A post stored earlier whose tags hold a nested list or an h-card draws as text and never raises, in the page and in a feed. */
    public function testATagListThatHoldsAListDoesNotBreakAPageOrAFeed(): void
    {
        foreach (['default', 'rss'] as $type) {
            $html = $this->draw(['ok', ['nested'], ['properties' => ['name' => ['x']]], '<b>bold</b>'], $type);

            $this->assertStringContainsString('>ok<', $html, $type);
            $this->assertStringContainsString('&lt;b&gt;bold&lt;/b&gt;', $html, $type);
            $this->assertStringNotContainsString('Array', $html, $type);
        }
    }
}
