<?php

/**
 * Implements Mutable for an entity class: rewrites the stored record so it is an instance of another class in the
 * same family. Use it in an entity class that implements Mutable (see RemoteUser).
 */

namespace Idno\Entities;
use Idno\Core\Idno;
use Idno\Common\Entity;

/**
 * Gives an entity class the `mutate()` method that changes a stored record to another class of the same family.
 */
trait Mutate
{

    /**
     * Changes the stored record's class to `$targetClass` and returns it loaded as that class.
     *
     * In practice the class has to be the current class or one of its parents: the test meant to let a child class
     * through compares a class name with an object, so it never passes.
     *
     * @param  string $targetClass The class name and namespace
     * @return Entity|null The record as the new class, or null when it has no collection to be stored in
     * @throws \Idno\Exceptions\TechnicalException When the class is not a parent or child of this one
     */
    public function mutate(string $targetClass): ? Entity
    {

        // First, check that we're either a parent or a child
        if (!($this instanceof $targetClass) && !($targetClass instanceof $this)) {
            throw new \Idno\Exceptions\TechnicalException(Idno::site()->language()->_('%s is not a parent or child of %s', [$targetClass, get_called_class()]));
        }

        // Now do some witchcraft
        if ($this instanceof \Idno\Common\Entity) {
            if ($collection = $this->getCollection()) {
                $array = $this->saveToArray();

                $array['entity_subtype'] = $targetClass;

                $result = Idno::site()->db()->saveRecord($collection, $array);

                return Entity::getByID($result);
            }
        }

        return null;
    }
}
