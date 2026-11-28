<?php

namespace Tests\Pages {

    use Idno\Core\Webservice;

    /**
     * A reader or feed client holding a copy of a post from before an edit is sent the post again, one holding a current
     * copy is told so, and nobody who may not read a post is told it is unchanged.
     */
    class ConditionalGetTest extends \Tests\IdnoTestCase
    {
        private $toDelete = [];

        public function tearDown(): void
        {
            $old = $this->swapUser($this->admin());
            foreach ($this->toDelete as $entity) {
                $entity->delete();
            }
            $this->toDelete = [];
            $this->swapUser($old);
        }

        private function post($access)
        {
            $old    = $this->swapUser($this->user());
            $entity = new \IdnoPlugins\Text\Entry();
            $entity->setOwner($this->user());
            $entity->title = 'Conditional ' . md5(rand() . microtime(true));
            $entity->body  = 'Body text';
            $entity->setAccess($access);
            $this->assertNotEmpty($entity->save(true));
            $this->toDelete[] = $entity;
            $this->swapUser($old);

            return $entity;
        }

        private function fetch($url, $since)
        {
            return Webservice::get($url, null, ['If-Modified-Since: ' . gmdate('D, d M Y H:i:s \G\M\T', $since)]);
        }

        public function testEditedPostIsSentToAnOlderCopyAndNotToACurrentOne()
        {
            $entity  = $this->post('PUBLIC');
            $changed = (int)$entity->updated;
            $url     = $entity->getURL();

            $this->assertEquals(200, $this->fetch($url, $changed - 3600)['response'], 'A client with a copy from before the edit should be sent the post.');
            $this->assertEquals(304, $this->fetch($url, $changed)['response'], 'A client with a current copy should be told so.');
            $this->assertEquals(304, $this->fetch($url, $changed + 3600)['response']);
            $this->assertEquals(200, Webservice::get($url, null, ['If-Modified-Since: tomorrow'])['response'], 'A date that is no HTTP-date should not make the post look unchanged.');
        }

        public function testAPostTheViewerMayNotReadIsNeverReportedUnchanged()
        {
            $entity = $this->post('PRIVATE');
            $result = $this->fetch($entity->getURL(), (int)$entity->updated + 3600);

            $this->assertNotEquals(304, $result['response'], 'A visitor who may not read a post should not be told it is unchanged.');
            $this->assertStringNotContainsString('Body text', (string)$result['content']);
        }
    }
}
