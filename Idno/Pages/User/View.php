<?php

    /**
     * User profile
     */

namespace Idno\Pages\User {

    use Idno\Core\Idno;
    use Idno\Core\Webmention;
    use Idno\Entities\User;

    /**
     * Default class to serve the homepage
     */
    class View extends \Idno\Common\Page
    {

        // Handle GET requests to the entity
        function getContent()
        {

            if (!empty($this->arguments[0])) {
                $user = \Idno\Entities\User::getByHandle($this->arguments[0]);
            }
            if (empty($user)) {
                $this->noContent();
            }
            // A member banned together with everything they posted has no profile to show
            if ($user->isHiddenByBan() && !\Idno\Core\Idno::site()->session()->isAdmin()) {
                $this->noContent();
            }
            // An account that is being deleted has no profile either
            if ($user->isClosed() && !\Idno\Core\Idno::site()->session()->isAdmin()) {
                $this->noContent();
            }

            // Users own their own profiles
            $this->setOwner($user);
            $this->setPermalink(true, $user); // This is a permalink

            $friendly_types = array();
            if (!empty($this->arguments[1])) { // If we're on the friendly content-specific URL
                if ($friendly_types = explode('/', $this->arguments[1])) {
                    $friendly_types = array_filter($friendly_types);

                    $types = array();

                    // Run through the URL parameters and set content types appropriately
                    foreach ($friendly_types as $friendly_type) {
                        if ($friendly_type == 'all') {
                            $types = \Idno\Common\ContentType::getRegisteredClasses();
                            break;
                        }
                        if ($content_type_class = \Idno\Common\ContentType::categoryTitleToClass($friendly_type)) {
                            $types = array_merge($types, self::classesOfKind($content_type_class));
                        }
                    }
                    $types = array_values(array_unique($types));
                }
            } else {
                // The profile lists everything the member has published
                $types = \Idno\Common\ContentType::getRegisteredClasses();
            }
            $offset = (int)$this->getInput('offset');
            $count  = \Idno\Common\Entity::countFromX($types, array('owner' => $user->getUUID(), 'publish_status' => 'published'));
            $feed   = \Idno\Common\Entity::getFromX($types, array('owner' => $user->getUUID(), 'publish_status' => 'published'), array(), \Idno\Core\Idno::site()->config()->items_per_page, $offset);

            $last_modified = $user->updated;
            if (!empty($feed) && is_array($feed)) {
                if ($feed[0]->updated > $last_modified) {
                    $last_modified = $feed[0]->updated;
                }
            }
            $this->setLastModifiedHeader($last_modified);

            $t = \Idno\Core\Idno::site()->template();
            $t->__(
                array(

                'title'       => $user->getTitle(),
                'body'        => $t->__(array('user' => $user, 'items' => $feed, 'count' => $count, 'offset' => $offset, 'content' => array_values((array) $friendly_types)))->draw('entity/User/profile'),
                'description' => \Idno\Core\Idno::site()->language()->_('The %s profile for %s', [\Idno\Core\Idno::site()->config()->title, $user->getTitle()])

                )
            )->drawPage();
        }

        /**
         * The entity classes a member's posts of one kind are made of, on their profile: the
         * kind's own class, and the class of each hidden content type whose posts are a form
         * of it. A reply is a status update, and Replies are hidden, so a member's status
         * updates are their notes and their replies. Only the profile reads a kind this way;
         * the site's /content/<category>/ pages list a kind's own class.
         *
         * @param  string $class The entity class of the kind
         * @return array Entity classes
         */
        static function classesOfKind($class): array
        {
            $classes = [$class];
            $own = ltrim((string) $class, '\\');
            foreach (\Idno\Common\ContentType::getRegistered() as $contentType) {
                $hidden = ltrim((string) $contentType->getEntityClass(), '\\');
                if (!empty($contentType->hide) && $hidden !== $own && is_subclass_of($hidden, $own)) {
                    $classes[] = $contentType->getEntityClass();
                }
            }

            return $classes;
        }

