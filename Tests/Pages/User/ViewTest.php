<?php

namespace Tests\Pages\User {

    use Idno\Core\Idno;

    /** A webmention sent to a member's profile address is found by the router and accepted. */
    class ViewTest extends \Tests\IdnoTestCase
    {
        function testWebmentionContent()
        {
            $user = $this->user();

            $source = 'http://karenpage.dummy/looking-for-information-' . md5(time() . rand(0, 9999));
            $target = $user->getURL();

            $sourceContent = <<<EOD
<div class="h-entry">
  <a class="p-author h-card" href="http://karenpage.dummy/">Karen Page</a>
  <span class="p-name e-content">
    Hey <a href="$target">You</a> I'm trying to get some information on Frank Castle
  </span>
</div>
EOD;

            $sourceMf2 = (new \Mf2\Parser($sourceContent, $source))->parse();
            $sourceResp = ['response' => 200, 'content' => $sourceContent];

            // the mention goes where the webmention endpoint sends it: the page the target address is, and that page's receiver
            $found = Idno::container()->get(\Idno\Http\Webmention\WebmentionTargets::class)->resolve($target);
            $this->assertNotNull($found, 'the profile address is a page that takes webmentions');
            $this->assertSame('Idno\Pages\User\View', $found->page);
            $result = Idno::container()->get(\Idno\Http\Controller\ProfileController::class)
                ->receiveWebmention($found->route, $found->arguments, new \Idno\Http\Webmention\ReceivedWebmention($source, $target, $sourceResp, $sourceMf2));

            $this->assertTrue($result, 'webmentionContent should return true for a valid mention.');
        }
    }
}
