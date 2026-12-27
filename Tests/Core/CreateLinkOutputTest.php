<?php

namespace Tests\Core;

use Idno\Core\Idno;

/**
 * Actions::createLink() draws forms/link: a link that submits a hidden form. Its address,
 * class, title and confirmation text are printed escaped (no current caller passes a value
 * that a member or a remote site controls, the settings page that passes the request's own
 * address aside); its label is markup by design and is printed as given.
 */
class CreateLinkOutputTest extends \Tests\IdnoTestCase
{

    private $previousTemplateType;
    private $previousPage;

    /** Remembers the template type and the current page, and makes the current page a bare one, as the link form template expects. */
    public function setUp(): void
    {
        $this->previousTemplateType = Idno::site()->template()->getTemplateType();
        $this->previousPage = Idno::site()->currentPage();
        // forms/link looks at the current page
        Idno::site()->setCurrentPage(new \Idno\Legacy\BarePage());
    }

    /** Puts back the template type and the current page and empties the extra form data. */
    public function tearDown(): void
    {
        Idno::site()->template()->setTemplateType($this->previousTemplateType);
        Idno::site()->setCurrentPage($this->previousPage ?: new \Idno\Legacy\BarePage());
        Idno::site()->template()->extendTemplateWithContent('shell/form-data', '');
    }

    /** The two looks: the template type that draws the link. */
    public static function lookProvider(): array
    {
        return [
            'Idno 2026' => ['default'],
            // What a feed or a mail draws: the `classic` templates, reached by the rss type's fallback (never selected)
            'classic, through the rss chain' => ['rss'],
        ];
    }

    /**
     * Draws a link that submits a hidden form, in a template type.
     *
     * @param string $look The template type to draw in.
     * @param string $url The address the link goes to.
     * @param string $label The link's label, which is markup.
     * @param array<string, mixed> $options The link's options: method, class, title, confirm, confirm-text.
     * @return string The HTML drawn.
     */
    private function link(string $look, string $url, string $label, array $options): string
    {
        Idno::site()->template()->setTemplateType($look);

        return Idno::site()->actions()->createLink($url, $label, ['a' => 'b'], $options);
    }

    /**
     * Parses a piece of HTML into a document.
     *
     * @param string $html The markup to parse.
     * @return \DOMDocument The parsed document.
     */
    private function parse(string $html): \DOMDocument
    {
        $doc = new \DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();

        return $doc;
    }

    /**
     * The hidden form of a link that was just drawn: forms/link hands it to the shell
     * (shell/form-data), and the link names it in data-form-id.
     */
    private function formOf(string $html): ?\DOMElement
    {
        $a = $this->parse($html)->getElementsByTagName('a')->item(0);
        $id = $a ? $a->getAttribute('data-form-id') : '';
        if ($id === '') {
            return null;
        }
        foreach ($this->parse((string) Idno::site()->template()->draw('shell/form-data'))->getElementsByTagName('form') as $form) {
            if ($form->getAttribute('id') === $id) {
                return $form;
            }
        }

        return null;
    }

    /**
     * The link is drawn as a form sent as POST, whatever method it asks for.
     *
     * A browser sends a form whose method is PUT or DELETE as a GET, with the form token and the
     * data in the address: the page would not act and the token would leak into logs. Whatever
     * method a caller names, the form that holds the token is a POST.
     *
     * @dataProvider lookProvider
     * @param string $look The template type the annotations are drawn in.
     */
    public function testFormWithTheTokenIsSentAsPostWhateverMethodIsAskedFor($look)
    {
        foreach (['POST', 'PUT', 'DELETE', 'put', 'PATCH', 'nonsense', ''] as $method) {
            $form = $this->formOf($this->link($look, 'https://example.com/thing/1', 'Go', ['method' => $method]));

            $this->assertNotNull($form, "No form was drawn for the method '$method'.");
            $this->assertSame('post', strtolower($form->getAttribute('method')), "Method asked for: '$method'.");
        }
    }

    /**
     * A link asked for as GET is a plain link that carries no token and no form.
     *
     * A link asked for as GET changes nothing, so it is a plain link: no form, no form token,
     * and no data that a GET form would put into the address.
     *
     * @dataProvider lookProvider
     * @param string $look The template type the annotations are drawn in.
     */
    public function testGetLinkIsAPlainLinkThatCarriesNoToken($look)
    {
        $before = (string) Idno::site()->template()->draw('shell/form-data');
        $html = $this->link($look, 'https://example.com/thing/1?a=1', 'Go', ['method' => 'get', 'class' => 'plain']);

        $this->assertSame($before, (string) Idno::site()->template()->draw('shell/form-data'), 'A GET link adds no form to the page.');
        $a = $this->parse($html)->getElementsByTagName('a')->item(0);
        $this->assertSame('https://example.com/thing/1?a=1', $a->getAttribute('href'));
        $this->assertFalse($a->hasAttribute('data-form-id'));
        $this->assertFalse($a->hasAttribute('onclick'), 'Nothing stops the browser from following the link.');

        $a = $this->parse($this->link($look, 'https://example.com/thing/1', 'Go', ['method' => 'GET', 'confirm' => true, 'confirm-text' => 'Sure?']))->getElementsByTagName('a')->item(0);
        $this->assertMatchesRegularExpression('/^return confirm\(["\']Sure\?["\']\);$/', trim($a->getAttribute('onclick')));
    }

