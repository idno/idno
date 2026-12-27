<?php

declare(strict_types=1);

namespace IdnoPlugins\Moderation\Tests;

use Tests\Fixtures\RecordingMailTransport;
use Tests\Support\LogsIn;
use Tests\Support\PrivateSiteTestCase;

/**
 * A private site with the Moderation plugin enabled (the rig's own plugin list does not have it), an administrator and members, and helpers to make
 * posts and comments, to file reports and to read the mail the site sent. Not a test.
 */
abstract class ModerationSiteTestCase extends PrivateSiteTestCase
{
    use LogsIn;

    protected const PASSWORD = 'correct-horse-battery-9';

    /** @var array<string, string> handle => session cookie */
    private array $cookies = [];

    /** Enables the Moderation plugin, gives the site a sender address and a mail transport that records, and forgets earlier sessions. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->cookies = [];
        $this->assertTrue((bool) $this->runInSite('return \Idno\Core\Idno::site()->plugins()->enable("Moderation");'));
        // The mail goes nowhere, and is recorded: a sender address makes the site able to send
        $this->runInSite('$c = \Idno\Core\Idno::site()->config(); $c->config["smtp_host"] = "127.0.0.1"; $c->config["from_email"] = "site@example.com"; $c->save();');
        RecordingMailTransport::drain();
    }

    /** Adds a member (an administrator when asked) and returns the member's record id. */
    protected function member(string $handle, bool $admin = false): string
    {
        $this->addUser($handle, self::PASSWORD, null, $admin);

        return $this->idOf($handle);
    }

    /** The record id of the member with the handle. */
    protected function idOf(string $handle): string
    {
        return (string) $this->runInSite('return \Idno\Entities\User::getByHandle(' . $this->literal($handle) . ')->getID();');
    }

    /** The session cookie of a member who has been added (they are logged in once). */
    protected function cookie(string $handle): string
    {
        return $this->cookies[$handle] ??= $this->loginCookie($handle, self::PASSWORD);
    }

    /** Publishes a note as the member and returns the post's record id. */
    protected function post(string $handle, string $body): string
    {
        $this->publishStatus($this->cookie($handle), $body);

        return (string) $this->runInSite('\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); foreach (\IdnoPlugins\Status\Status::get([], [], 50) ?: [] as $s) { if (str_contains((string) $s->body, ' . $this->literal($body) . ')) { return $s->getID(); } } return "";');
    }

    /** Adds a comment by a member to a post (as the post's page does) and returns the comment's id. */
    protected function comment(string $postId, string $handle, string $text): string
    {
        return (string) $this->runInSite(
            '\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); $post = \Idno\Common\Entity::getByID(' . $this->literal($postId) . '); $u = \Idno\Entities\User::getByHandle(' . $this->literal($handle) . ');'
            . ' $key = null; $post->addAnnotation("reply", $u->getTitle(), "", "", ' . $this->literal($text) . ', null, null, "", ["owner_id" => $u->getID()], false, true, true, $key);'
            . ' $post->saveAnnotations(); return \Idno\Common\Entity::annotationIdOf($key);'
        );
    }

    /** A POST with the form token read from the page that holds the form. @param array<string, string> $fields */
    protected function submit(string $handle, string $formPath, string $action, array $fields, string $method = 'POST'): \Tests\Characterisation\SiteResponse
    {
        $cookie = $this->cookie($handle);
        $page = $this->site()->request('GET', $formPath, ['Cookie' => $cookie]);
        if (!str_contains($page->body, 'name="__bTa" value="' . $this->baseUrl() . $action . '"')) {
            // (the page has no form when what it was for is not there: the token belongs to the member and the address, not to the form)
            $page = $this->site()->request('GET', 'moderation/report?type=profile&id=' . $this->idOf('admin1'), ['Cookie' => $cookie]);
        }
        $token = self::formToken($page->body, $action);

        return $this->site()->request($method, $action, ['Cookie' => $cookie], $token + $fields);
    }

    /** A signed-in member reports (the report form's own page and token); the response is the form's answer. */
    protected function report(string $handle, string $type, string $id, string $reason, string $description = '', string $comment = ''): \Tests\Characterisation\SiteResponse
    {
        $query = '?' . http_build_query(array_filter(['type' => $type, 'id' => $id, 'comment' => $comment]));

        return $this->submit($handle, 'moderation/report' . $query, 'moderation/report', [
            'type' => $type, 'id' => $id, 'comment' => $comment, 'reason' => $reason, 'description' => $description, 'response' => 'json',
        ]);
    }

    /** Runs code in the site that has the plugin's services at hand as `$c($class)`. */
    protected function inPlugin(string $code): mixed
    {
        return $this->runInSite('\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); $c = fn (string $class) => \Idno\Core\Idno::container()->get($class); ' . $code);
    }

    /** The id of the one open case about the thing (null if none). */
    protected function openCase(string $type, string $id, string $comment = ''): ?string
    {
        $found = $this->inPlugin(
            '$case = $c(\IdnoPlugins\Moderation\Service\Records::class)->openCaseFor(\IdnoPlugins\Moderation\Entities\ModerationCase::keyFor(' . $this->literal($type) . ', ' . $this->literal($id) . ', ' . $this->literal($comment) . ')); return $case ? $case->getID() : "";'
        );

        return $found === '' ? null : (string) $found;
    }

    /** @return list<array<string, mixed>> the mail recorded since the last call */
    protected function mail(): array
    {
        // The queue sends in the request (the synchronous queue), so what was mailed is in the recording
        return RecordingMailTransport::drain();
    }
}
