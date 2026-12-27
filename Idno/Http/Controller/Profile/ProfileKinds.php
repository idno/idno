<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Profile;

use Idno\Entities\User;
use Idno\Templating\TemplateTranslation;

/**
 * The links from a member's profile to their posts of one kind: "All" (the profile itself, which lists everything, as `/profile/<handle>/all` does) and one
 * link, `/profile/<handle>/<kind>`, for each kind of post, which is each registered content type (`Profiles::kinds()`, so a plugin's content type has its
 * link by being registered), that the member has published something of which the viewer may see. The kind named in the address of the page being shown is
 * always listed. A reply is a status update, so a member's replies are counted with their status updates: the content type lists the class they are stored
 * as (`ContentType::getEntityClasses()`), and the kinds carry those classes.
 *
 * It costs one count a content type that has a link to draw (the stores have no count grouped by type that every database answers), asked of the same stream the profile lists, so a link is drawn exactly when the page it leads to has a post; the profile's own count (`$total`) spares the counts of a member with nothing and the ones that follow the last kind with posts.
 */
final class ProfileKinds
{
    /** Takes the profile service that names the kinds of post and builds the links, and the translation. */
    public function __construct(
        private readonly Profiles $profiles,
        private readonly TemplateTranslation $translation,
    )
    {
    }

    /**
     * The links to draw for this member's profile: "All", then one for each kind of post the viewer may see at least one of.
     *
     * @param list<string> $current the kinds named in the address of the page being shown (the parts of its friendly path)
     * @param int|null $total the number of posts the viewer may read of every kind, when the caller has just counted them (the profile's own stream, when it lists everything):
     *                        with none there is no kind to count, and once the kinds counted add up to it the others have none
     *
     * @return list<ProfileKindLink> The links in display order; the kinds named in `$current` are always among them
     */
    public function links(User $user, array $current = [], ?int $total = null): array
    {
        $current = array_map(static fn (string $kind): string => strtolower($kind), array_values(array_filter($current, 'is_string')));
        $base = rtrim($this->profiles->url($user), '/');

        $links = [new ProfileKindLink($base, $this->translation->translate('All'), '', $current === [] || in_array('all', $current, true))];
        $counted = 0;
        foreach ($this->profiles->kinds() as $kind) {
            $active = count($current) === 1 && $current[0] === $kind->slug;
            $posts = 0;
            if ($total === null || $counted < $total) {
                $posts = $this->profiles->countPosts($user, $kind->classes);
                $counted += $posts;
            }
            if (!$active && $posts === 0) {
                continue;
            }
            $links[] = new ProfileKindLink($base . '/' . $kind->slug, $kind->label, $kind->icon, $active);
        }

        return $links;
    }
}
