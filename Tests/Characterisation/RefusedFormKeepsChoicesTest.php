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
        yield 'status update' => ['status/edit/', ['body' => '', 'inreplyto[]' => 'https://example.org/' . $canary, 'tags' => $canary]];
        yield 'article' => ['entry/edit/', ['title' => $canary, 'subtitle' => $canary, 'body' => '', 'inreplyto[]' => 'https://example.org/' . $canary, 'tags' => $canary]];
        yield 'photo' => ['photo/edit/', ['title' => $canary, 'body' => $canary, 'tags' => $canary]];
        yield 'audio or video' => ['media/edit/', ['title' => $canary, 'body' => $canary, 'tags' => $canary]];
        yield 'bookmark' => ['like/edit/', ['body' => 'not an address ' . $canary, 'title' => $canary, 'description' => $canary, 'tags' => $canary]];
        yield 'check-in' => ['checkin/edit/', ['lat' => '', 'long' => '', 'placename' => $canary, 'user_address' => $canary, 'body' => $canary, 'tags' => $canary]];
        yield 'event' => ['event/edit/', ['title' => $canary, 'summary' => $canary, 'location' => $canary, 'starttime' => $canary, 'endtime' => $canary, 'body' => '', 'tags' => $canary]];
        yield 'RSVP' => ['rsvp/edit/', ['rsvp' => '', 'body' => $canary, 'inreplyto' => 'https://example.org/event']];
    }

    /**
     * @dataProvider refusedForms
     *
     * @param array<string, string> $fields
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
        $this->assertStringContainsString($path === 'rsvp/edit/' ? 'https://example.org/event' : '&lt;x-canary', $response->body, $path . ': what was typed is back in the form');
        $this->assertSame([], $this->canariesIn($response->body), $path . ': what was typed starts no element or attribute');
    }

    /** @return list<string> */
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
