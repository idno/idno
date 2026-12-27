<?php

namespace Idno\Core\Templating {

    /**
     * Template variables and the page-wide flags templates ask about (is this a feed, is the visitor refused). Used by
     * `DefaultTemplate`.
     */
    trait Variables
    {

        /**
         * Document a form control and make it easily discoverable by the API: the control is added to the `formFields`
         * template variable, which the JSON form of a page prints. A name with `[` in it (a list field) collects each
         * documentation as one more entry.
         *
         * @param string $name   Name of the control
         * @param array  $values Array of form value. Common are 'type', 'description', 'id'
         */
        function documentFormControl($name, $values = [])
        {
            $vars = [];
            if (!empty($this->vars['formFields'])) {
                $vars = $this->vars['formFields'];
            }

            if (isset($vars[$name])) {
                $vars[$name][] = $values;
            } else {
                if (strpos($name, '[')===false) {
                    $vars[$name] = $values;
                } else {
                    $vars[$name][] = $values;
                }
            }

            $this->__(['formFields' => $vars]);
        }

        /**
         * Should we render as `h-feed`? True on the home page, content lists and tag pages, judged from the body classes.
         *
         * @return bool True when the body classes name the home page, a content list or a tag page
         */
        public function isHFeed()
        {
            $classes = \Idno\Core\Idno::site()->template()->getBodyClasses();
            return (strpos($classes, "homepage") || strpos($classes, "page-content") || strpos($classes, "page-tag"));
        }

        /**
         * Whether this page is the refusal a visitor of a private site is given (the site's 403 page, for someone who is not signed in): nothing it
         * links to is something that visitor can use.
         *
         * @return bool True when the site is private, nobody is signed in and the page is a 403
         */
        function visitorIsRefused()
        {
            $site = \Idno\Core\Idno::site();
            if (empty($site->config()->walled_garden) || $site->session()->isLoggedIn()) {
                return false;
            }
            $page   = $site->currentPage();
            $status = $page instanceof \Idno\Legacy\ControllerPage ? $page->response() : (http_response_code() ?: 200);

            return $status === 403;
        }

        /**
         * Sets up the variables the shell needs on this template: the current page and its owner, a `#tag | ` title prefix on a
         * tag page, a title made from the first words of the description when there is none, the page language, the `h-feed`
         * classes, whether the visitor was refused, and empty title and body when missing. The given variables are then added to
         * the template.
         *
         * @param  array $vars the variables for the page
         * @return \Idno\Core\Bonita\Templates this template, which now holds them
         */
        function formatShellVariables($vars)
        {

            // Get instance of current page for use further down the page
            if ($vars['currentPage'] = \Idno\Core\Idno::site()->currentPage()) {
                $vars['pageOwner'] = $vars['currentPage']->getOwner();
            }

            if (!empty($currentPage)) {
                $vars['hidenav'] = \Idno\Core\Idno::site()->embedded();
            }

            if ($tag = \Idno\Core\Idno::site()->template()->getTag()) {
                if (!empty($tag)) {
                    $vars['title'] = '#' . $tag . ' | ' . $vars['title'];
                }
            }

            $vars['description'] = isset($vars['description']) ? $vars['description'] : '';

            if (empty($vars['title']) && !empty($vars['description'])) {
                $vars['title'] = implode(' ', array_slice(explode(' ', strip_tags($vars['description'])), 0, 10));
            }

            // The language the page is in
            $vars['lang'] = \Idno\Core\Idno::site()->language()->htmlTag();

            // H-feed vars
            $vars['html_className'] = '';
            $vars['title_className'] = '';
            if ($this->isHFeed()) {
                $vars['html_className'] = ' class="h-feed"';
                $vars['title_className'] = ' class="p-name"';
            }

            // The refusal of a private site's visitor: its tab is named for the site, and the head leaves out what the visitor cannot use
            $vars['refused'] = $this->visitorIsRefused();
            if ($vars['refused'] && empty($vars['title'])) {
                $vars['title'] = (string) \Idno\Core\Idno::site()->config()->getTitle();
            }

            if (empty($vars['title'])) {
                $vars['title'] = '';
            }
            if (empty($vars['body'])) {
                $vars['body'] = '';
            }

            return $this->__($vars);
        }


    }
}
