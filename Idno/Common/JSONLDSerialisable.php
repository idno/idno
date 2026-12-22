<?php

namespace Idno\Common;

/**
 * Something that can describe itself as JSON-LD (structured data in the schema.org vocabulary), for search engines and
 * other readers that want more than the page's HTML.
 */
interface JSONLDSerialisable
{

    /**
     * Describes the object as a JSON-LD array, ready to be encoded as JSON.
     *
     * @param  array $params Options the caller wants to pass along; what they mean is up to the implementation
     * @return array
     */
    public function jsonLDSerialise(array $params = []);
}
