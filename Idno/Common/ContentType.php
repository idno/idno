<?php

    /**
     * A kind of post a member can make (note, article, photo, event and so on), described once and registered
     * with the site.
     *
     * A content type ties together the entity class that stores the post, the title and icon shown in the
     * "new post" picker, the form that edits it and the address it lives at. A plugin normally has one, named
     * `IdnoPlugins\<Name>\ContentType`, and Plugin::registerContentTypes() registers it when the plugin loads.
     * To register one yourself, call `ContentType::register(MyType::class)`. Set `$entity_class` and `$title`
     * in a subclass and override only what differs.
     */

namespace Idno\Common {

    /**
     * A kind of post a member can make, with the entity class that stores it, its title and icon, and its form.
     */
    class ContentType extends Component
    {

        /** @var array<int, ContentType> every registered content type, in registration order */
        static public $registered = array();

        /** @var array<string, ContentType>|null the names of the content types in every language a catalogue ships, built when first needed */
        private static $namesInEveryLanguage = null;
        /** @var string the entity class that stores a post of this type (the generic object type by default) */
        public $entity_class = 'Idno\\Entities\\BaseObject';
        /** @var string the class that handles requests for this type (current pages do not read it; plugins may still set it) */
        public $handler_class = 'Idno\\Common\\ContentType';
        /** @var string the English name of the type, translated when shown */
        public $title = 'Content type';
        /** @var array<int, string> the IndieWeb post types this type stands for ('note', 'reply', 'rsvp' and so on) */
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

        /** @var bool whether this content type is offered in the "new post" menu */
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
         * @return bool True when the form is drawn inside the wrapper
         */
        function drawsFormInEditWrapper()
        {
            return (bool) $this->editWrapper;
        }

        /**
         * The title of the site's form of this content type for a post: a new one, or one that is stored.
         *
         * @param  \Idno\Common\Entity $entity The post the form is for; it is a new post when it has no `_id`
         * @return string The translated title: "New <type>" for a new post, "Edit <type>" for a stored one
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
         * @param  \Idno\Common\Entity $entity The post the form is for
         * @param  \Closure             $input  Takes a field's name and gives the request's value for it as text, or null
         * @return array The variables, by name
         */
        function formVariables(\Idno\Common\Entity $entity, \Closure $input)
        {
            return ['object' => $entity];
        }

        /**
         * A new post of this content type, which the site's form describes before it is saved. It is also built when a form is posted, so it must have NO
         * side effect (nothing fetched, nothing stored): whatever fills the form from the request belongs in formVariables(), which only drawing the form calls.
         *
         * @return \Idno\Common\Entity|false The new entity, or false when the entity class does not exist
         */
        function newEntity()
        {
            return $this->createEntity();
        }

        /**
         * The registered content type a name or address belongs to: matched against the English source and its aliases,
         * then the reader's translated names, and only when neither fits, the translated names in every language a
         * catalogue ships (so an address saved or shared from a page in another language still finds its type).
         * That last step reads every language's catalogues once for the process, into one map of names to types
         * (nothing is kept by the value asked for), and lets the catalogues go; a later miss is answered from the map, which the cache pool keeps
         * (under a key made of the content types and the catalogue files, so a request for a name that is not one reads no catalogue).
         *
         * @param  mixed $name A name or the address form of one; anything but valid UTF-8 text finds nothing
         * @return ContentType|null The content type, or null when none has that name
         */
        private static function findByName($name)
        {
            if (!is_string($name) || !mb_check_encoding($name, 'UTF-8')) {
                return null;
            }
            $normalise = static fn ($value) => str_replace(' ', '', trim(mb_strtolower((string) $value, 'UTF-8')));
            // (an address kept as a slug is percent-encoded: a name with an accented letter is stored as `%C3%89v...`)
            $wanted    = $normalise(str_contains($name, '%') ? urldecode($name) : $name);
            if ($wanted === '' || !($registered = self::getRegistered())) {
                return null;
            }
            $search = static function (bool $translated) use ($registered, $normalise, $wanted) {
                foreach ($registered as $contentType) {
                    if (!($contentType instanceof ContentType)) {
                        continue;
                    }
                    foreach ($contentType->addressNames($translated) as $candidate) {
                        if ($wanted === $normalise($candidate)) {
                            return $contentType;
                        }
                    }
                }

                return null;
            };
            $language = \Idno\Core\Idno::site()->language();
            if (($found = $search(false)) || ($language->getLanguage() !== 'en_US' && ($found = $search(true)))) {
                return $found;
            }
            $found = self::namesInEveryLanguage($registered, $normalise)[$wanted] ?? null;

            return $found !== null && in_array($found, $registered, true) ? $found : null;
        }

