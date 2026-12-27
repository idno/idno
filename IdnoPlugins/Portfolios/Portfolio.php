<?php

declare(strict_types=1);

namespace IdnoPlugins\Portfolios;

use Idno\Common\ContentType;
use Idno\Common\Entity;
use Idno\Core\Idno;
use Idno\Entities\User;
use Idno\Storage\Attribute\AsEntity;

/**
 * A portfolio: a named list of its owner's posts, in the order the owner gives them.
 *
 * `items` is the list of the posts' record ids (`getID()`). The store matches a query on a list field against each of its values, so the portfolios that
 * hold a post are found with a query for its id. The field is not an indexed field: an index matches single values only, and would stop a list being found.
 * `owner` is the owner's record id.
 *
 * A portfolio is a draft or published (the entity's publish status): a draft is found by its owner and by administrators only, like any unpublished entity.
 * Its access is always PUBLIC. What a viewer sees inside a published portfolio is decided post by post (`getVisibleItems()`): a post the viewer may not
 * read, or that a moderator took down, is neither shown nor counted.
 *
 * It is not a registered content type, so it is in no stream, and it is not federated.
 */
#[AsEntity('portfolio')]
final class Portfolio extends Entity
{
    /** Longest name, in characters */
    public const MAX_NAME = 100;

    /** Longest description, in characters */
    public const MAX_DESCRIPTION = 2000;

    /** Most posts in one portfolio */
    public const MAX_ITEMS = 500;

    /** Most portfolios one member has: so that a member's list, and the picker that offers every one of them, stay a page of the same size */
    public const MAX_PORTFOLIOS = 50;

    /** Longest slug made from a name */
    public const MAX_SLUG = 60;

    /** What a record id looks like (the shape every store gives one): anything else names no record */
    private const ID_PATTERN = '/^[A-Za-z0-9\-]{1,64}$/';

    /** @var list<Entity>|null the posts the viewer may read, once worked out */
    private ?array $visible = null;

    /** Who and what $visible was worked out for */
    private ?string $visibleFor = null;

    /** Whether the JSON form names the posts: only the portfolio a page is about does, so that a list of portfolios loads no post */
    private bool $itemsInJson = false;

    /**
     * Set the name: plain text on one line, at most MAX_NAME characters.
     *
     * @return bool False when nothing is left of it, and the name is then not changed
     */
    public function setName(string $name): bool
    {
        $name = trim(mb_substr(self::plainText($name, true), 0, self::MAX_NAME, 'UTF-8'));
        if ($name === '') {
            return false;
        }
        $this->title = $name;

        return true;
    }

    /** Set the description: plain text, at most MAX_DESCRIPTION characters. */
    public function setDescriptionText(string $description): void
    {
        $this->description = trim(mb_substr(self::plainText($description, false), 0, self::MAX_DESCRIPTION, 'UTF-8'));
    }

    /** The description as the owner typed it: plain text, to be escaped where it is printed. */
    public function getDescriptionText(): string
    {
        return is_string($this->description) ? $this->description : '';
    }

