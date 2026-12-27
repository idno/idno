<?php

    /**
     * A record for keeping data that has no entity class of its own, tagged with a `datatype` label of your choosing
     * so it can be found again. A plugin that only needs to keep a few settings or a list can use it instead of
     * defining a new entity class.
     *
     * `$item->setDatatype('my-plugin-cache'); $item->value = 5; $item->save();`, then later
     * `GenericDataItem::getByDatatype('my-plugin-cache')`.
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Entities {

    /**
     * A stored record that holds free-form data under a datatype label, for code that has no entity class of its own.
     */
    #[\Idno\Storage\Attribute\AsEntity('generic_data_item')]
    class GenericDataItem extends \Idno\Entities\BaseObject
    {
        /**
         * Finds the items with a given datatype label.
         *
         * @param  string $datatype The label set with setDatatype()
         * @param  array  $search   More search conditions
         * @param  array  $fields   Which fields to return (none: all)
         * @param  int    $limit    How many to return
         * @param  int    $offset   How many to skip
         * @return array The items found
         */
        public static function getByDatatype($datatype, $search = array(), $fields = array(), $limit = 10, $offset = 0)
        {
            $search = array_merge($search, ['datatype' => $datatype]);

            return static::getFromX(get_called_class(), $search, $fields, $limit, $offset);
        }

        /**
         * Labels this item with a datatype of your choosing. An item cannot be saved without one.
         *
         * @param string $datatype The label to find the item by later
         */
        public function setDatatype($datatype)
        {
            $this->datatype = $datatype;
        }

        /**
         * The item's datatype label, empty when it has none yet.
         *
         * @return string|null The label, or null when none has been set
         */
        public function getDatatype()
        {
            return $this->datatype;
        }

        /**
         * Saves the item.
         *
         * @param  bool $overrideAccess True to skip the check that the signed-in member may edit it
         * @return mixed What Entity::save() returns
         * @throws \Idno\Exceptions\TechnicalException When no datatype was set
         */
        public function save($overrideAccess = false)
        {
            if (empty($this->datatype)) {
                throw new \Idno\Exceptions\TechnicalException(\Idno\Core\Idno::site()->language()->_("GenericDataItem classes must have a datatype label set."));
            }

            return parent::save($overrideAccess);
        }
    }

}

