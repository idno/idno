<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Controller\Profile;

use Idno\Entities\User;
use Idno\Http\Controller\Profile\ProfileKind;
use Idno\Http\Controller\Profile\ProfileKinds;
use Idno\Http\Controller\Profile\Profiles;
use Idno\Templating\TemplateTranslation;
use PHPUnit\Framework\TestCase;

/**
 * The row of kinds of post on a profile: "All" first, then a link for each kind the viewer may read a post of, and the kind being shown whatever its count.
 */
final class ProfileKindsTest extends TestCase
{
    /**
     * The profile's row of kinds, built over a stand-in for the site with the two kinds and the counts given.
     *
     * @param array<string, int> $counts posts the viewer may read, by the first class of a kind
     */
    private function kinds(array $counts): ProfileKinds
    {
        $kinds = [
            new ProfileKind('status-updates', 'Status updates', 'message-square', ['Status', 'Reply']),
            new ProfileKind('photos', 'Photos', 'image', ['Photo']),
        ];
        $profiles = new class($kinds, $counts) extends ProfilesStub {
        };

        return new ProfileKinds($profiles, new class implements TemplateTranslation {
            /** Always answers with the plural form. */
            public function plural(string $singular, string $plural, int $count, array $subs = []): string
            {
                return $plural;
            }

            /** Always answers `en_US`. */
            public function locale(): string
            {
                return 'en_US';
            }

            /** Gives the text back as it is. */
            public function translate(string $text, array $subs = []): string
            {
                return $text;
            }
        });
    }

    /** A member made without running the constructor, so no site is needed. */
    private function user(): User
    {
        return (new \ReflectionClass(User::class))->newInstanceWithoutConstructor();
    }

    /** Catches: a profile that offers a page of a kind the viewer would find empty, or that leaves out the kind a stored reply belongs to. */
    public function testOnlyKindsWithPostsTheViewerMayReadAreLinked(): void
    {
        $links = $this->kinds(['Status' => 3, 'Photo' => 0])->links($this->user());

        $this->assertSame(['All', 'Status updates'], array_map(static fn ($link) => $link->label, $links));
        $this->assertSame('https://example.com/profile/ada', $links[0]->url);
        $this->assertSame('https://example.com/profile/ada/status-updates', $links[1]->url);
        $this->assertTrue($links[0]->active);
    }

    /** Catches: the page being shown missing from its own row, so a visitor cannot tell where they are. */
    public function testTheKindBeingShownIsListedAndMarkedWhateverItsCount(): void
    {
        $links = $this->kinds(['Status' => 0, 'Photo' => 0])->links($this->user(), ['photos']);

        $this->assertSame(['All', 'Photos'], array_map(static fn ($link) => $link->label, $links));
        $this->assertSame([false, true], array_map(static fn ($link) => $link->active, $links));
    }
}

/** A stand-in for the profile service's view of the site: the kinds and the post counts the test gives it, and nothing else. */
abstract class ProfilesStub implements Profiles
{
    /**
     * Keeps the kinds and the counts.
     *
     * @param list<ProfileKind> $kinds The kinds the stand-in offers.
     * @param array<string, int> $counts The posts the viewer may read, by the first class of a kind.
     */
    public function __construct(private array $kinds, private array $counts)
    {
    }

    /** The kinds the test gave the stand-in. */
    public function kinds(): array
    {
        return $this->kinds;
    }

    /** The number of posts the test set for the first class asked for, or zero. */
    public function countPosts(User $user, array $classes): int
    {
        return $this->counts[$classes[0]] ?? 0;
    }

    /** A fixed profile address. */
    public function url(User $user): string
    {
        return 'https://example.com/profile/ada';
    }

    /** Finds no account. */
    public function byHandle(string $handle): ?User
    {
        return null;
    }

    /** Lists no types. */
    public function typesFor(?string $friendly): array
    {
        return [];
    }

    /** Streams no posts. */
    public function stream(User $user, array $types, int $offset): array
    {
        return ['items' => [], 'count' => 0];
    }

    /** An empty title. */
    public function title(User $user): string
    {
        return '';
    }

    /** An empty site title. */
    public function siteTitle(): string
    {
        return '';
    }

    /** Zero: no date. */
    public function updated(User $user): int
    {
        return 0;
    }

    /** An empty handle. */
    public function handle(User $user): string
    {
        return '';
    }

    /** Saves nothing. */
    public function saveFromInput(User $user): bool
    {
        return false;
    }

    /** Does nothing. */
    public function releaseSession(): void
    {
    }

    /** Never lets anyone edit. */
    public function canEdit(User $user): bool
    {
        return false;
    }

    /** An empty referrer. */
    public function referrer(\Idno\Http\Page\PageContext $page): string
    {
        return '';
    }
}
