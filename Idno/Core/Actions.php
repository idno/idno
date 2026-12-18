<?php

    /**
     * Action management class
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Core {

    /**
     * Draws links and forms that change something when clicked, with the form token filled in.
     *
     * A link that deletes or changes a post must be sent as a POST with the session's form token, not as a
     * plain link a stranger could point you at. `createLink()` draws such a link, `createForm()` wraps your own
     * fields in a signed form, and `signForm()` gives you just the token field.
     */
    class Actions extends \Idno\Core\Bonita\Forms
    {

        /**
         * Draws a link that submits a hidden form to $pageurl with the data in $data.
         *
         * @param  string $pageurl URL of the page to point to
         * @param  string $label   The text of the link
         * @param  array  $data    Array of name:value pairs that will be submitted to $pageurl
         * @param  array  $options Overrides for the drawn link: `class`, `title`, `method` (see linkMethod()),
         *                         `confirm` (true asks first) and `confirm-text` (the question asked).
         * @return string The link's HTML.
         */
        function createLink($pageurl, $label, $data = array(), $options = array())
        {
            $params = array('url' => $pageurl, 'label' => $label, 'data' => $data, 'class' => '', 'confirm' => false, 'confirm-text' => \Idno\Core\Idno::site()->language()->_('Are you sure?'), 'title' => '');
            $params = array_merge($params, $options);

            // drawn on a copy: the variables of the link stay off the site's template object
            return (clone site()->template())->__($params)->draw('forms/link');
        }

        /**
         * How a link drawn by createLink() is sent: 'POST' (a hidden form that holds the form
         * token) or 'GET' (a plain link, with no form and no token).
         *
         * A browser sends a form as GET or POST only, and sends one that names any other method
         * as a GET, with every field, the form token included, in the address. So a link asked
         * for with PUT, DELETE or anything else is drawn as a POST, and that is logged once for
         * each method in a process.
         *
         * @param  mixed $method The 'method' option given to createLink()
         * @return string 'POST' or 'GET'
         */
        static function linkMethod($method)
        {
            static $logged = [];

            $method = is_string($method) ? strtoupper(trim($method)) : '';
            if ($method === 'GET') {
                return 'GET';
            }
            if ($method !== '' && $method !== 'POST') {
                $name = preg_replace('/[^A-Z]/', '?', substr($method, 0, 16));
                if (empty($logged[$name])) {
                    $logged[$name] = true;
                    site()->logging()->warning('An action link was asked for with the method ' . $name . ', which a browser cannot send from a link or a form. It was drawn as a POST.');
                }
            }

            return 'POST';
        }

        /**
         * Draws a POST form that carries the form token and posts to $pageurl.
         *
         * @param  string $pageurl URL of the page to post to
         * @param  string $body    The HTML put inside the form, which the caller has already escaped
         * @return string The form's HTML.
         */
        function createForm($pageurl, $body)
        {
            // drawn on a copy: the body stays off the site's template object. The form posts to $pageurl (the template reads
            // `action` and `method`, which this once left to whatever an earlier draw had left on the site's template).
            return (clone site()->template())->__(array('body' => $body, 'action' => $pageurl, 'method' => 'post'))->draw('forms/action');
        }

        /**
         * Draws only the hidden token fields, for a form you write yourself instead of using createForm().
         *
         * @param  string $pageurl The URL of the page the form posts to
         * @return string The fields' HTML, to put inside your form.
         */
        function signForm($pageurl)
        {
            return site()->template()->__(array('action' => $pageurl, 'time' => time()))->draw('forms/token');
        }

    }

}

