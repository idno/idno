<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\StaticPages;

use Idno\Config\SiteSettings;
use IdnoPlugins\StaticPages\Service\CategoryPages;
use IdnoPlugins\StaticPages\Service\Categories;
use PHPUnit\Framework\TestCase;

/**
 * Renaming, deleting, adding and moving the categories of static pages: what is stored, which pages move with a rename, and the names that are
 * refused.
 */
final class CategoriesTest extends TestCase
{
    /**
     * Site settings that hold the static pages' categories (one per line) and a home page choice, counting how often they are saved.
     *
     * @param string $stored the stored list of categories, one per line
     */
    private function settings(string $stored = "Docs\nAbout"): SiteSettings
    {
        return new class($stored) implements SiteSettings {
            /** @var array<string, mixed> */
            public array $values;
            public int $saves = 0;

            /** Starts the settings with the given categories and a home page choice. */
            public function __construct(string $stored)
            {
                $this->values = ['staticPages' => ['categories' => $stored, 'homepage' => 'abc']];
            }

            /** The value held for the key, or the default when there is none. */
            public function get(string $key, mixed $default = null): mixed
            {
                return $this->values[$key] ?? $default;
            }

            /** Holds the value for the key. */
            public function set(string $key, mixed $value): void
            {
                $this->values[$key] = $value;
            }

            /** Says no setting is overridden by the environment. */
            public function isOverridden(string $key): bool
            {
                return false;
            }

            /** Counts the save. */
            public function save(): void
            {
                $this->saves++;
            }
        };
    }

    /** A stand-in for the pages of the categories that records every move of pages from one category to another. */
    private function pages(): CategoryPages
    {
        return new class implements CategoryPages {
            /** @var list<array{string, string}> */
            public array $moves = [];

            /** Records the move. */
            public function move(string $from, string $to): void
            {
                $this->moves[] = [$from, $to];
            }
        };
    }

    /**
     * The categories held in the settings.
     *
     * @param SiteSettings $settings the settings to read
     * @return list<string> the stored names, in order
     */
    private static function stored(SiteSettings $settings): array
    {
        return explode("\n", (string) $settings->get('staticPages')['categories']);
    }

    /**
     * Catches: pages left in a category that no longer exists (they would drop out of the administration page and of every list of pages).
     */
    public function testRenamingACategoryMovesItsPages(): void
    {
        $settings = $this->settings();
        $pages = $this->pages();

        $this->assertTrue((new Categories($settings, $pages))->rename('Docs', 'Guides'));

        $this->assertSame([['Docs', 'Guides']], $pages->moves);
        $this->assertSame(['Guides', 'About'], self::stored($settings));
        $this->assertSame('abc', $settings->get('staticPages')['homepage'], 'the home page choice is kept');
    }

    /**
     * Catches: deleting a category deleting the pages in it. The pages are kept and fall back to "No Category".
     */
    public function testDeletingACategoryKeepsItsPages(): void
    {
        $settings = $this->settings();
        $pages = $this->pages();

        $this->assertTrue((new Categories($settings, $pages))->remove('Docs'));

        $this->assertSame([['Docs', 'No Category']], $pages->moves);
        $this->assertSame(['About'], self::stored($settings));
    }

    /**
     * Catches: a blank name being stored as a category (an empty line in the list, a heading with no name on the page), by adding or by renaming.
     */
    public function testAnEmptyCategoryNameIsRefused(): void
    {
        $settings = $this->settings();
        $pages = $this->pages();
        $categories = new Categories($settings, $pages);

        $this->assertFalse($categories->add("  \t "));
        $this->assertFalse($categories->rename('Docs', '   '));

        $this->assertSame(['Docs', 'About'], self::stored($settings));
        $this->assertSame([], $pages->moves);
        $this->assertSame(0, $settings->saves);
    }

    /**
     * Catches: a name with a line break being stored as two categories (the list is kept one name to a line).
     */
    public function testANameWithALineBreakIsRefused(): void
    {
        $settings = $this->settings();
        $categories = new Categories($settings, $this->pages());

        $this->assertFalse($categories->add("Notes\nSecret"));
        $this->assertFalse($categories->rename('Docs', "Guides\r\nMore"));

        $this->assertSame(['Docs', 'About'], self::stored($settings));
    }

