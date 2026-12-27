<?php

namespace Tests\Pages {

    use Idno\Core\Idno;
    use Idno\Core\Webservice;

    /**
     * A post listed on a member's profile is drawn as a list item: no comment block and no
     * in-reply-to marker, which only the post's own page has. The profile is the "permalink" of
     * the member, so a post has to ask whether the page is ITS permalink, not whether the page
     * is a permalink of anything.
     */
    class ProfileFeedViewTest extends \Tests\IdnoTestCase
    {

        private $toDelete = [];

        /** Deletes the posts the test made. */
        public function tearDown(): void
        {
            $old = $this->swapUser($this->admin());
            foreach ($this->toDelete as $entity) {
                $entity->delete();
            }
            $this->toDelete = [];
            $this->swapUser($old);
        }

        public function testPostOnProfileHasNoCommentBlockNorReplyMarkerButItsOwnPageHasBoth()
        {
            $member = $this->user();
            $old = $this->swapUser($member);

            $marker = 'linkmarker' . substr(md5(rand() . microtime(true)), 0, 10);
            $article = new \IdnoPlugins\Text\Entry();
            $article->setTitle('A profile feed article ' . $marker);
            $article->body = '<p>See http://example.org/' . $marker . '</p>';
            $article->setAccess('PUBLIC');
            $article->save();
            $this->toDelete[] = $article;
            $article->addAnnotation('reply', 'A Visitor', 'http://example.org/visitor', '', 'replymarker', 'http://example.org/reply-' . $marker, null, '', [], false);
            $this->swapUser($old);

            $profile = Webservice::get($member->getURL());
            $this->assertEquals(200, $profile['response'], 'The profile should load. If this is failing, you may need to set IDNO_DOMAIN.');
            $listed = (string) $profile['content'];
            $this->assertStringContainsString($marker, $listed, 'The post is listed on the profile.');
            $this->assertStringNotContainsString('idno-annotations', $listed, 'A listed post draws no comment block.');
            $this->assertStringNotContainsString('rel="in-reply-to"', $listed, 'A listed post marks nothing as a reply.');
            $this->assertStringNotContainsString('content="article"', $listed, 'The profile is not described to other sites as the last post listed.');
            $this->assertStringNotContainsString('name="DC.identifier"', $listed, 'The profile is not described to other sites as the last post listed.');

            // Control: its own page draws both
            $own = Webservice::get($article->getURL());
            $this->assertEquals(200, $own['response']);
            $this->assertStringContainsString('idno-annotations', (string) $own['content']);
            $this->assertStringContainsString('rel="in-reply-to"', (string) $own['content']);
        }
    }
}
