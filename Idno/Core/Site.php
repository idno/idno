<?php

namespace Idno\Core;

use Idno\Common\Entity;
use Idno\Core\Idno;

/**
 * The stored record that describes this site: one row in the `site` collection, found by its `domain`.
 *
 * Idno creates and loads it while it starts (see the site's details in `Idno\Core\Idno`). It exists so the
 * site has a record id of its own that other records can point to, and is not something a plugin normally
 * creates.
 */
#[\Idno\Storage\Attribute\AsEntity('site', collection: 'site')]
#[\Idno\Storage\Attribute\IndexedField('domain')]
class Site extends Entity
{

    private $collection = 'site';
    static $retrieve_collection = 'site';

    /**
     * The name of the collection the site's record lives in.
     *
     * @return string Always `site`.
     */
    function getCollection()
    {
        return $this->collection;
    }

    /**
     * The record id of the site.
     *
     * @return string|null The id, or null while the record has not been saved.
     */
    public function uuid() : ? string
    {

        if (!empty($this->_id)) {
            return $this->_id;
        }

        return null;
    }
}
