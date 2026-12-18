<?php


namespace Idno\Core\Templating {

    /**
     * Builds the CSS classes that go on a page's body element, from the page class, the address and whether someone is signed in.
     * Used by `DefaultTemplate`; templates reach it as `$this->getBodyClasses()`.
     */
    trait Classes
    {

        /**
         * Retrieves a set of contextual body classes suitable for including in a shell template: the page's class name, then
         * `homepage` at the root, then one `page-` class for each step of the address (`/content/note` gives `page-content` and
         * `page-content-note`), then `logged-in` or `logged-out`. The classes come from the address the request was made to, so
         * a template treats the string as text to escape.
         *
         * @return string space-separated class names
         */
        function getBodyClasses()
        {
            $classes = '';
            $classes .= (str_replace('\\', '_', strtolower(\Idno\Core\Idno::site()->currentPage()->pageClassName())));
            if ($path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)) {
                if ($path == '/') {
                    $classes .= ' homepage';
                }
                if ($path = explode('/', $path)) {
                    $page_class = '';
                    foreach ($path as $element) {
                        if (!empty($element)) {
                            if (!empty($page_class)) {
                                $page_class .= '-';
                            }
                            $page_class .= $element;
                            $classes .= ' page-' . $page_class;
                        }
                    }
                }
            }

            if (\Idno\Core\Idno::site()->session()->isLoggedIn()) {
                $classes .= ' logged-in';
            } else {
                $classes .= ' logged-out';
            }

            return $classes;
        }
    }
}