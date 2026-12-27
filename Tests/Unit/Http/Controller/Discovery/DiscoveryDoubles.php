<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Controller\Discovery;

use Idno\Http\Controller\Discovery\MentionCandidates;
use Idno\Http\Controller\Discovery\SiteIcons;
use Idno\Http\Controller\Discovery\WebfingerDirectory;
use Idno\Http\Page\DrawnPage;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageDrawer;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SitePage;
use Idno\Templating\TemplateTranslation;
use Symfony\Component\HttpFoundation\Request;

/**
 * The doubles the discovery services' tests share: a drawer that records what is drawn, and a `PageRenderer` over it.
 */
final class DiscoveryDoubles
{
    /** A new drawer that records what is drawn. */
    public static function drawer(): RecordingDrawer
    {
        return new RecordingDrawer();
    }

    /** A translation that answers in English and fills in the counts, not the values. */
    public static function translation(): TemplateTranslation
    {
        return new class implements TemplateTranslation {
            /** The English rule, the count alone when no values are given. */
            public function plural(string $singular, string $plural, int $count, array $subs = []): string
            {
                return vsprintf($count === 1 || $count === -1 ? $singular : $plural, $subs === [] ? [$count] : $subs);
            }

            /** The locale is American English. */
            public function locale(): string
            {
                return 'en_US';
            }

            /** Gives the text back as it is. */
            public function translate(string $text, array $subs = []): string
            {
                return $text;
            }
        };
    }

    /** A page renderer over the drawer, with the English translation. */
    public static function renderer(PageDrawer $drawer): PageRenderer
    {
        return new PageRenderer($drawer, self::translation());
    }

    /** The context of a GET request to the address, with the given server variables, for a fixture page. */
    public static function context(string $uri = '/', array $server = []): PageContext
    {
        return new PageContext(Request::create($uri, 'GET', [], [], [], $server), new SitePage('Fixture\Page'));
    }
}

/** Records the templates and pages drawn, and answers with plain text: a bracketed name for a template, a bare HTML wrapper for a page. */
final class RecordingDrawer implements PageDrawer
{
    /** @var list<array{0: string, 1: array<string, mixed>}> */
    public array $templates = [];

    /** @var list<array{0: array<string, mixed>, 1: int, 2: string}> */
    public array $pages = [];

    /** The default template type. */
    public function templateType(): string
    {
        return 'default';
    }

    /** The request is never an API request. */
    public function isApiRequest(): bool
    {
        return false;
    }

    /** Closes no session. */
    public function finishSession(): void
    {
    }

    /** No trace of a forward. */
    public function forwardTrace(?array $frames): ?string
    {
        return null;
    }

    /** A fixed site address. */
    public function displayUrl(): string
    {
        return 'https://example.com/';
    }

    /** The address, unchanged. */
    public function urlWithVar(string $name, string $value, string $url): string
    {
        return $url;
    }

    /** Records the template and its variables, and draws the name in brackets (a robots file for `txt/robots`). */
    public function drawTemplate(string $name, array $vars): string
    {
        $this->templates[] = [$name, $vars];

        return $name === 'txt/robots' ? "User-agent: *\nDisallow:\n" : '[' . $name . ']';
    }

    /** Records the variables, status and shell, and draws the body in a bare HTML wrapper with a cross-origin header. */
    public function drawPage(array $vars, int $status, string $shell = 'shell'): DrawnPage
    {
        $this->pages[] = [$vars, $status, $shell];

        return new DrawnPage('<html>' . ($vars['body'] ?? '') . '</html>', [['Access-Control-Allow-Origin', '*']], null);
    }
}

/** Site icons that are fixed: the default sizes on the example host, a fixed title, and the display address given. */
final class FixedIcons implements SiteIcons
{
    /** Sets the display address. */
    public function __construct(private readonly string $display = 'https://example.com/')
    {
    }

    /** Default icons for each size. */
    public function icons(): array
    {
        $defaults = [];
        foreach (['36', '48', '72', '96', '144', '192'] as $size) {
            $defaults['default_' . $size] = 'https://example.com/static/logo_' . $size . '.png';
        }

        return ['defaults' => $defaults];
    }

    /** A fixed title with quote characters in it. */
    public function title(): string
    {
        return 'Ada\'s "site"';
    }

    /** The display address the double was given. */
    public function displayUrl(): string
    {
        return $this->display;
    }
}

/** A WebFinger directory that records what it was asked and answers from the list it was given. */
final class FixedDirectory implements WebfingerDirectory
{
    /** @var list<string> */
    public array $asked = [];

    /**
     * @param array<string, array{aliases: list<string>, links: array<mixed>}> $known by resource
     */
    public function __construct(private readonly array $known)
    {
    }

    /** Records the resource and answers with what the list holds for it, or null. */
    public function find(string $resource): ?array
    {
        $this->asked[] = $resource;

        return $this->known[$resource] ?? null;
    }
}

/** Mention candidates that record the name typed and always offer one member. */
final class FixedCandidates implements MentionCandidates
{
    /** @var list<string> */
    public array $asked = [];

    /** Records the name typed and offers the same one member. */
    public function candidates(string $username): array
    {
        $this->asked[] = $username;

        return [['username' => 'ada', 'name' => 'Ada L', 'image' => 'https://example.com/a.png']];
    }
}
