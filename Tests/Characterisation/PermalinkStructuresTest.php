<?php

declare(strict_types=1);

namespace Tests\Characterisation;

/**
 * The addresses of the two other layouts a site could once choose for a post (`/YYYY/MM/<slug>`, `/YYYY/MM/DD/<slug>`) beyond what
 * `Tests\Core\PermalinkStructureTest` holds (a post's own address is sent there for good): a post that is not there and one the viewer may not read are
 * the same answer there, its annotations are sent to theirs, and it takes no write. And the `hub` setting, which is a `Link` of a post's page only when
 * it is set.
 */
final class PermalinkStructuresTest extends PermalinkSiteCase
{
    /** The slug of the seeded article, which was made on 2 March 2026. */
    private const SLUG = 'a-longer-article-about-templates';

    /** This class asserts its answers itself and records none (the site case asks every class for the method). */
    protected function assertRecordedAnswer(string $group, string $case, SiteResponse $response): void
    {
        throw new \LogicException('PermalinkStructuresTest records no answer.');
    }

    private function setHub(string $hub): void
    {
        $this->assertTrue($this->runInSite('$config = \Idno\Core\Idno::site()->config(); $config->hub = ' . $this->literal($hub) . '; $config->save(); return true;'));
    }

    /** Catches: an old address that tells a visitor a private post is there (a redirect to it) where a missing one is gone. */
    public function testAnOldLayoutsAddressOfAPostThatIsNotThereOrHiddenIsGone(): void
    {
        $paths = $this->seedPermalinkContent();
        $slugOf = static fn (string $path): string => substr($path, (int) strrpos($path, '/') + 1);
        foreach (['/2026/03/no-such-post' => 'a post that is not there', '/2026/03/' . $slugOf((string) $paths['bob-owner']) => 'a private post', '/2026/03/02/' . $slugOf((string) $paths['deleted']) => 'a deleted post'] as $path => $what) {
            $answer = $this->site()->request('GET', $path);
            $this->assertSame(410, $answer->status, $what);
            $this->assertNull($answer->header('Location'), $what);
        }
    }

    /** Catches: a link to an old address's annotations that ends on a missing page, or a write that an old address takes. */
    public function testAnOldLayoutsAddressSendsTheAnnotationsToTheirsAndTakesNoWrite(): void
    {
        $this->seedPermalinkContent();
        $post = $this->baseUrl() . '2026/' . self::SLUG;
        $answer = $this->site()->request('GET', '/2026/03/' . self::SLUG . '/annotations/');
        $this->assertSame(301, $answer->status);
        $this->assertSame($post . '/annotations/', $answer->header('Location'));
        $head = $this->site()->request('HEAD', '/2026/03/' . self::SLUG);
        $this->assertSame([301, $post], [$head->status, $head->header('Location')], 'a HEAD');
        $this->assertSame(404, $this->site()->request('POST', '/2026/03/' . self::SLUG)->status, 'a POST');
    }

    /** Catches: a page that names an empty hub (or none) to the readers that follow it, or one that stops naming the hub that is set. */
    public function testAPostsPageNamesTheHubOnlyWhenOneIsSet(): void
    {
        $article = '/' . $this->seedPermalinkContent()['article'];
        $hubs = static fn (SiteResponse $answer): array => array_values(array_filter($answer->lines('link'), static fn (string $line): bool => str_contains($line, 'rel="hub"')));
        $this->setHub('https://hub.example/');
        $this->assertSame(['<https://hub.example/>; rel="hub"'], $hubs($this->site()->request('GET', $article)));
        $this->setHub('');
        foreach (['GET', 'HEAD'] as $method) {
            $answer = $this->site()->request($method, $article);
            $this->assertSame(200, $answer->status, $method);
            $this->assertSame([], $hubs($answer), $method);
            $this->assertStringNotContainsString('rel="hub"', $answer->body, $method);
        }
    }
}
