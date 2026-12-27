<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\IndiePub;

use Idno\Http\Page\PageContext;
use Idno\Http\Page\SitePage;
use IdnoPlugins\IndiePub\Service\MicropubRequest;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Reading a Micropub request: a form post and a JSON post of the same entry give the same properties, and the request's own fields are told apart.
 */
final class MicropubRequestTest extends TestCase
{
    /**
     * Reads a Micropub request that posts the fields as a form.
     *
     * @param array<string, mixed> $fields The form fields posted
     */
    private function form(array $fields): MicropubRequest
    {
        return MicropubRequest::from(new PageContext(Request::create('/micropub/endpoint', 'POST', $fields), new SitePage('Fixture\Page', methods: ['POST'])));
    }

    /**
     * Reads a Micropub request that posts the document as JSON.
     *
     * @param array<string, mixed> $document The document encoded as the body
     * @param string $type The content type the request names
     */
    private function json(array $document, string $type = 'application/json'): MicropubRequest
    {
        $request = Request::create('/micropub/endpoint', 'POST', [], [], [], ['CONTENT_TYPE' => $type], (string) json_encode($document));

        return MicropubRequest::from(new PageContext($request, new SitePage('Fixture\Page', methods: ['POST'])));
    }

    // A client that posts JSON and one that posts a form must make the same entry: a property that reads differently in one of them is a post with a
    // missing title, tag or reply address
    public function testAJsonCreateAndAFormCreateGiveTheSameEntry(): void
    {
        $fromJson = $this->json(['type' => ['h-entry'], 'properties' => [
            'content' => ['Hello'],
            'name' => ['A title'],
            'category' => ['a', 'b'],
            'in-reply-to' => ['https://other.example/post'],
            'visibility' => ['private'],
        ]]);
        $fromForm = $this->form([
            'h' => 'entry',
            'content' => 'Hello',
            'name' => 'A title',
            'category' => ['a', 'b'],
            'in-reply-to' => 'https://other.example/post',
            'visibility' => 'private',
        ]);

        $this->assertTrue($fromJson->json);
        $this->assertFalse($fromForm->json);
        foreach (['type', 'content', 'name', 'categories', 'inReplyTo', 'visibility'] as $property) {
            $this->assertSame($fromForm->$property, $fromJson->$property, $property);
        }
        $this->assertSame('Hello', $fromJson->content);
        $this->assertSame(['a', 'b'], $fromJson->categories);
    }

    // `category[]=...` is how a form says "tags": read as the text "Array", or only its first value, the post loses its tags
    public function testAnArrayPropertyInAFormBodyIsReadAsAList(): void
    {
        $this->assertSame(['one', 'two words'], $this->form(['h' => 'entry', 'category' => ['one', 'two words']])->categories);
        $this->assertSame(['solo'], $this->form(['h' => 'entry', 'category' => ['solo']])->categories);
        $this->assertSame(['solo'], $this->form(['h' => 'entry', 'category' => 'solo'])->categories);
        $this->assertNull($this->form(['h' => 'entry'])->categories);
    }

    // A client that gives one photo, video or audio by its address (a JSON list of one, a bare JSON string, a form `photo=url`) must get a post with the
    // file: read as anything but a list, the address was never fetched and the post failed
    public function testASingleMediaAddressIsAListOfOneWhateverWayItWasSent(): void
    {
        $url = 'https://media.example/a.jpg';

        $this->assertSame([$url], $this->json(['type' => ['h-entry'], 'properties' => ['photo' => [$url]]])->photo);
        $this->assertSame([$url], $this->json(['type' => ['h-entry'], 'properties' => ['photo' => $url]])->photo);
        $this->assertSame([$url], $this->json(['type' => ['h-entry'], 'properties' => ['photo' => [['value' => $url, 'alt' => 'A picture']]]])->photo);
        $this->assertSame([$url], $this->form(['h' => 'entry', 'photo' => $url])->photo);
        $this->assertSame([$url, 'https://media.example/b.jpg'], $this->form(['h' => 'entry', 'photo' => [$url, 'https://media.example/b.jpg']])->photo);
        $this->assertSame(['https://media.example/c.mp4'], $this->json(['type' => ['h-entry'], 'properties' => ['video' => ['https://media.example/c.mp4']]])->video);
        $this->assertSame(['https://media.example/d.mp3'], $this->form(['h' => 'entry', 'audio' => 'https://media.example/d.mp3'])->audio);
        $this->assertSame([], $this->form(['h' => 'entry'])->photo);
    }

    // Many HTTP libraries send `application/json; charset=utf-8`: read as a form, every property was lost and the post was empty or refused
    public function testAJsonDocumentWithAParameterOnItsMediaTypeIsStillJson(): void
    {
        $request = $this->json(['type' => ['h-entry'], 'properties' => ['content' => ['Hello'], 'name' => ['Title']]], 'application/json; charset=utf-8');

        $this->assertTrue($request->json);
        $this->assertSame('Hello', $request->content);
        $this->assertSame('Title', $request->name);
        $this->assertTrue($this->json(['type' => ['h-entry']], 'Application/JSON')->json);
        $this->assertFalse($this->json(['type' => ['h-entry']], 'application/jsonx')->json);
    }

    // Clients delete with `{"action": "delete", "url": ...}`: read as a create, it made a post instead of deleting one
    public function testAJsonDocumentsActionAndUrlAreRead(): void
    {
        $delete = $this->json(['action' => 'delete', 'url' => 'https://example.com/view/1']);
        $this->assertSame('delete', $delete->action);
        $this->assertSame('https://example.com/view/1', $delete->url);

        $this->assertSame('update', $this->json(['action' => 'update', 'url' => 'https://example.com/view/1'])->action);
        $this->assertNull($this->json(['type' => ['h-entry'], 'properties' => ['content' => ['Hi']]])->action);
        $this->assertSame('delete', $this->form(['action' => 'delete', 'url' => 'https://example.com/view/1'])->action);
        $this->assertSame('https://example.com/view/1', $this->form(['action' => 'delete', 'url' => 'https://example.com/view/1'])->url);
    }
}
