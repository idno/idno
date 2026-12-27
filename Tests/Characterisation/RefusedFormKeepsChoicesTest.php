<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Dom\HTMLDocument;
use Tests\Support\PostsFiles;
use Tests\Support\PrivateSiteTestCase;

/**
 * A form that cannot be saved comes back at 400 with what the member chose and typed: the ACCESS above all (a member who chose Private and sees Public
 * may publish in public what they meant to keep private) and every text field, whichever content type it is. And what they typed is escaped where it is
 * drawn again: a value that ends an attribute starts no element and no attribute. Each type is sent a form it refuses (no body, no file, no address,
 * no position, no answer), with a stored-nowhere check: the refusal makes no post.
 */
final class RefusedFormKeepsChoicesTest extends PrivateSiteTestCase
{
    use PostsFiles;

    private const CANARY = "\"><x-canary a='1";

    /** @return iterable<string, array{string, array<string, string>}> path => fields */
    public static function refusedForms(): iterable
    {
        $canary = self::CANARY;
        // (an address with a quote in it that is still a web address: the one field of a refused status update that is drawn again)
        yield 'status update' => ['status/edit/', ['body' => '', 'inreplyto[]' => "https://example.org/reply?x=1'a='1", 'tags' => $canary]];
        yield 'article' => ['entry/edit/', ['title' => $canary, 'subtitle' => $canary, 'body' => '', 'inreplyto[]' => 'https://example.org/reply?x=1', 'tags' => $canary]];
        yield 'photo' => ['photo/edit/', ['title' => $canary, 'body' => $canary, 'tags' => $canary]];
        yield 'audio or video' => ['media/edit/', ['title' => $canary, 'body' => $canary, 'tags' => $canary]];
        yield 'bookmark' => ['like/edit/', ['body' => 'not an address ' . $canary, 'title' => $canary, 'description' => $canary, 'tags' => $canary]];
        yield 'check-in' => ['checkin/edit/', ['lat' => '91', 'long' => '0', 'placename' => $canary, 'user_address' => $canary, 'body' => $canary, 'tags' => $canary]];
        yield 'event' => ['event/edit/', ['title' => $canary, 'summary' => $canary, 'location' => $canary, 'starttime' => $canary, 'endtime' => $canary, 'body' => '', 'tags' => $canary]];
        yield 'RSVP' => ['rsvp/edit/', ['rsvp' => '', 'body' => $canary, 'inreplyto' => 'https://example.org/event']];
    }

    /**
     * Asserts that a refused form of each content type is drawn again with the chosen access and what was typed, and makes no post.
     *
     * @dataProvider refusedForms
     *
     * @param array<string, string> $fields The form fields the refused request posts, with the values the form is expected to print again
     */
    public function testARefusedFormKeepsTheChosenAccessAndWhatWasTyped(string $path, array $fields): void
    {
        $cookie = $this->registerUser('ada');
        $before = (string) $this->runInSite('return (string) count(\Idno\Common\Entity::get([], [], 500) ?: []);');

        $response = $this->postFiles($cookie, $path, $fields + ['access' => 'SITE'], []);

        $this->assertSame(400, $response->status, $path . ': ' . $this->serverLog());
        // (the RSVP's form has no access control: an answer to an event is as public as the event)
        if ($path !== 'rsvp/edit/') {
            $this->assertMatchesRegularExpression('~name="access"[^>]*value="SITE"|value="SITE"[^>]*name="access"~', $response->body, $path . ': the form is Public again');
        }
        $this->assertSame($before, (string) $this->runInSite('return (string) count(\Idno\Common\Entity::get([], [], 500) ?: []);'), $path . ': a refusal makes no post');
        // (the RSVP's words are purified rich text, which drops the element: its typed event address is what comes back)
        // (a status update refused for want of words has only its reply address)
        $needle = match ($path) {
            'rsvp/edit/' => 'https://example.org/event',
            'status/edit/' => 'https://example.org/reply?x=1',
            default => '&lt;x-canary',
        };
        $this->assertStringContainsString($needle, $response->body, $path . ': what was typed is back in the form');
        $this->assertSame([], $this->canariesIn($response->body), $path . ': what was typed starts no element or attribute');
        // a reply address typed into the form is back in it (a member who chose Members only and gave one saw the form again with neither)
        if (isset($fields['inreplyto[]'])) {
            $this->assertStringContainsString('https://example.org/reply?x=1', $response->body, $path . ': the reply address is back in the form');
        }
    }

    /**
     * Catches: `access[]=x` (or any text field sent as a list) putting an array on the post, so the form drawn again prints "Array" or fails with a server error
     * where the field should simply be empty.
     *
     * @dataProvider refusedForms
     *
     * @param array<string, string> $fields The form fields the refused request posts, whose names are each sent again as a list
     */
    public function testAFieldSentAsAListIsAnEmptyFieldOnARefusedForm(string $path, array $fields): void
    {
        $cookie = $this->registerUser('ada');
        $lists = ['access[]' => 'x'];
        foreach (array_keys($fields) as $name) {
            if ($name !== 'tags' && !str_ends_with($name, '[]')) {
                $lists[$name . '[]'] = 'x';
            }
        }

        $response = $this->postFiles($cookie, $path, ['rsvp' => '', 'lat' => '', 'long' => ''] + $lists, []);

        $this->assertSame(400, $response->status, $path . ': ' . $this->serverLog());
        $this->assertDoesNotMatchRegularExpression('~value="Array"|>Array<~', $response->body, $path . ': a list is not printed as "Array"');
    }

    /**
     * Finds what the canary text started in a page: an element of its own or an attribute it opened.
     *
     * @return list<string> One line for each canary element or attribute found; empty when the text stayed inert
     */
    private function canariesIn(string $html): array
    {
        $found = [];
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        foreach ($document->getElementsByTagName('x-canary') as $unused) {
            $found[] = 'an <x-canary> element';
        }
        foreach ($document->getElementsByTagName('*') as $element) {
            foreach ($element->attributes as $attribute) {
                if (preg_match('/canary|^1$|^a$/i', $attribute->name) === 1) {
                    $found[] = 'an attribute ' . $attribute->name . ' on <' . strtolower($element->tagName) . '>';
                }
            }
        }

        return $found;
    }
}
