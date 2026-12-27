<?php

namespace Idno\Core\Templating {

    /**
     * Data attributes that a plugin asks to have printed on the HTML of every object of one type (`note`, `photo`, and so on),
     * plus the file modification time used to bust caches. Used by `DefaultTemplate`.
     */
    trait Data
    {

        /**
         * Stores data attributes to be attached to a particular object type
         *
         * Adding the same label again replaces its value.
         *
         * @param string $objectType An activity streams object type ('article', 'note', 'photo', etc)
         * @param string $label      The attribute name without the `data-` prefix
         * @param string $value      The attribute value, printed inside quotes
         */
        function addDataToObjectType($objectType, $label, $value)
        {
            if (empty($this->object_data[$objectType])) {
                $this->object_data[$objectType] = [$label => $value];
            } else {
                $this->object_data[$objectType][$label] = $value;
            }
        }

        /**
         * Returns an array of data attributes to be attached to a particular object type
         *
         * @param  string $objectType An activity streams object type ('article', 'note', 'photo', etc)
         * @return array label => value; empty when none were added
         */
        function getDataForObjectType($objectType)
        {
            if (!empty($this->object_data[$objectType])) {
                return $this->object_data[$objectType];
            }
            return [];
        }

        /**
         * Returns a string of data attributes to be attached to the HTML of a particular object type, as `data-label="value"`
         * separated by spaces. The values are escaped with addslashes(), which does not make a value safe inside an HTML
         * attribute, so only a plugin's own fixed values belong here.
         *
         * @param  string $objectType An activity streams object type ('article', 'note', 'photo', etc)
         * @return string empty when there are none
         */
        function getDataHTMLAttributesForObjectType($objectType)
        {
            $attributes = [];
            if ($data = $this->getDataForObjectType($objectType)) {
                foreach ($data as $label => $value) {
                    $attributes[] = 'data-' . $label . '="'.addslashes($value).'"';
                }
            }
            return implode(' ', $attributes);
        }

        /**
         * Get the modified time of a file of the site.
         * Primarily used by cache busting, this method returns when a file was last modified.
         *
         * @param  string $file The file, relative to the site's install directory.
         * @return int Unix time of the file's last change; 0 (and a PHP warning) when the file does not exist
         */
        public function getModifiedTS($file)
        {
            $file = trim($file, '/ ');
            $path = \Idno\Core\Idno::site()->config()->getPath();
            $ts = filemtime($path . '/' . $file);
            return (int)$ts;
        }
    }

}