    /** Text as typed, without control characters and invalid bytes. */
    private static function plainText(string $text, bool $oneLine): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        }
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = (string) preg_replace('/[^\P{C}\n\t]/u', '', $text);
        if ($oneLine) {
            $text = (string) preg_replace('/\s+/u', ' ', $text);
        }

        return trim($text);
    }

    /** Whether this is the shape of a record id: a value that is not one names no post. */
    public static function isId(mixed $value): bool
    {
        return is_string($value) && preg_match(self::ID_PATTERN, $value) === 1;
    }

    /**
     * The record ids of the posts in this portfolio, in order, whoever is looking. A value that is not an id (a public id a 1.x site stored and the upgrade
     * could not match to a post) names no post and is not here. Never print these to a viewer without checking each post: use getVisibleItems().
     *
     * @return list<string> The distinct record ids, in the order the portfolio lists them
     */
    public function getItemIds(): array
    {
        $items = $this->items;
        if (empty($items)) {
            return [];
        }
        if (!is_array($items)) {
            $items = [$items];
        }

        return array_values(array_unique(array_filter($items, static fn ($id): bool => self::isId($id))));
    }

    /**
     * Whether this post (by record id) is in the portfolio.
     */
    public function hasItem(string $id): bool
    {
        return in_array($id, $this->getItemIds(), true);
    }

    /**
     * May this post go into this portfolio? It must be a saved post (not a member, a portfolio or a file) that belongs to the portfolio's owner.
     */
    public function accepts(Entity $post): bool
    {
        if ($post instanceof User || $post instanceof self || (string) $post->getID() === '') {
            return false;
        }
        if (!ContentType::getContentTypeObjectFromClass($post->getClass())) {
            return false;
        }
        $owner = (string) $this->getOwnerID();

        return $owner !== '' && (string) $post->getOwnerID() === $owner;
    }

    /**
     * Add a post to the end of the list. Does not save.
     *
     * @return bool False when the post is not the owner's, is already there, or the portfolio is full
     */
    public function addItem(Entity $post): bool
    {
        if (!$this->accepts($post)) {
            return false;
        }
        $items = $this->getItemIds();
        $id = (string) $post->getID();
        if (in_array($id, $items, true) || count($items) >= self::MAX_ITEMS) {
            return false;
        }
        $items[] = $id;
        $this->items = $items;

        return true;
    }

    /**
     * Take a post out of the list. Does not save.
     *
     * @return bool False when it was not there
     */
    public function removeItem(string $id): bool
    {
        $items = $this->getItemIds();
        $position = array_search($id, $items, true);
        if ($position === false) {
            return false;
        }
        array_splice($items, $position, 1);
        $this->items = $items;

        return true;
    }

    /**
     * Move a post up (a negative number) or down the list by so many places. Does not save.
     *
     * @return bool False when it is not there or cannot move that far
     */
    public function moveItem(string $id, int $by): bool
    {
        $items = $this->getItemIds();
        $position = array_search($id, $items, true);
        if ($position === false || $by === 0) {
            return false;
        }
        $target = $position + $by;
        if ($target < 0 || $target >= count($items)) {
            return false;
        }
        array_splice($items, $position, 1);
        array_splice($items, $target, 0, [$id]);
        $this->items = $items;

        return true;
    }

    /**
     * Move a post up (-1) or down (1) past the next post the viewer can see: a stored id that shows nothing (a post taken down, or one deleted and not yet
     * cleaned out) is stepped over, so that the button always changes what the owner sees. Does not save.
     *
     * @return bool False when it is not there, or no visible post is left in that direction
     */
    public function moveItemPastVisible(string $id, int $direction): bool
    {
        $items = $this->getItemIds();
        $position = array_search($id, $items, true);
        if ($position === false || ($direction !== -1 && $direction !== 1)) {
            return false;
        }
        $shown = array_map(static fn (Entity $post): string => (string) $post->getID(), $this->getVisibleItems());
        for ($at = $position + $direction; $at >= 0 && $at < count($items); $at += $direction) {
            if (in_array($items[$at], $shown, true)) {
                return $this->moveItem($id, $at - $position);
            }
        }

        return false;
    }

    /**
     * The posts of this portfolio that the current viewer may read, in order. A post that is a draft the viewer may not see, is private to someone else, was
     * taken down by a moderator, has been deleted or is no longer the owner's is left out.
     *
     * @return list<Entity> The posts, in the portfolio's order
     */
    public function getVisibleItems(): array
    {
        $key = (string) Idno::site()->session()->currentUserId() . '|' . implode('|', $this->getItemIds());
        if ($this->visible !== null && $this->visibleFor === $key) {
            return $this->visible;
        }
        $visible = [];
        foreach ($this->getItemIds() as $id) {
            $post = Entity::getByID($id);
            if (!($post instanceof Entity) || $post instanceof User || $post instanceof self || $post->isModerated()) {
                continue;
            }
            if ((string) $post->getOwnerID() !== (string) $this->getOwnerID() || !$post->canRead()) {
                continue;
            }
            $visible[] = $post;
        }
        $this->visible = $visible;
        $this->visibleFor = $key;

        return $visible;
    }

    /** The part of the address that names this portfolio: its slug, or its id when its name gave no slug. */
    public function getAddressKey(): string
    {
        $slug = $this->portfolio_slug;

        return is_string($slug) && $slug !== '' ? $slug : (string) $this->getID();
    }

    /**
     * The address of the portfolio's page under its owner's profile, or the site's address when it has no owner or is not saved yet.
     *
     * @return string The address
     */
    public function getURL()
    {
        $owner = $this->getOwner();
        if (!($owner instanceof User) || !$this->getID()) {
            return Idno::site()->config()->getDisplayURL();
        }

        return Idno::site()->config()->getDisplayURL() . 'profile/' . rawurlencode((string) $owner->getHandle()) . '/portfolio/' . rawurlencode($this->getAddressKey());
    }

    /**
     * The address of the form that changes this portfolio.
     *
     * @return string The address
     */
    public function getEditURL()
    {
        return Idno::site()->config()->getDisplayURL() . 'portfolio/edit/' . $this->getID();
    }

    /**
     * The address a POST to delete this portfolio goes to.
     */
    public function getDeleteURL(): string
    {
        return Idno::site()->config()->getDisplayURL() . 'portfolio/delete/' . $this->getID();
    }

    /** Where posts are removed from this portfolio and moved within it */
    public function getItemsURL(): string
    {
        return Idno::site()->config()->getDisplayURL() . 'portfolio/items/' . $this->getID();
    }

    /** The address of a member's list of portfolios */
    public static function listURL(User $owner): string
    {
        return Idno::site()->config()->getDisplayURL() . 'profile/' . rawurlencode((string) $owner->getHandle()) . '/portfolios';
    }

    /** A slug for a name: lower-case ASCII letters, digits and hyphens, or an empty string. */
    public static function slugify(string $name): string
    {
        if (class_exists('\Normalizer')) {
            $decomposed = \Normalizer::normalize($name, \Normalizer::FORM_D);
            if (is_string($decomposed)) {
                $name = (string) preg_replace('/\p{Mn}+/u', '', $decomposed);
            }
        }
        $slug = (string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name));

        return trim(substr($slug, 0, self::MAX_SLUG), '-');
    }

    /**
     * Give a new portfolio its slug, made from its name and unlike the slugs of the owner's other portfolios. It is never changed afterwards, so that the
     * address stays the same when the name changes.
     */
    private function chooseSlug(): void
    {
        $base = self::slugify((string) $this->getTitle());
        // A slug that looks like an id (24 hex digits, or a UUID) could be taken for another portfolio's id
        if ($base === '' || preg_match('/^([0-9a-f]{24}|[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12})$/', $base)) {
            $this->portfolio_slug = '';

            return;
        }
        $db = Idno::site()->db();
        $ignored = $db->getIgnoreAccess();
        $db->setIgnoreAccess(true);
        try {
            $slug = $base;
            $number = 1;
            while (static::getOne(['owner' => (string) $this->getOwnerID(), 'portfolio_slug' => $slug])) {
                $number++;
                $slug = $base . '-' . $number;
                if ($number > self::MAX_PORTFOLIOS + 1) {
                    $slug = '';
                    break;
                }
            }
        } finally {
            $db->setIgnoreAccess($ignored);
        }
        $this->portfolio_slug = $slug;
    }

    /**
     * May the current viewer delete this portfolio? Its owner, and an administrator: a portfolio's name and description are public text, and an administrator
     * who finds one that breaks the site's rules removes it (the posts in it are not touched). An administrator changes nothing else about it.
     */
    public function canDelete(): bool
    {
        return $this->canEdit() || Idno::site()->session()->isAdmin();
    }

    /**
     * Only its owner changes a portfolio: an administrator reads it, may delete it (`canDelete()`), and may take down a post in it or ban its member.
     *
     * @param string $user_id A member's record id; empty means the signed-in member
     *
     * @return bool True when that member owns the portfolio
     */
    public function canEdit($user_id = '')
    {
        if (empty($user_id)) {
            $user_id = Idno::site()->session()->currentUserId();
        }
        $owner = (string) $this->getOwnerID();

        return $owner !== '' && (string) $user_id === $owner;
    }

    /**
     * A portfolio of a member who is banned together with everything they posted is for administrators alone, at every address it can be asked for
     * (`/view/<id>` too, and so the page's Open Graph data and its JSON and feed forms), like the member's own profile. Lifting the ban brings it back.
     *
     * @param string $user_id A member's record id; empty means the signed-in member
     *
     * @return bool True when that member may read the portfolio
     */
    public function canRead($user_id = '')
    {
        if (empty($user_id)) {
            $user_id = Idno::site()->session()->currentUserId();
        }
        // (the owner is read whoever may see them: a member hidden by a ban cannot be read by the viewer this is asked about)
        $db = Idno::site()->db();
        $before = $db->setIgnoreAccess(true);
        try {
            $owner = User::getByID((string) $this->getOwnerID());
        } finally {
            $db->setIgnoreAccess($before);
        }
        if ($owner instanceof User && $owner->isHiddenByBan()) {
            $viewer = $user_id ? User::getByIdCached((string) $user_id) : false;
            if (!($viewer instanceof User && $viewer->isAdmin())) {
                return false;
            }
        }

        return parent::canRead($user_id);
    }

    /**
     * Saves the portfolio.
     *
     * A portfolio made by a signed-in member belongs to them. A new one gets an address made from its name, or a
     * random one when it has none. It is a draft or published, never anything else, its access is always public, and
     * only valid post ids are kept in its list.
     *
     * @param bool $overrideAccess True saves without checking that the signed-in member may write the portfolio
     *
     * @return string|false The portfolio's record id, or false when nothing was saved
     */
    public function save($overrideAccess = false)
    {
        if (empty($this->getOwnerID()) && Idno::site()->session()->isLoggedIn()) {
            $this->setOwner(Idno::site()->session()->currentUser());
        }
        if (empty($this->_id)) {
            if (!isset($this->attributes['portfolio_slug'])) {
                $this->chooseSlug();
            }
            // Not a post: keep it out of the way of the slugs that post addresses use
            if (!$this->getSlug()) {
                $this->slug = 'portfolio-' . bin2hex(random_bytes(8));
            }
        }
        if ($this->getPublishStatus() !== 'draft') {
            $this->setPublishStatus('published');
        }
        $this->access = 'PUBLIC';
        $this->items = $this->getItemIds();
        $this->visible = null;

        return parent::save($overrideAccess);
    }

    /**
     * What lists of mixed entities (a member's drafts, for one) call this kind of thing.
     *
     * @return string The translated name, "Portfolio"
     */
    public function getContentTypeCategoryTitle()
    {
        return Idno::site()->language()->_('Portfolio');
    }

    /**
     * What a feed reader is told a portfolio is: its description, as HTML.
     *
     * @return string The description, escaped, with line breaks as `<br>`
     */
    public function getDescription()
    {
        return nl2br(htmlspecialchars($this->getDescriptionText(), ENT_QUOTES, 'UTF-8'));
    }

    /** The JSON form of this portfolio names the posts the viewer may read (the page of one portfolio asks for it). */
    public function namePostsInJson(): void
    {
        $this->itemsInJson = true;
    }

    /**
     * Only what the current viewer may see: the name, the description, the address and, when asked (`namePostsInJson()`), the ids of the posts they may read.
     */
    public function jsonSerialize(): mixed
    {
        $owner = $this->getOwner();
        $items = $this->itemsInJson ? ['items' => array_map(static fn (Entity $post): string => (string) $post->getID(), $this->getVisibleItems())] : [];

        return [
            'id' => (string) $this->getID(),
            'objectType' => 'portfolio',
            'displayName' => (string) $this->getTitle(),
            'content' => $this->getDescriptionText(),
            'status' => $this->getPublishStatus() === 'draft' ? 'draft' : 'published',
            'published' => date(\DateTime::RFC3339, (int) $this->created),
            'updated' => date(\DateTime::RFC3339, (int) $this->updated),
            'url' => $this->getURL(),
            'owner' => $owner instanceof User ? (string) $owner->getDisplayURL() : null,
        ] + $items;
    }
}
