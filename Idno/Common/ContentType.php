<?php

    /**
     * All content types should extend this component.
     */

namespace Idno\Common {

    class ContentType extends Component
    {

        // Property containing the entity class associated with this content type (default is generic object type)
        static public $registered = array();
        public $entity_class = 'Idno\\Entities\\BaseObject';
        public $handler_class = 'Idno\\Common\\ContentType';
        public $title = 'Content type';
        public $indieWebContentType = array();

        /**
         * Further entity classes this content type lists and shows as its own (a class it stored in an earlier version, say): every
         * listing of the content type names them beside the entity class, and an entity of one reports this content type.
         *
         * @var array<int, class-string>
         */
        public $listedClasses = array();

        /**
         * Further category titles that name this content type in an address or a stored choice (`/content/<title>`), compared as the
         * category title is.
         *
         * @var array<int, string>
         */
        public $categoryTitleAliases = array();

        // Will this content type show on the creation menu
        public $createable = true;

        /**
         * Whether the site's form of this content type is drawn inside the edit wrapper (`entity/editwrapper`). (Not public: a content type is printed in
         * the JSON of the pages that list them.)
         *
         * @var bool
         */
        protected $editWrapper = true;

        /**
         * Whether the site's form of this content type is drawn inside the edit wrapper (`entity/editwrapper`).
         *
         * @return bool
         */
        function drawsFormInEditWrapper()
        {
            return (bool) $this->editWrapper;
        }

        /**
         * The title of the site's form of this content type for a post: a new one, or one that is stored.
         *
         * @param  \Idno\Common\Entity $entity
         * @return string
         */
        function formTitle(\Idno\Common\Entity $entity)
        {
            if (empty($entity->_id)) {
                return \Idno\Core\Idno::site()->language()->_('New %s', [$this->getTitle()]);
            }

            return \Idno\Core\Idno::site()->language()->_('Edit %s', [$this->getTitle()]);
        }

        /**
         * The variables the site's form of this content type is drawn with (`entity/<class>/edit`): the post, and whatever the content type fills the
         * form with from the request (`$input(name)` is a field of the request as text, or null when it has none).
         *
         * @param  \Idno\Common\Entity $entity
         * @param  \Closure             $input
         * @return array
         */
        function formVariables(\Idno\Common\Entity $entity, \Closure $input)
        {
            return ['object' => $entity];
        }

        /**
         * A new post of this content type, which the site's form describes before it is saved. It is also built when a form is posted, so it must have NO
         * side effect (nothing fetched, nothing stored): whatever fills the form from the request belongs in formVariables(), which only drawing the form calls.
         *
         * @return \Idno\Common\Entity|false
         */
        function newEntity()
        {
            return $this->createEntity();
        }

        /**
         * Given a content type category slug, retrieves its namespaced class name
         *
         * @param  $friendly_name
         * @return bool|string
         */
        static function categoryTitleSlugToClass($slug)
        {
            $type = self::findByName((string) $slug, true);

            return $type ? $type->getEntityClass() : false;
        }

        /**
         * The registered content type a name or address belongs to: matched against the English source and its aliases,
         * then the reader's translated names, and only when neither fits, the translated names of every language a
         * catalogue ships (so an address saved or shared from a page in another language still finds its type).
         *
         * @param  string $name
         * @param  bool   $asSlug compare as an address (no aliases) instead of as a name
         * @return ContentType|null
         */
        private static function findByName($name, $asSlug)
        {
            $normalise = static fn ($value) => str_replace(' ', '', trim(strtolower((string) $value)));
            $wanted    = $normalise($name);
            if ($wanted === '' || !($registered = self::getRegistered())) {
                return null;
            }
            $search = static function (bool $translated) use ($registered, $normalise, $wanted, $asSlug) {
                foreach ($registered as $contentType) {
                    if (!($contentType instanceof ContentType)) {
                        continue;
                    }
                    foreach ($contentType->addressNames($translated, $asSlug) as $candidate) {
                        $candidate = $asSlug ? self::slugOf($candidate) : $candidate;
                        if ($wanted === $normalise($candidate)) {
                            return $contentType;
                        }
                    }
                }

                return null;
            };
            if (($found = $search(false)) || ($found = $search(true))) {
                return $found;
            }
            $language = \Idno\Core\Idno::site()->language();
            foreach ($language->knownLocales() as $locale) {
                if ($found = $language->inLocale($locale, static fn () => $search(true))) {
                    return $found;
                }
            }

            return null;
        }

