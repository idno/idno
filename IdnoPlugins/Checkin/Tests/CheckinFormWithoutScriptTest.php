<?php

declare(strict_types=1);

namespace IdnoPlugins\Checkin\Tests;

use Dom\HTMLDocument;
use Tests\Support\PrivateSiteTestCase;

/**
 * The check-in form works with no script at all: the place, address and position are fields a member sees and fills in at once (the form once hid them
 * behind a waiting message that only a script could take away, and the script never ran in the built-in look, so nobody could check in), and a check-in
 * made with nothing but those fields is saved. The look's styles are classes, never inline `style` attributes.
 */
final class CheckinFormWithoutScriptTest extends PrivateSiteTestCase
{
    // Catches: a form whose fields are hidden, or are hidden inputs the member cannot type in, until a script runs
    public function testThePlaceAddressAndPositionAreFieldsTheMemberSeesAtOnce(): void
    {
        $cookie = $this->registerUser('ada');

        $page = $this->site()->request('GET', 'checkin/edit/', ['Cookie' => $cookie]);

        $this->assertSame(200, $page->status, $this->serverLog());
        $document = HTMLDocument::createFromString($page->body, LIBXML_NOERROR);
        foreach (['placename', 'user_address', 'lat', 'long'] as $id) {
            $field = $document->getElementById($id);
            $this->assertNotNull($field, $id . ' is on the form');
            $this->assertNotSame('hidden', strtolower((string) $field->getAttribute('type')), $id . ' is a field the member can type in');
            for ($ancestor = $field; $ancestor !== null && $ancestor->nodeType === 1; $ancestor = $ancestor->parentNode) {
                $this->assertFalse($ancestor->hasAttribute('hidden'), $id . ' is not inside anything hidden');
                $this->assertFalse($ancestor->hasAttribute('style'), $id . ' is not inside anything styled inline');
            }
        }
        $this->assertSame(0, $document->getElementById('geofields')->getElementsByTagName('*')->length > 0 ? count(array_filter(iterator_to_array($document->getElementById('geofields')->getElementsByTagName('*')), static fn ($element): bool => $element->hasAttribute('style'))) : 0, 'no inline style in the place fields');
    }

    // Catches: a member with no script (or a browser that refuses location) who types the place and position being unable to save a check-in
    public function testACheckinMadeWithOnlyTheTypedFieldsIsSaved(): void
    {
        $cookie = $this->registerUser('ada');
        $token = $this->tokenFrom($cookie);

        $answer = $this->site()->request('POST', 'checkin/edit/', ['Cookie' => $cookie], ['__bTk' => $token, 'placename' => 'The Cafe', 'user_address' => '2 Cafe Road', 'lat' => '51.5033', 'long' => '-0.1195', 'body' => 'Coffee', 'publish_status' => 'published']);

        $this->assertSame(302, $answer->status, $this->serverLog());
        $this->assertSame('1', (string) $this->runInSite('return count(\IdnoPlugins\Checkin\Checkin::get([], [], 5) ?: []) === 1 ? "1" : "0";'));
    }

    private function tokenFrom(string $cookie): string
    {
        $form = $this->site()->request('GET', 'checkin/edit/', ['Cookie' => $cookie]);
        $this->assertSame(1, preg_match('/name="__bTk" value="([0-9a-f]{64})"/', $form->body, $m));

        return $m[1];
    }
}
