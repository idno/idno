<?php


namespace Idno\Entities;

/**
 * Something a record can offer when it may need to become another kind of record (an instance of a parent or
 * child class) without losing its history. The Mutate trait implements it.
 */
interface Mutable
{

    /**
     * Turns the record into an instance of a parent or child class, keeping its id and everything stored on it. For
     * example a RemoteUser who joins the site becomes a local User with the same history. The stored record changes
     * at once, so be sure the target class is right.
     *
     * @param  string $targetClass The class name and namespace
     * @return \Idno\Common\Entity|null The record as the new class, or null when it could not be changed
     */
    public function mutate(string $targetClass): ? \Idno\Common\Entity;
}