        /**
         * The names this content type answers to: its English source (and aliases), or the same in the reader's language.
         *
         * @return array<int, string>
         */
        private function addressNames($translated, $asSlug)
        {
            if (!$translated) {
                $names = array($this->categoryTitleSource());
                if (!$asSlug) {
                    foreach ((array) $this->categoryTitleAliases as $alias) {
                        $names[] = $alias;
                    }
                }

                return $names;
            }
            $names = array($this->getCategoryTitle());
            if (!$asSlug) {
                foreach ((array) $this->categoryTitleAliases as $alias) {
                    $names[] = \Idno\Core\Idno::site()->language()->get($alias);
                }
            }

            return $names;
        }

        /**
         * The English title that is this content type's address: its category title, else its title, untranslated.
         *
         * @return string
         */
        private function categoryTitleSource()
        {
            return (string) (!empty($this->category_title) ? $this->category_title : $this->title);
        }

        private static function slugOf($title)
        {
            return urlencode(strtolower(str_replace(' ', '', (string) $title)));
        }

        /**
         * Get all ContentType objects registered in the system.
         *
         * @return array
         */
        static function getRegistered()
        {
            return self::$registered;
        }

        /**
         * Returns a version of this content type's category title suitable for including in a URL.
         * It is built from the untranslated title, so it is the same in every language.
         *
         * @return string
         */
        function getCategoryTitleSlug()
        {
            return self::slugOf($this->categoryTitleSource());
        }

        /**
         * Describes this content type as a category (eg "photos")
         *
         * @return string
         */
        function getCategoryTitle()
        {
            if (!empty($this->category_title)) {
                return \Idno\Core\Idno::site()->language()->get($this->category_title);
            }

            return \Idno\Core\Idno::site()->language()->get($this->getTitle());
        }

        /**
         * Return the name of this content type
         *
         * @return string
         */
        function getTitle()
        {
            return \Idno\Core\Idno::site()->language()->get($this->title);
        }

        /**
         * Returns a short human-readable description for the content type picker.
         * Override in plugin ContentType subclasses.
         *
         * @return string
         */
        function getDescription()
        {
            return '';
        }

        /**
         * Returns a Lucide icon name string for the content type picker.
         * Separate from getIcon() which returns rendered HTML.
         * Override in plugin ContentType subclasses.
         *
         * @return string
         */
        function getIconName()
        {
            return 'file-text';
        }

        /**
         * Retrieves the name of the entity class associated with this content type
         *
         * @param  bool $convert_slashes If set to true, converts \ slashes to / (false by default)
         * @return string
         */
        function getEntityClass($convert_slashes = false)
        {
            $return = $this->entity_class;
            if ($convert_slashes) {
                $return = str_replace('\\', '/', $return);
            }

            return $return;
        }

        /**
         * Given a class name, retrieves a content type object
         *
         * @param  $class
         * @return bool|ContentType
         */
        static function getContentTypeObjectFromClass($class)
        {
            if ($registered = self::getRegistered()) {
                foreach ($registered as $contentType) {
                    /* @var ContentType $contentType */
                    if ($contentType->getEntityClass() == $class) {
                        return $contentType;
                    }
                }
                // A class a content type lists beside its own (a stored reply is a status update)
                foreach ($registered as $contentType) {
                    if ($contentType instanceof ContentType && in_array($class, $contentType->getEntityClasses(), true)) {
                        return $contentType;
                    }
                }
            }

            return false;
        }

        /**
         * The entity classes this content type lists: its entity class, then the classes it lists beside it.
         *
         * @return array<int, string>
         */
        function getEntityClasses()
        {
            $classes = array($this->getEntityClass());
            foreach ((array) $this->listedClasses as $class) {
                if (is_string($class) && $class !== '' && !in_array($class, $classes, true)) {
                    $classes[] = $class;
                }
            }

            return $classes;
        }

        /**
         * Given a content type category name (or one of a content type's aliases for it), the entity classes that content type lists.
         *
         * @param  string $title
         * @return array<int, string> none when no content type has the name
         */
        static function categoryTitleToClasses($title)
        {
            if (!is_string($title)) {
                return array();
            }
            $type = self::findByName($title, false);

            return $type ? $type->getEntityClasses() : array();
        }

        /**
         * Given multiple content types, creates a friendly string describing all of them
         *
         * @param  $slugs
         * @return string
         */
        static function categoryTitleSlugsToFriendlyName($slugs)
        {
            if (!is_array($slugs)) {
                $slugs = explode(', ', $slugs);
            }
            $friendly = array();
            foreach ($slugs as $content) {
                $friendly[] = self::categoryTitleSlugToFriendlyName($content);
            }

            return implode(', ', $friendly);
        }

