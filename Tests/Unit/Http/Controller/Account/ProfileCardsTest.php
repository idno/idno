<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Controller\Account;

use Idno\Http\Controller\Account\ProfileCards;
use PHPUnit\Framework\TestCase;

/**
 * Which people the follow bookmarklet offers for a page: every person marked up, wherever on the page, once each.
 */
final class ProfileCardsTest extends TestCase
{
    /** @return array<string, mixed> */
    /**
     * A parsed h-card with a name and some profile addresses.
     *
     * @param string $name The person's name.
     * @param string ...$urls The addresses of the person's profiles.
     * @return array<string, mixed> The card as the microformats parser gives it.
     */
    private static function card(string $name, string ...$urls): array
    {
        return ['type' => ['h-card'], 'properties' => ['name' => [$name], 'url' => $urls]];
    }

    /** Catches: a person marked up inside a post (a reply's author, a feed entry) being missed, so the member is offered nobody on a blog's front page. */
    public function testAPersonInsideAnotherItemIsFound(): void
    {
        $items = [['type' => ['h-feed'], 'properties' => [], 'children' => [['type' => ['h-entry'], 'children' => [self::card('Deep Person', 'https://deep.example/')]], self::card('Top Person', 'https://top.example/')]]];

        $names = array_map(static fn (array $c): string => $c['properties']['name'][0], ProfileCards::in($items));

        $this->assertSame(['Deep Person', 'Top Person'], $names);
    }

    /** Catches: the same person offered twice because the page links them in the byline and the sidebar. */
    public function testAPersonWhoseProfileIsListedTwiceIsOfferedOnce(): void
    {
        $cards = ProfileCards::in([self::card('First', 'https://a.example/'), self::card('First Again', 'https://a.example/'), self::card('Second', 'https://b.example/')]);

        $this->assertSame(['First', 'Second'], array_map(static fn (array $c): string => $c['properties']['name'][0], $cards));
    }

    /** Catches: a card with no profile address, or items that are not cards, ending the member's request in an error: another site's markup is never trusted to be complete. */
    public function testIncompleteMarkupIsSkippedOrKept(): void
    {
        $cards = ProfileCards::in([['type' => ['h-card']], ['type' => 'h-card'], 'text', ['properties' => []]]);

        $this->assertCount(1, $cards, 'the card with no address is kept, once; what is not a card is not');
    }

    /** Catches: a remote page nesting a microformat in a card's url, name or photo making the card template print an array (a warning, a mailed failure under pedantic mode). */
    public function testAValueThatIsANestedItemIsReducedToText(): void
    {
        $card = ['type' => ['h-card'], 'properties' => [
            'name' => [['type' => ['h-card'], 'value' => 'Nested Name', 'properties' => []]],
            'url' => [['type' => ['h-card'], 'properties' => ['url' => ['https://nested.example/']]], 'https://plain.example/'],
            'photo' => [['value' => 'https://img.example/a.png', 'alt' => 'me']],
            'email' => [['type' => ['h-card'], 'properties' => ['name' => [['x']]]]],
        ]];

        $properties = ProfileCards::in([$card])[0]['properties'];

        $this->assertSame(['Nested Name'], $properties['name']);
        $this->assertSame(['https://nested.example/', 'https://plain.example/'], $properties['url']);
        $this->assertSame(['https://img.example/a.png'], $properties['photo']);
        $this->assertSame([''], $properties['email']);
    }
}