    /**
     * A hostile class, title and confirmation text stay inside their attributes.
     *
     * @dataProvider lookProvider
     * @param string $look The template type the annotations are drawn in.
     */
    public function testHostileClassTitleAndConfirmationTextStayInTheirAttributes($look)
    {
        $evil = 'x" onmouseover="alert(1)" data-x="';
        $html = $this->link($look, 'https://example.com/delete/1', 'Delete', [
            'method'       => 'POST',
            'class'        => $evil,
            'title'        => $evil,
            'confirm'      => true,
            'confirm-text' => "It's \"risky\"</script><img src=x onerror=alert(2)>\n",
        ]);

        $anchors = $this->parse($html)->getElementsByTagName('a');
        $this->assertSame(1, $anchors->length);
        $a = $anchors->item(0);
        $names = [];
        foreach ($a->attributes as $attribute) {
            $names[] = $attribute->nodeName;
        }
        sort($names);
        $this->assertSame(['class', 'data-form-id', 'href', 'onclick', 'title'], $names, 'Unexpected attributes in: ' . $html);
        $this->assertSame($evil, $a->getAttribute('class'));
        $this->assertSame($evil, $a->getAttribute('title'));
        $this->assertSame(0, $this->parse($html)->getElementsByTagName('img')->length);

        // The confirmation text is one JavaScript string: the handler parses as it should
        $this->assertMatchesRegularExpression('/^if \(confirm\(\'(?:[^\'\\\\]|\\\\.)*\'\)\) \{ /', $a->getAttribute('onclick'));
    }

    /**
     * A hostile address is escaped or refused.
     *
     * @dataProvider lookProvider
     * @param string $look The template type the annotations are drawn in.
     */
    public function testHostileAddressIsEscapedOrRefused($look)
    {
        foreach (['https://example.com/a"onmouseover="alert(1)', 'javascript:alert(1)', 'https://example.com/"><img src=x onerror=alert(1)>'] as $url) {
            $html = $this->link($look, $url, 'Go', ['method' => 'POST']);
            $doc = $this->parse($html);

            $this->assertSame(0, $doc->getElementsByTagName('img')->length, "Element injected by $url");
            $a = $doc->getElementsByTagName('a')->item(0);
            foreach ($a->attributes as $attribute) {
                $this->assertStringStartsNotWith('on' . 'mouseover', $attribute->nodeName);
            }
            $this->assertStringNotContainsStringIgnoringCase('javascript:', $a->getAttribute('href'));
            $form = $doc->getElementsByTagName('form')->item(0);
            if ($form) {
                $this->assertStringNotContainsStringIgnoringCase('javascript:', $form->getAttribute('action'));
            }
        }
    }

    /**
     * An ordinary link keeps its attributes, and its label is printed as markup.
     *
     * @dataProvider lookProvider
     * @param string $look The template type the annotations are drawn in.
     */
    public function testOrdinaryLinkWorksAndLabelIsMarkup($look)
    {
        $html = $this->link($look, 'https://example.com/delete/1?a=1&b=2', '<i class="fa fa-trash-o"></i> Delete', [
            'method'       => 'POST',
            'class'        => 'edit edit-delete',
            'title'        => 'Delete this',
            'confirm'      => true,
            'confirm-text' => 'Are you sure?',
        ]);

        $a = $this->parse($html)->getElementsByTagName('a')->item(0);
        $this->assertSame('https://example.com/delete/1?a=1&b=2', $a->getAttribute('href'));
        $this->assertSame('edit edit-delete', $a->getAttribute('class'));
        $this->assertSame('Delete this', $a->getAttribute('title'));
        $this->assertStringContainsString('confirm(\'Are you sure?\')', $a->getAttribute('onclick'));
        $this->assertSame(1, $a->getElementsByTagName('i')->length, 'The label is markup.');
    }

    /**
     * A relative address is kept and an address with another scheme is refused.
     *
     * @dataProvider lookProvider
     * @param string $look The template type the annotations are drawn in.
     */
    public function testARelativeAddressIsKeptAndAnotherSchemeIsRefused($look)
    {
        $a = $this->parse($this->link($look, '/account/settings?a=1&b=2', 'Go', ['method' => 'POST']))->getElementsByTagName('a')->item(0);
        $this->assertSame('/account/settings?a=1&b=2', $a->getAttribute('href'));

        $a = $this->parse($this->link($look, 'mailto:a@b.example', 'Go', ['method' => 'POST']))->getElementsByTagName('a')->item(0);
        $this->assertSame('', $a->getAttribute('href'));
    }

    public function testLinkUrlRule()
    {
        foreach (['https://a.example/x' => 'https://a.example/x', '/x/y?a=1' => '/x/y?a=1', 'x/y' => 'x/y', '' => '', 'javascript:alert(1)' => '', '//a.example/"x' => '', '/x"y' => '', '/\\evil.example' => ''] as $in => $out) {
            $this->assertSame($out, \Idno\Core\UrlValidator::linkUrl($in), $in);
        }
        $this->assertSame('', \Idno\Core\UrlValidator::linkUrl(null));
    }
}
