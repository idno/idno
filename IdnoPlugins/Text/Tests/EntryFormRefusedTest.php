<?php

declare(strict_types=1);

namespace IdnoPlugins\Text\Tests;

use Tests\Support\PostsFiles;
use Tests\Support\PrivateSiteTestCase;

/**
 * An article that cannot be saved (it has no body) is the form again at 400 with the title and subtitle that were typed, and stores no post, so
 * sending the form again does not leave two.
 */
final class EntryFormRefusedTest extends PrivateSiteTestCase
{
    use PostsFiles;

    // The form came back blank (the words were copied into the post only once the body was known to be there)
    public function testAnArticleWithNoBodyIsTheFormAgainWithWhatWasTypedAndStoresNothing(): void
    {
        $cookie = $this->registerUser('ada');

        $response = $this->postFiles($cookie, 'entry/edit/', ['title' => 'My typed title', 'subtitle' => 'My typed subtitle', 'body' => ''], []);

        $this->assertSame(400, $response->status, $this->serverLog());
        $this->assertStringContainsString('value="My typed title"', $response->body);
        $this->assertStringContainsString('value="My typed subtitle"', $response->body);
        $this->assertStringContainsString('idno-message', $response->body, 'the member is told why');
        $this->assertSame(0, (int) $this->runInSite('return count(\IdnoPlugins\Text\Entry::get([], [], 50) ?: []);'), 'no post was made');
    }
}
