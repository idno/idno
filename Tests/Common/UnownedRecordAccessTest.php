<?php

declare(strict_types=1);

namespace Tests\Common;

use IdnoPlugins\Status\Status;

/**
 * Catches: a visitor being taken for the owner of a record that has no owner (an empty viewer id equal to an empty owner), and so reading, or being let
 * into the access check of, a record that is not public.
 */
final class UnownedRecordAccessTest extends \Tests\IdnoTestCase
{
    public function testAVisitorCannotReadOrEditARecordThatHasNoOwnerAndIsNotPublic(): void
    {
        $admin = $this->admin();
        $this->swapUser($admin);
        $post = new Status();
        $post->body = 'A post nobody owns';
        $post->setAccess($admin->getID());
        $post->save(true);
        $post->owner = '';
        $this->assertFalse($post->getOwnerID(), 'a control: the record has no owner');
        $this->swapUser(null);
        try {
            $this->assertFalse($post->canRead(), 'a visitor is not its owner');
            $this->assertFalse($post->canRead(''));
            $this->assertFalse($post->inACL(), 'nor is it in their access lists');
            $this->assertFalse($post->canEdit());
        } finally {
            $this->swapUser($admin);
            $post->delete();
        }
    }
}