        /**
         * The key of the kept map of names (see namesInEveryLanguage()): a digest of the registered types and their names and of every catalogue
         * file, so a change makes a new key. Null when a registered translation cannot tell what it holds: nothing is then kept.
         *
         * @return string|null The cache key, or null when nothing can be kept
         */
        public static function namesCacheKey()
        {
            $part = \Idno\Core\Idno::site()->language()->catalogueFingerprint();
            if ($part === null) {
                return null;
            }
            $descriptors = array();
            foreach (self::getRegistered() as $contentType) {
                $descriptors[] = $contentType instanceof ContentType ? array(get_class($contentType), $contentType->categoryTitleSource(), array_values((array) $contentType->categoryTitleAliases)) : null;
            }

            return 'contenttype_names_' . sha1(json_encode(array($descriptors, $part)));
        }

        /**
         * Every registered content type's names (and aliases) in each language a catalogue ships, normalised, to the type (the first
         * in registration order, then in locale order, keeps a name two types share). Built once for the process.
         *
         * @param  array<int, mixed> $registered The registered content types, by position
         * @param  callable          $normalise  Takes a name and returns it in the form used as a key of the map (lower case, no spaces)
         * @return array<string, ContentType> The content type for each normalised name
         */
        private static function namesInEveryLanguage($registered, callable $normalise)
        {
            if (self::$namesInEveryLanguage === null) {
                $language = \Idno\Core\Idno::site()->language();
                // Kept in the cache pool, so that a request for an address that names no type does not read every language's catalogues: under
                // a key made of what the map is built from (the types and their names, every catalogue file), so that a change makes a new one.
                $key = self::namesCacheKey();
                if ($key !== null) {
                    $kept = \Idno\Core\Idno::site()->cache()->load($key);
                    if (is_array($kept)) {
                        $map = array();
                        foreach ($kept as $name => $position) {
                            if (isset($registered[$position]) && $registered[$position] instanceof ContentType) {
                                $map[(string) $name] = $registered[$position];
                            }
                        }

                        return self::$namesInEveryLanguage = $map;
                    }
                }
                $map      = array();
                foreach ($language->knownLocales() as $locale) {
                    $language->inLocale($locale, static function () use ($registered, $normalise, &$map) {
                        foreach ($registered as $contentType) {
                            if ($contentType instanceof ContentType) {
                                foreach ($contentType->addressNames(true) as $name) {
                                    $map[$normalise($name)] ??= $contentType;
                                }
                            }
                        }
                    });
                }
                unset($map['']);
                self::$namesInEveryLanguage = $map;
                \Idno\Translation\CatalogueLoader::keepOnly((string) $language->getLanguage());
                if ($key !== null) {
                    $positions = array();
                    foreach ($map as $name => $contentType) {
                        $position = array_search($contentType, array_values($registered), true);
                        if (is_int($position)) {
                            $positions[$name] = $position;
                        }
                    }
                    \Idno\Core\Idno::site()->cache()->store($key, $positions, 86400);
                }
            }

            return self::$namesInEveryLanguage;
        }

        /**
         * The names this content type answers to: its English source and aliases, or the same in the reader's language.
         *
         * @param  bool $translated True for the names in the reader's language, false for the English source names
         * @return array<int, string> The names, not yet normalised
         */
        private function addressNames($translated)
        {
            if (!$translated) {
                return array_merge(array($this->categoryTitleSource()), array_values((array) $this->categoryTitleAliases));
            }
            $names = array($this->getCategoryTitle());
            foreach ((array) $this->categoryTitleAliases as $alias) {
                $names[] = \Idno\Core\Idno::site()->language()->get($alias);
            }

            return $names;
        }

        /**
         * The English title that is this content type's address: its category title, else its title, untranslated.
         *
         * @return string The untranslated category title, or the title when there is none
         */
        private function categoryTitleSource()
        {
            return (string) (!empty($this->category_title) ? $this->category_title : $this->title);
        }

        /**
         * Turns a title into the form used in an address: lower case, spaces removed, percent-encoded.
         *
         * @param  mixed $title The title to turn into an address
         * @return string The title in lower case with spaces removed, percent-encoded
         */
        private static function slugOf($title)
        {
            return urlencode(strtolower(str_replace(' ', '', (string) $title)));
        }

        /**
         * Gets all ContentType objects registered with the site, in registration order.
         *
         * @return array<int, ContentType> The registered content types
         */
        static function getRegistered()
        {
            return self::$registered;
        }

