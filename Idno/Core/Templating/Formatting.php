<?php


namespace Idno\Core\Templating {

    use \Idno\Core\Idno;

    /**
     * Text clean-up for templates: adding paragraphs and sanitising HTML. Used by `DefaultTemplate`.
     */
    trait Formatting
    {

        /**
         * Automatically adds paragraph tags (etc) to a given piece of unformatted or semi-formatted text. The
         * `text/format` event runs first, so a plugin can change the text before the paragraphs are added.
         *
         * @param  string $html Unformatted or semi-formatted text
         * @return string The text with paragraph tags added
         */
        function autop($html)
        {
            $html = Idno::site()->events()->triggerEvent('text/format', [], $html);

            $autop = new \mapkyca\autop\MrClayAutoP();

            // <wbr> has no closing tag; some builds of the XML library write one when the paragraphs are put back together
            return str_replace('</wbr>', '', $autop->process($html));
        }

        /**
         * Wrapper for those on UK spelling: the same as `sanitize_html()`.
         *
         * @param  string $html The HTML to clean
         * @return string The cleaned HTML
         */
        function sanitise_html($html)
        {
            return $this->sanitize_html($html);
        }

        /**
         * Sanitize HTML in a large block of text, removing XSS and other vulnerabilities.
         * This works only by triggering the `text/filter` event: the text comes back as it went in unless a listener (the
         * site's HTML purifier is one) filters it.
         *
         * @param  string $html The HTML to clean
         * @return string The text as the `text/filter` listeners left it
         */
        function sanitize_html($html)
        {
            $html = Idno::site()->events()->triggerEvent('text/filter', [], $html);

            return $html;
        }
    }
}