    /**
     * Catches: a category listed twice, whose pages could not be told apart, after adding or renaming to a name that is taken.
     */
    public function testANameThatIsTakenIsNotAddedOrRenamedTo(): void
    {
        $settings = $this->settings();
        $pages = $this->pages();
        $categories = new Categories($settings, $pages);

        $this->assertTrue($categories->add(' About '), 'adding what is there is no error and no second entry');
        $this->assertFalse($categories->rename('Docs', 'About'));

        $this->assertSame(['Docs', 'About'], self::stored($settings));
        $this->assertSame([], $pages->moves);
    }

    /**
     * Catches: a category added with spaces around it being kept with them, so it never matches the name a page chose.
     */
    public function testAddingACategoryKeepsItAtTheEndWithoutSpaces(): void
    {
        $settings = $this->settings();

        $this->assertTrue((new Categories($settings, $this->pages()))->add('  Notes '));

        $this->assertSame(['Docs', 'About', 'Notes'], self::stored($settings));
    }

    /**
     * Catches: a rename or delete of a name that is not a category (a stale form) changing pages or the list.
     */
    public function testAnUnknownCategoryIsLeftAlone(): void
    {
        $settings = $this->settings();
        $pages = $this->pages();
        $categories = new Categories($settings, $pages);

        $this->assertFalse($categories->rename('Nope', 'Guides'));
        $this->assertFalse($categories->remove('Nope'));

        $this->assertSame([], $pages->moves);
        $this->assertSame(0, $settings->saves);
    }

    /**
     * Catches: the drag and drop order of categories landing one place off in either direction, and a position outside the list being accepted.
     */
    public function testACategoryMovesToTheRequestedPlace(): void
    {
        $settings = $this->settings("A\nB\nC\nD");
        $categories = new Categories($settings, $this->pages());

        $this->assertTrue($categories->move('A', 2));
        $this->assertSame(['B', 'C', 'A', 'D'], self::stored($settings));
        $this->assertTrue($categories->move('D', 0));
        $this->assertSame(['D', 'B', 'C', 'A'], self::stored($settings));

        $this->assertFalse($categories->move('A', 4));
        $this->assertFalse($categories->move('A', -1));
        $this->assertFalse($categories->move('Z', 0));
        $this->assertSame(['D', 'B', 'C', 'A'], self::stored($settings));
    }

    /**
     * Catches: blank lines and stray spaces in the stored list showing up as categories.
     */
    public function testTheStoredListIsReadOneNamePerLine(): void
    {
        $this->assertSame(['Docs', 'About'], (new Categories($this->settings("Docs\r\n\n  About \n"), $this->pages()))->all());
        $this->assertSame([], (new Categories($this->settings(''), $this->pages()))->all());
    }

    /**
     * Catches: a category renamed by an older version (stored with spaces around it) disappearing from the administration with its pages: the name is
     * read without the spaces, a page filed under the padded name is in that category, and renaming or deleting moves the pages by the name they are
     * listed under.
     */
    public function testACategoryStoredWithSpacesKeepsItsPages(): void
    {
        $settings = $this->settings("Docs\n Foo \nAbout");
        $pages = $this->pages();
        $categories = new Categories($settings, $pages);

        $this->assertSame(['Docs', 'Foo', 'About'], $categories->all());
        $this->assertTrue(Categories::isIn(' Foo ', 'Foo'));
        $this->assertTrue(Categories::isIn('Foo', 'Foo'));
        $this->assertTrue(Categories::isIn(' Foo ', ' Foo '), 'both sides are read the same way');
        $this->assertFalse(Categories::isIn('Foo bar', 'Foo'));
        $this->assertFalse(Categories::isIn(null, 'Foo'));

        $this->assertTrue($categories->rename('Foo', 'Bar'));
        $this->assertSame([['Foo', 'Bar']], $pages->moves);
        $this->assertSame(['Docs', 'Bar', 'About'], self::stored($settings));
    }

    /**
     * Catches: two stored categories that are the same once their spaces are gone being listed twice (or one of them and its pages being lost).
     */
    public function testCategoriesThatAreTheSameOnceTrimmedAreListedOnce(): void
    {
        $settings = $this->settings("Docs\n Docs \nAbout");
        $pages = $this->pages();
        $categories = new Categories($settings, $pages);

        $this->assertSame(['Docs', 'About'], $categories->all());
        $this->assertTrue($categories->remove('Docs'));
        $this->assertSame([['Docs', 'No Category']], $pages->moves);
        $this->assertSame(['About'], self::stored($settings));
    }
}