        /**
         * Given a content type category slug, retrieves its friendly name
         *
         * @param  $slug
         * @return bool|string
         */
        static function categoryTitleSlugToFriendlyName($slug)
        {
            $friendly_name = str_replace(' ', '', trim(strtolower($slug)));
            if ($friendly_name == 'all') {
                return 'All content';
            }
            $type = self::findByName($friendly_name, true);

            return $type ? \Idno\Core\Idno::site()->language()->get($type->getCategoryTitle()) : false;
        }

        /**
         * Given a content type category name, retrieves its namespaced class name
         *
         * @param  $friendly_name
         * @return bool|string
         */
        static function categoryTitleToClass($friendly_name)
        {
            $friendly_name = str_replace(' ', '', trim(strtolower($friendly_name)));
            if ($registered = self::getRegistered()) {
                foreach ($registered as $contentType) {
                    /* @var ContentType $contentType */
                    $categoryTitle = $contentType->getCategoryTitle();
                    if ($friendly_name == str_replace(' ', '', trim(strtolower($categoryTitle)))) {
                        return $contentType->getEntityClass();
                    }
                }
            }

            return false;
        }

        /**
         * Register a content type as being available to create / edit
         *
         * @param  $class The string name of a class that extends Idno\Common\ContentType.
         * @return bool
         */
        static function register($class)
        {
            if (class_exists($class)) {
                if (is_subclass_of($class, 'Idno\\Common\\ContentType')) {
                    $contentType        = new $class();
                    self::$registered[] = $contentType;

                    return true;
                }
            }

            return false;
        }

        /**
         * Get the classes of all entities supplied by ContentType objects registered in the system (each type's entity class and the
         * classes it lists beside it).
         *
         * @return array
         */
        static function getRegisteredClasses()
        {
            $classes = array();
            if ($registered = self::$registered) {
                foreach ($registered as $type) {
                    if ($type instanceof ContentType) {
                        foreach ($type->getEntityClasses() as $class) {
                            if (!in_array($class, $classes, true)) {
                                $classes[] = $class;
                            }
                        }
                    }
                }
            }

            return $classes;
        }

        /**
         * Get the category title slugs of all entities supplied by ContentType objects registered in the system.
         *
         * @return array
         */
        static function getRegisteredCategorySlugs()
        {
            $slugs = array();
            if ($registered = self::$registered) {
                foreach ($registered as $type) {
                    if ($type instanceof ContentType) {
                        $slugs[] = $type->getCategoryTitleSlug();
                    }
                }
            }

            return $slugs;
        }

        /**
         * Given an IndieWeb content type ('note', 'reply', 'rsvp', etc),
         * retrieves the first registered plugin content type that maps to it
         *
         * @param  $type
         * @return \Idno\Common\ContentType
         */
        static function getRegisteredForIndieWebPostType($type)
        {
            if ($registered = self::getRegistered()) {
                foreach ($registered as $contentType) {
                    if (in_array($type, (array)$contentType->indieWebContentType)) {
                        return $contentType;
                    }
                }
            }

            return false;
        }

        /**
         * Retrieves the icon associated with this content type
         *
         * @param  int $width The width of the icon to be returned. (Returned icon may not be the exact width.)
         * @return string The public URL to the content type.
         */
        function getIcon()
        {
            $t      = \Idno\Core\Idno::site()->template();
            $result = $t->draw('entity/' . $this->getEntityClass(true) . '/icon');
            if (!$result) {
                $result = $t->draw('entity/' . $this->getEntityClassName() . '/icon');
            }

            return $result;
        }

        /**
         * Returns the namespace-free entity class associated with this content type
         *
         * @return string
         */
        function getEntityClassName()
        {
            $class = $this->getEntityClass();

            return substr($class, strrpos($class, '\\') + 1);
        }

        /**
         * Create an object with the entity class associated with this content type
         *
         * @return \Idno\Common\Entity
         */
        function createEntity()
        {
            if (class_exists($this->entity_class)) {
                $entity = new $this->entity_class();

                return $entity;
            }

            return false;
        }

        /**
         * Retrieves the URL to the form to create a new object related to this content type
         *
         * @return string
         */
        function getEditURL()
        {
            return \Idno\Core\Idno::site()->config()->url . $this->camelCase($this->getEntityClassName()) . '/edit';
        }

    }

}

