<?php

/**
  The main Bonita template class.

  Handles templating.

  @package    Bonita
  @subpackage Templating
 */

namespace Idno\Core\Bonita {

    /**
     * The base of the site's template engine (`DefaultTemplate` extends it): it holds the template variables and the current
     * template type, and draws a template by name through the container's renderer.
     *
     * Set a variable with `$template->name = $value` or `$template->__(['name' => $value])`, which can be chained, then call
     * `draw('some/template')`. A template reads the variables as its own local variables.
     */
    class Templates implements \Idno\Templating\PhpTemplateContext
    {

        public $templateType = 'default';  // Which template type are we using?
        public $fallbackToDefault = true;  // When a template has no file for the current type, use the default type's
        public $vars = array();     // Template variables

        /**
         * Starts with the variables (and, from another Templates, the template type) of $initial: an array of variables or
         * another template to copy. Anything else starts empty.
         *
         * @param array|\Idno\Core\Bonita\Templates|false $initial The variables to start with, or a template to copy them from
         */

        function __construct($initial = false)
        {
            if ($initial instanceof \Idno\Core\Bonita\Templates) {
                $this->vars = $initial->vars;
                $this->templateType = $initial->templateType;
            } else if (is_array($initial)) {
                $this->vars = $initial;
            }
        }

        /**
         * Magic method to set template variables
         *
         * An empty name is ignored.
         *
         * @param string $name  Name of variable to set
         * @param mixed  $value Value
         */
        function __set($name, $value)
        {
            if (!empty($name)) {
                $this->vars[$name] = $value;
            }
        }

        /**
         * Magic method to get stored template variable
         *
         * @param  string $name Name of variable to retrieve
         * @return mixed Variable value or null on failure
         */
        function __get($name)
        {
            if (array_key_exists($name, $this->vars)) {
                return $this->vars[$name];
            }
            return null;
        }

        /**
         * Chainable function to allow variables to be added as an array.
         *
         * @param  array $vars Variables to add to the template (eg array('name1' => 'value1', 'name2' => 'value2'))
         * @return $this the template object
         */
        function __($vars)
        {
            if (!empty($vars) && is_array($vars)) {
                foreach ($vars as $var => $value) {
                    // a template variable, whatever its name: never the object's own vars, templateType or fallbackToDefault
                    if (!empty($var)) {
                        $this->vars[$var] = $value;
                    }
                }
            }
            return $this;
        }

        /**
         * Draws a template by name with the current variables and template type. Plugin and theme extensions are not
         * applied here: `DefaultTemplate::draw()` does that.
         *
         * @param  string  $templateName Name of the template element to draw
         * @param  boolean $returnBlank  If true, returns a blank string on failure; otherwise false
         * @return string|false Rendered template element or false, depending on $returnBlank
         */
        function draw($templateName, $returnBlank = true)
        {
            $result = $this->renderer()->draw((string)$templateName, fn () => $this->vars, fn () => $this->getTemplateType(), $this, false, fn () => $this->fallbackToDefault);
            if ($result !== null) {
                return $result;
            }
            // The template doesn't exist (or its name is refused): a blank string
            if ($returnBlank) {
                return '';
            }
            return false;
        }

        /**
         * Draws only what plugins and themes registered for a template name (prepends, extensions and added content),
         * for the `slot()` function of a Twig template
         *
         * @param  string $name The template name the plugins and themes registered content for
         * @return string The drawn content, empty when nothing was registered for the name
         */
        function drawSlot($name)
        {
            return $this->renderer()->drawSlot((string)$name, fn () => $this->vars, fn () => $this->getTemplateType(), $this, fn () => $this->fallbackToDefault);
        }

        /**
         * A copy of this template whose variables are the given ones
         *
         * @param  array $vars The variables the copy has instead of this template's
         * @return static The copy; this template is left unchanged
         */
        function withVars(array $vars): static
        {
            $copy = clone $this;
            $copy->vars = $vars;
            return $copy;
        }

        /**
         * Removes the named template variables (see PhpTemplateContext).
         *
         * @param array $names The names of the variables to remove
         */
        function forgetVariables(array $names): void
        {
            foreach ($names as $name) {
                unset($this->vars[$name]);
            }
        }

        /**
         * The class template files are bound to: this one, so that `$this` in a template reaches what a Bonita
         * template always reached
         *
         * @return string The class name (this class), used as the scope of template files
         */
        function phpTemplateScope(): string
        {
            return self::class;
        }

        /**
         * The renderer that finds and draws template files
         *
         * @return \Idno\Templating\TemplateRenderer The container's renderer for template files
         */
        protected function renderer()
        {
            return \Idno\Core\Idno::container()->get(\Idno\Templating\TemplateRenderer::class);
        }

        /**
         * Draws the shell template
         *
         * @param bool   $echo  If set to true (by default), echoes the page with its Content-Length and EXITS; otherwise returns it
         * @param string $shell Optional override of the page shell template to be used
         * @return string|false|void the drawn page when not echoing
         */
        function drawPage($echo = true, $shell = 'shell')
        {
            if ($echo) {

                $content = $this->draw($shell);
                header('Content-Length: ' . strlen($content));

                // Break long output to avoid an Apache performance bug
                $split_output = str_split($content, 1024);

                foreach ($split_output as $chunk) {
                    echo $chunk;
                }

                exit;
            } else {
                return $this->draw($shell);
            }
        }

        /**
         * Returns the current template type
         *
         * @return string Name of the current template ('default' by default)
         */
        function getTemplateType()
        {
            return $this->templateType;
        }

        /**
         * Sets the current template type. The name is refused (nothing changes) when it is not text, is not a type a request may
         * select, or has no templates. `modern` is the same as `default`.
         *
         * @param  string $templateType The name of the template type you wish to use
         * @return bool whether the type was set
         */
        function setTemplateType($templateType)
        {
            if (!is_string($templateType)) {
                return false;
            }
            $templateType = \Idno\Templating\TemplateName::normaliseType($templateType);
            if ($templateType === null || !\Idno\Templating\TypeChain::selectable($templateType)) {
                return false;
            }
            if (in_array(strtolower($templateType), ['default', 'modern'], true)) {
                // The web page is drawn from `modern` files first anyway (a third-party plugin's), so `modern` is the default type
                $templateType = 'default';
            }
            if ($this->templateTypeExists($templateType)) {
                $this->templateType = $templateType;
                return true;
            }
            return false;
        }

        /**
         * Does the specified template type exist?
         *
         * @param  string $templateType Name of the template type
         * @return bool True when the name is text and a template type of that name exists; false otherwise
         */
        function templateTypeExists($templateType)
        {
            if (!is_string($templateType)) {
                return false;
            }
            $templateType = \Idno\Templating\TemplateName::normaliseType($templateType);
            if ($templateType === null) {
                return false;
            }
            return \Idno\Core\Idno::container()->get(\Idno\Templating\TemplateLocator::class)->typeExists($templateType);
        }

    }

}
