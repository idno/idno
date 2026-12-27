<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Controller\Discovery;

use Idno\Http\Controller\MentionSearchController;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/DiscoveryDoubles.php';

/** The mention search answers the candidates for the typed name as JSON, and asks for an empty name when the name is not text. */
final class MentionSearchControllerTest extends TestCase
{
    public function testMentionsAreJson(): void
    {
        $candidates = new FixedCandidates();

        $response = (new MentionSearchController($candidates))(DiscoveryDoubles::context('/search/mentions.json?username=ad'));

        $this->assertSame('application/json', $response->headers->get('Content-Type'));
        $this->assertSame('[{"username":"ada","name":"Ada L","image":"https:\/\/example.com\/a.png"}]', $response->getContent());
        $this->assertSame(['ad'], $candidates->asked);
    }

    public function testANameThatIsNotTextIsAnEmptyOne(): void
    {
        $candidates = new FixedCandidates();

        (new MentionSearchController($candidates))(DiscoveryDoubles::context('/search/mentions.json?username[]=x'));
        (new MentionSearchController($candidates))(DiscoveryDoubles::context('/search/mentions.json'));

        $this->assertSame(['', ''], $candidates->asked);
    }
}