        /**
         * Returns a version of this content type's category title suitable for including in a URL.
         * It is built from the untranslated title, so it is the same in every language.
         *
         * @return string The address form of the category title
         */
        function getCategoryTitleSlug()
        {
            return self::slugOf($this->categoryTitleSource());
        }

        /**
         * Describes this content type as a category (eg "photos"), translated: the `category_title` property when the
         * type sets one, otherwise its title.
         *
         * @return string The translated category title
         */
        function getCategoryTitle()
        {
            if (!empty($this->category_title)) {
                return \Idno\Core\Idno::site()->language()->get($this->category_title);
            }

            return \Idno\Core\Idno::site()->language()->get($this->getTitle());
        }

        /**
         * The name of this content type in the site's language (for example "Photo").
         *
         * @return string The translated title
         */
        function getTitle()
        {
            return \Idno\Core\Idno::site()->language()->get($this->title);
        }

        /**
         * Returns a short human-readable description for the content type picker.
         * Override in plugin ContentType subclasses.
         *
         * @return string The description, empty by default
         */
        function getDescription()
        {
            return '';
        }

        /**
         * Returns a Lucide icon name for the content type picker.
         * This is separate from getIcon(), which returns drawn markup.
         * Override in plugin ContentType subclasses.
         *
         * @return string The icon's name
         */
        function getIconName()
        {
            return 'file-text';
        }

        /**
         * Gets the name of the entity class that stores a post of this content type.
         *
         * @param  bool $convert_slashes If true, backslashes become forward slashes, the form used in template names (false by default)
         * @return string The entity class name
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
         * Finds the registered content type that stores a given entity class, either as its own entity class or as one it lists beside it.
         *
         * @param  string $class A fully qualified entity class name
         * @return bool|ContentType The content type, or false when no registered type claims the class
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
         * @return array<int, string> The entity class names, the type's own first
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
         * @param  string $title The category name, or one of its aliases
         * @return array<int, string> none when no content type has the name
         */
        static function categoryTitleToClasses($title)
        {
            if (!is_string($title)) {
                return array();
            }
            $type = self::findByName($title);

            return $type ? $type->getEntityClasses() : array();
        }

        /**
         * Given a content type category name (the form used in addresses such as `/content/photos`), gets the
         * type's entity class.
         *
         * @param  string $friendly_name The category name as it appears in the address
         * @return bool|string The class name, or false when no content type has that name or the value is not text
         */
        static function categoryTitleToClass($friendly_name)
        {
            $type = is_string($friendly_name) ? self::findByName($friendly_name) : null;

            return $type ? $type->getEntityClass() : false;
        }

        /**
         * Registers a content type so members can create and edit posts of it. The class is constructed here.
         *
         * @param  string $class The name of a class that extends Idno\Common\ContentType
         * @return bool True when the type was registered, false when the class does not exist or is not a content type
         */
        static function register($class)
        {
            if (class_exists($class)) {
                if (is_subclass_of($class, 'Idno\\Common\\ContentType')) {
                    $contentType        = new $class();
                    self::$registered[] = $contentType;
                    self::$namesInEveryLanguage = null;

                    return true;
                }
            }

            return false;
        }

        /**
         * Gets the entity classes of every registered content type (each type's entity class and the classes it lists beside it), without duplicates.
         *
         * @return array<int, string> The entity class names of every registered content type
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
         * Gets the address form of the category title of every registered content type.
         *
         * @return array<int, string> The category slugs, in registration order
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
         * Given an IndieWeb post type ('note', 'reply', 'rsvp', etc), finds the first registered content type that
         * lists it in its `indieWebContentType` property.
         *
         * @param  string $type The IndieWeb post type
         * @return \Idno\Common\ContentType|false The content type, or false when none claims the post type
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
         * Draws the icon of this content type with the `entity/<class>/icon` template (looked up by the
         * full class name, then by the short one).
         *
         * @return string The drawn icon markup, empty when the type has no icon template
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
         * @return string The class name without its namespace
         */
        function getEntityClassName()
        {
            $class = $this->getEntityClass();

            return substr($class, strrpos($class, '\\') + 1);
        }

        /**
         * Builds a new, unsaved entity of this content type's entity class.
         *
         * @return \Idno\Common\Entity|false The entity, or false when the class does not exist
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
         * Gets the address of the form that creates a new post of this content type, for example
         * `https://example.com/note/edit` for the Note plugin.
         *
         * @return string The address of the new-post form
         */
        function getEditURL()
        {
            return \Idno\Core\Idno::site()->config()->url . $this->camelCase($this->getEntityClassName()) . '/edit';
        }

    }

}

