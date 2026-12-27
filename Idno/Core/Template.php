<?php

namespace Idno\Core {

    /**
     * What a template engine must offer the site: drawing a named template, wrapping a page in its shell, and letting a
     * plugin add to, put before or replace what another template draws. The site's engine is `DefaultTemplate`; reach it
     * with `site()->template()`.
     *
     * A template name is a path such as `entity/note` or `shell`. A plugin's template of the same name as a core
     * template takes its place for that plugin's pages, and `extendTemplate()` lets one template add output after
     * another's without replacing it.
     */
    interface Template
    {

        /**
         * Override a page shell based on the page root.
         *
         * @param string $path_root Url base, e.g. 'settings'
         * @param string $shell     The shell, e.g. 'settings-shell'
         */
        public function addUrlShellOverride($path_root, $shell);

        /**
         * Extension-aware version of the template drawing function
         *
         * @param  string $templateName Name of the template, such as 'entity/note'
         * @param  bool   $returnBlank  Should we return a blank string if the template doesn't exist? (Defaults to true)
         * @param  bool   $replacements Should we honor template replacements? (Defaults to true)
         * @return false|string the drawn output; a template that does not exist gives '' when $returnBlank is true, false otherwise
         */
        function draw($templateName, $returnBlank = true, $replacements = true);

        /**
         * Draws the page shell.
         *
         * @param  bool $echo Print the page (true) or return it (false)
         * @param  string $shell Optional override of the page shell template to be used
         * @return false|string The drawn page when not echoing
         */
        function drawPage($echo = true, $shell = 'shell');

        /**
         * Draw syndication buttons relating to a particular content type
         *
         * @param  string $content_type Content type (such as 'note') whose syndication services are drawn
         * @param  array  $posse_links  containing Entity::getPosseLinks()
         * @return false|string The drawn buttons
         */
        function drawSyndication($content_type, $posse_links = []);

        /**
         * Draws generic pagination suitable for placing somewhere on a page (offset is drawn from the 'offset' input variable)
         *
         * @param  int   $count          Number of items in total (across all pages)
         * @param  int   $items_per_page Number of items you're displaying per page
         * @param  array $vars           Additional template variables
         * @return string The drawn pagination, or '' when everything fits on one page
         */
        function drawPagination($count, $items_per_page = null, array $vars = []);

        /**
         * Extend a template with another template. eg, template "plugin/atemplate"
         * could extend "core/atemplate"; if this is the case, the results of
         * $template->draw('plugin/atemplate') will be automatically appended to
         * the end of the results of $template->draw('core/atemplate').
         *
         * @param string $templateName          The template that is extended
         * @param string $extensionTemplateName The template whose output is added after it
         * @param bool   $to_front              If set, this will add the template to the beginning of the template queue
         * @param string $templateType          The template type (such as 'default' or 'json') this applies to; '*' for all
         */
        function extendTemplate($templateName, $extensionTemplateName, $to_front = false, $templateType = '*');

        /**
         * Prepend a template with another template. eg, template "plugin/atemplate"
         * could prepend "core/atemplate"; if this is the case, the results of
         * $template->draw('plugin/atemplate') will be automatically placed in front of
         * the results of $template->draw('core/atemplate').
         *
         * @param string $templateName        The template that is prepended to
         * @param string $prependTemplateName The template whose output is placed in front of it
         * @param bool   $to_front            If set, this will add the template to the beginning of the template queue
         */
        function prependTemplate($templateName, $prependTemplateName, $to_front = false);

        /**
         * Replace a core template with another template. eg, template "plugin/atemplate"
         * could replace "core/atemplate"; if this is the case, the results of
         * $template->draw('plugin/atemplate') will be displayed instead of
         * $template->draw('core/atemplate'). Usually this isn't required - Idno replaces
         * templates automatically if you create one in your plugin with the same name -
         * but this function enables conditional replacements.
         *
         * @param string $templateName            The template that is replaced
         * @param string $replacementTemplateName The template drawn instead
         * @param string $templateType  The template type this applies to; '*' for all
         */
        function replaceTemplate($templateName, $replacementTemplateName, $templateType = '*');

        /**
         * Extends a given template with pre-rendered content. All pre-rendered content will be drawn after
         * template-driven content.
         *
         * @param string $templateName The template that is extended
         * @param string $content      The pre-rendered output to add
         */
        function extendTemplateWithContent($templateName, $content);

        /**
         * Sets the current template type
         *
         * @param string $templateType The name of the template type you wish to use, such as 'default' or 'json'
         */
        function setTemplateType($templateType);

        /**
         * Sets the template type based on various environmental factors
         */
        function autodetectTemplateType();

    }

}