        /**
         * The links from a member's profile to their posts of one kind: the profile itself,
         * which lists everything (as /profile/<handle>/all does), and one for each registered content type
         * (/profile/<handle>/<category>, for example /profile/<handle>/videos) that the
         * member has published something of which the viewer may see. The kind in the
         * address of the page being drawn is always listed.
         *
         * A content type that is marked hidden (`$hide`: Replies, which are status updates
         * to somebody) is not a kind of its own here: its posts are listed with the kind
         * they are a form of (see classesOfKind()), and its own address still works.
         *
         * @param  \Idno\Entities\User|null $user    The member
         * @param  mixed                    $current The kinds named in the address of the page being drawn
         * @return array A list of 'url', 'label', 'icon' (a Lucide icon name, or an empty string) and 'active'
         */
        static function contentTypeLinks($user, $current = []): array
        {
            if (!($user instanceof User) || !$user->getHandle()) {
                return [];
            }

            $current = array_values(array_filter((array) $current, 'is_string'));
            $current = array_map('strtolower', $current);
            $base = Idno::site()->config()->getDisplayURL() . 'profile/' . rawurlencode($user->getHandle());
            $language = Idno::site()->language();

            $links = [
                ['url' => $base, 'label' => $language->_('All'), 'icon' => '', 'active' => empty($current) || in_array('all', $current, true)],
            ];
            $seen = [];
            foreach (\Idno\Common\ContentType::getRegistered() as $contentType) {
                $slug = $contentType->getCategoryTitleSlug();
                // The route for these pages takes letters and hyphens only
                if (!preg_match('/^[a-z\-]+$/', $slug) || isset($seen[$slug]) || $slug === 'all') {
                    continue;
                }
                $seen[$slug] = true;
                if (!empty($contentType->hide)) {
                    continue;
                }
                $active = count($current) === 1 && $current[0] === $slug;
                if (!$active && !\Idno\Common\Entity::countFromX(self::classesOfKind($contentType->getEntityClass()), ['owner' => $user->getUUID(), 'publish_status' => 'published'])) {
                    continue;
                }
                $links[] = [
                    'url'    => $base . '/' . $slug,
                    'label'  => $contentType->getCategoryTitle(),
                    'icon'   => method_exists($contentType, 'getIconName') ? (string) $contentType->getIconName() : '',
                    'active' => $active,
                ];
            }

            return $links;
        }

        // Handle POST requests to the entity

        function postContent()
        {
            if (!empty($this->arguments[0])) {
                $user = \Idno\Entities\User::getByHandle($this->arguments[0]);
            }
            if (empty($user)) {
                $this->forward(); // TODO: 404

                return; // A script's request is not forwarded
            }
            if ($user->saveDataFromInput()) {
                if ($onboarding = $this->getInput('onboarding')) {
                    $this->forward(\Idno\Core\Idno::site()->config()->getURL() . 'begin/publish');
                }
                $this->forward($user->getURL());
            }
            $this->forwardBack();
        }

        // Handle DELETE requests to the entity

        function deleteContent()
        {
            if (!empty($this->arguments[0])) {
                $object = \Idno\Common\Entity::getByID($this->arguments[0]);
            }
            $this->deleteRequestedEntity($object ?? false);
        }

        /**
         * A mention is taken for a member a visitor may see, and for no other address.
         */
        function takesWebmentions(): bool
        {
            $user = empty($this->arguments[0]) ? false : User::getByHandle($this->arguments[0]);

            return !empty($user) && !$user->isHiddenByBan() && $user->canRead();
        }

        /**
         * A webmention to our profile page means someone mentioned us.
         */
        function webmentionContent($source, $target, $source_response, $source_mf2)
        {
            Idno::site()->logging()->info("received user mention from $source to $target");
            if (empty($this->arguments)) {
                Idno::site()->logging()->debug("could not process user mention, no pagehandler arguments");

                return false;
            }

            $user = User::getByHandle($this->arguments[0]);
            if (empty($user)) {
                Idno::site()->logging()->debug('could not process user mention, no user for handle ' . $this->arguments[0]);

                return false;
            }

            Idno::site()->logging()->debug("found target user {$user->getHandle()}");

            // if this is anything other than a normal mention (e.g. a delete), accept the wm, but do nothing
            if ($source_response['response'] !== 200) {
                return true;
            }

            $title = Webmention::getTitleFromContent($source_response['content'], $source);

            $mention = [
                'permalink' => $source,
                'title'     => $title,
            ];

            // look for the first and only h-entry or h-event on the page
            $entry = Webmention::findRepresentativeHEntry($source_mf2, $source, ['h-entry', 'h-event']);
            $card  = Webmention::findAuthorHCard($source_mf2, $source, $entry);

            // try to get some more specific details of the mention from mf2 content
            if ($entry) {
                if (!empty($entry['properties']['url'])) {
                    $mention['permalink'] = $entry['properties']['url'][0];
                }
                if (!empty($entry['properties']['content'])) {
                    $content            = $entry['properties']['content'][0];
                    $mention['content'] = Idno::site()->template()->sanitize_html(is_array($content) ? $content['html'] : $content);
                }
            }

            $sender_url = false;
            if ($card) {
                if (!empty($card['properties']['url'])) {
                    $sender_url           = $card['properties']['url'][0];
                    $mention['owner_url'] = $card['properties']['url'][0];
                }
                if (!empty($card['properties']['name'])) {
                    $mention['owner_name'] = $card['properties']['name'][0];
                }
            }

            return true;
        }

    }

}
