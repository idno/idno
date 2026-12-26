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
    /** @param array<string, int> $counts posts the viewer may read, by the first class of a kind */
    private function kinds(array $counts): ProfileKinds
    {
        $kinds = [
            new ProfileKind('status-updates', 'Status updates', 'message-square', ['Status', 'Reply']),
            new ProfileKind('photos', 'Photos', 'image', ['Photo']),
        ];
        $profiles = new class($kinds, $counts) extends ProfilesStub {
        };

        return new ProfileKinds($profiles, new class implements TemplateTranslation {
            public function plural(string $singular, string $plural, int $count, array $subs = []): string
            {
                return $plural;
            }

            public function locale(): string
            {
                return 'en_US';
            }

            public function translate(string $text, array $subs = []): string
            {
                return $text;
            }
        });
    }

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

abstract class ProfilesStub implements Profiles
{
    /** @param list<ProfileKind> $kinds @param array<string, int> $counts */
    public function __construct(private array $kinds, private array $counts)
    {
    }

    public function kinds(): array
    {
        return $this->kinds;
    }

    public function countPosts(User $user, array $classes): int
    {
        return $this->counts[$classes[0]] ?? 0;
    }

    public function url(User $user): string
    {
        return 'https://example.com/profile/ada';
    }

    public function byHandle(string $handle): ?User
    {
        return null;
    }

    public function typesFor(?string $friendly): array
    {
        return [];
    }

    public function stream(User $user, array $types, int $offset): array
    {
        return ['items' => [], 'count' => 0];
    }

    public function title(User $user): string
    {
        return '';
    }

    public function siteTitle(): string
    {
        return '';
    }

    public function updated(User $user): int
    {
        return 0;
    }

    public function handle(User $user): string
    {
        return '';
    }

    public function saveFromInput(User $user): bool
    {
        return false;
    }

    public function releaseSession(): void
    {
    }

    public function canEdit(User $user): bool
    {
        return false;
    }

    public function referrer(\Idno\Http\Page\PageContext $page): string
    {
        return '';
    }
}
