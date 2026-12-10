<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\AnswerMatrix;
use Tests\Support\RecordedAnswers;

/**
 * What every page that edits, deletes or uploads content answers to every kind of caller, in every form: one line a cell in
 * `fixtures/content-pages-matrix.txt`, recorded from the pages as they are (the engine and the line are `Tests\Support\AnswerMatrix`'s; see
 * SettingsPagesMatrixTest for what a line holds). It holds what these pages share: who is let in, the status, the type, where a refusal goes, the shell,
 * the caching lines and what the page says (a hash of its `<main>`). What the forms DO is held by ContentWritesAnswersTest and EntityPagesAnswersTest.
 *
 * The site is the permalink's (`PermalinkSiteCase`: Bob's post of each content type, fixed ids), with Dora, a member the site lets read and not write
 * (`read_only`). Addresses: for each content type's segment its new-post form, the form of Bob's post of that type and the delete address of that post;
 * the status form and delete address of Bob's photo for the members and the photo form and delete address of his note for the members (a post asked for
 * at the addresses of another type); the generic edit and delete addresses of Bob's note, the delete address of his photo's file, the annotation, share,
 * profile edit and place lookup addresses. Callers: `visitor`, `owner` (Bob), `member` (Carol), `admin` (Ada), `readonly` (Dora) by session, and
 * `owner-signed`, `member-signed` (an API signature and no cookie), and `visitor@private`, a visitor of the same site served as a private one (an extra
 * server on the same database, `walled_garden`). Forms: `get`, `json` (`?_t=json`), `xhr`, `post`, `put` and `delete` (no form token, an empty body) and
 * `host` (a malformed `Host`). A signed caller makes no `post` but where it is refused before anything is written (another member's post, its delete and
 * its file); every other POST, PUT and DELETE is refused for want of a form token. No cell writes: the shared site's fingerprint is compared after the test.
 */
final class ContentPagesMatrixTest extends PermalinkSiteCase
{
    use RecordedAnswers;
    use AnswerMatrix;

    protected const SHARED_SITE = true;

    private const PAGE_NAME_WHY = 'the form of every content type is one page of the site, named Idno\\Pages\\Entity\\Edit, and every delete Idno\\Pages\\Entity\\Delete (the body class named the plugin\'s own page class)';

    private const NEW_TITLE_WHY = 'the form of a new post is titled as new (the legacy page asked `empty()` of a post it had just made, which is never empty, so every form was titled as an edit)';

    private const XHR_WHY = 'an XHR GET is the whole page with the headers of the same request that is not XHR (the legacy page echoed the bare form with the legacy router\'s headers for a script)';

    private const METHOD_WHY = 'a method the page does not declare is the legacy router\'s 404 page, as for every page that moved to a controller (the legacy page answered the form token\'s refusal, or its own 501)';

    private const HOST_WHY = 'a request with a malformed Host is served by the legacy router, which has no page for the address now: its 404 page (the legacy page drew the answer for the request)';

    private const DELETE_GET_WHY = 'a GET of a delete address is the legacy router\'s 404 page: a delete is a POST (the legacy page drew `entity/<class>/delete`, which no look has, so an empty page around the post\'s title)';

    private const OTHER_TYPE_WHY = 'an edit or delete address naming a post of another type is the missing page, and nothing is read into it (the legacy page drew, and saved, the form of one type around a post of another)';

    private const NOT_EDITOR_WHY = 'a member who may not edit a stored post is refused its form and its delete page with the page\'s own 403 (the legacy page drew another member\'s post in the form, and refused only the save)';

    private const CHECKIN_FORM_WHY = 'the check-in form shows its place, address and position fields at once, where the legacy form hid them behind a waiting message that a script took away (and that script never ran in the built-in look); it has buttons and a status line for finding the member\'s place, and no inline styles';

    private const LOOKUP_WRITE_WHY = 'the place lookup of the check-in form asks that the member may write, as every page that makes content does (the legacy page asked only that somebody was signed in)';

    private const SHARE_WHY = 'the share page sends the member to the form of the kind of post that fits, at the form\'s own address, with what it found in the address\'s query (the legacy share page ran the content type\'s edit page inside itself); a member the site lets read and not write is sent on as well (the legacy page answered that member 403), and the form it is sent to refuses them with its own 403';

    private const ATTACHMENT_GET_WHY = 'a GET of the address that removes a file from a post is the legacy router\'s 404 page: a removal is a POST (the legacy page answered a GET with 501, and on a private site the walled garden\'s 403)';

    private const POST_EDIT_WHY = 'a POST to the edit address of any post is the legacy router\'s 404 page: the address is a form to read, and a post is saved at its content type\'s own address (the legacy page answered the signed POST with 501)';

    private const ANNOTATION_XHR_WHY = 'an XHR GET of the like and reply address is the plain redirect back to where the member came from (the legacy router answered it with the redirect carrying application/json, a Last-Modified and a second Cache-Control line)';

    private const SHARE_SIGNED_WHY = 'a signed request is told where its share goes as {"location": ...} (the legacy share page ran the status plugin\'s edit page inside itself and answered with that form\'s JSON)';

    private const JSON_LOCATION_WHY = 'the JSON that tells a signed request where to go is sent as application/json (the legacy page sent it as text/html)';

    private const PROFILE_EDIT_POST_WALLED_WHY = 'a POST to the profile\'s edit address is the legacy router\'s 404 page: the address is a form to read, and the form posts to the profile\'s own address (the legacy page\'s walled garden refused a visitor with its 403 before anything else)';

    private const PROFILE_EDIT_POST_WHY = 'a POST to the profile\'s edit address is the legacy router\'s 404 page: the address is a form to read, and the form posts to the profile\'s own address (the legacy page answered the missing form token\'s refusal)';

    private const EDITOR_WHY = 'the rich-text editor\'s select has a class where it had an inline style, its hidden field has the `hidden` attribute where it had `display:none`, and its root carries the words its script shows (`data-link-prompt`, `data-image-prompt`, `data-placeholder`)';

    private const CHECKIN_CREDIT_WHY = 'the credit under the check-in map is one translatable sentence: the map\'s box carries it as `data-credit` (with `%s` where OpenStreetMap\'s link goes) and the line under the map holds the © sign itself, where it had the entity `&copy;` and a separate word';

    private const ACCESS_IDS_WHY = 'the form\'s access choice names the member and each of their groups by record id, where it named them by public address';

    private const EVENT_START_HINT_WHY = 'the hint of the start time reads "Type in the start day and time", without the question mark it had';

    private const MARKUP_WHY = 'the profile form and the picture field draw their layout with classes of the built-in look, where the legacy markup had inline styles';

    /** Cells that answer differently ON PURPOSE, by glob of the cell's key => [reason, [field => value now]]: see AnswerMatrix. */
    // The ORDER matters: the first glob that matches a cell wins, so an entry for one cell sits before the group glob that would also match it.
    public const CHANGED = [
        'get /status/edit/ as owner' => [self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => '4925adcc375ce6fd', 'shell' => 'idno_pages_entity_edit', 'title' => 'What are you up to?']],
        'xhr /status/edit/ as owner' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '4925adcc375ce6fd', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'What are you up to?', 'type' => 'text/html;charset=UTF-8']],
        'get /status/edit/ as member' => [self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => '2afe581f19100036', 'shell' => 'idno_pages_entity_edit', 'title' => 'What are you up to?']],
        'xhr /status/edit/ as member' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '2afe581f19100036', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'What are you up to?', 'type' => 'text/html;charset=UTF-8']],
        'get /status/edit/ as admin' => [self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => '10a9bf2064867c4b', 'shell' => 'idno_pages_entity_edit', 'title' => 'What are you up to?']],
        'xhr /status/edit/ as admin' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '10a9bf2064867c4b', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'What are you up to?', 'type' => 'text/html;charset=UTF-8']],
        'get /status/edit/00000000000040008000000000000041 as owner' => [self::PAGE_NAME_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => '0e5e17715f5f0a9f', 'shell' => 'idno_pages_entity_edit']],
        'xhr /status/edit/00000000000040008000000000000041 as owner' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '7a9820fa1f7c5752', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Edit status update', 'type' => 'text/html;charset=UTF-8']],
        'get /status/edit/00000000000040008000000000000041 as admin' => [self::PAGE_NAME_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => 'd8a292613beecdb4', 'shell' => 'idno_pages_entity_edit']],
        'xhr /status/edit/00000000000040008000000000000041 as admin' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'fae4b26314b20341', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Edit status update', 'type' => 'text/html;charset=UTF-8']],
        'get /reply/edit/ as owner' => [self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => '4925adcc375ce6fd', 'shell' => 'idno_pages_entity_edit', 'title' => 'What are you up to?']],
        'xhr /reply/edit/ as owner' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '4925adcc375ce6fd', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'What are you up to?', 'type' => 'text/html;charset=UTF-8']],
        'get /reply/edit/ as member' => [self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => '2afe581f19100036', 'shell' => 'idno_pages_entity_edit', 'title' => 'What are you up to?']],
        'xhr /reply/edit/ as member' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '2afe581f19100036', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'What are you up to?', 'type' => 'text/html;charset=UTF-8']],
        'get /reply/edit/ as admin' => [self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => '10a9bf2064867c4b', 'shell' => 'idno_pages_entity_edit', 'title' => 'What are you up to?']],
        'xhr /reply/edit/ as admin' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '10a9bf2064867c4b', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'What are you up to?', 'type' => 'text/html;charset=UTF-8']],
        'get /reply/edit/00000000000040008000000000000061 as owner' => [self::PAGE_NAME_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => '3a2d1cd4aa6f8af4', 'shell' => 'idno_pages_entity_edit']],
        'xhr /reply/edit/00000000000040008000000000000061 as owner' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'e8b2354a96b5b519', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Edit status update', 'type' => 'text/html;charset=UTF-8']],
        'get /reply/edit/00000000000040008000000000000061 as admin' => [self::PAGE_NAME_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => '18fd6cf8bb1c5d6e', 'shell' => 'idno_pages_entity_edit']],
        'xhr /reply/edit/00000000000040008000000000000061 as admin' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'd91ff806a3cf3550', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Edit status update', 'type' => 'text/html;charset=UTF-8']],
        'get /entry/edit/ as owner' => [self::PAGE_NAME_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => 'a8da0ebadceefb6d', 'shell' => 'idno_pages_entity_edit']],
        'xhr /entry/edit/ as owner' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'a8da0ebadceefb6d', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Write an entry', 'type' => 'text/html;charset=UTF-8']],
        'get /entry/edit/ as member' => [self::PAGE_NAME_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => '97cfb39b0e785c14', 'shell' => 'idno_pages_entity_edit']],
        'xhr /entry/edit/ as member' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '97cfb39b0e785c14', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Write an entry', 'type' => 'text/html;charset=UTF-8']],
        'get /entry/edit/ as admin' => [self::PAGE_NAME_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => '45c21345d4ae4f43', 'shell' => 'idno_pages_entity_edit']],
        'xhr /entry/edit/ as admin' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '45c21345d4ae4f43', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Write an entry', 'type' => 'text/html;charset=UTF-8']],
        'get /entry/edit/00000000000040008000000000000062 as owner' => [self::PAGE_NAME_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => '055f173bf95ce697', 'shell' => 'idno_pages_entity_edit']],
        'xhr /entry/edit/00000000000040008000000000000062 as owner' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '25caabbd828e2ab6', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Edit entry', 'type' => 'text/html;charset=UTF-8']],
        'get /entry/edit/00000000000040008000000000000062 as admin' => [self::PAGE_NAME_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => '260a4ffe5bdafc9f', 'shell' => 'idno_pages_entity_edit']],
        'xhr /entry/edit/00000000000040008000000000000062 as admin' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'ed17448f41d232aa', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Edit entry', 'type' => 'text/html;charset=UTF-8']],
        'get /photo/edit/ as owner' => [self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::MARKUP_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => '7043f49b12037d66', 'shell' => 'idno_pages_entity_edit', 'title' => 'Upload a picture']],
        'xhr /photo/edit/ as owner' => [self::XHR_WHY . '; ' . self::MARKUP_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '7043f49b12037d66', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Upload a picture', 'type' => 'text/html;charset=UTF-8']],
        'get /photo/edit/ as member' => [self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::MARKUP_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => '1de66ba32c4f4e89', 'shell' => 'idno_pages_entity_edit', 'title' => 'Upload a picture']],
        'xhr /photo/edit/ as member' => [self::XHR_WHY . '; ' . self::MARKUP_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '1de66ba32c4f4e89', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Upload a picture', 'type' => 'text/html;charset=UTF-8']],
        'get /photo/edit/ as admin' => [self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::MARKUP_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => 'f0badc7b8fecd583', 'shell' => 'idno_pages_entity_edit', 'title' => 'Upload a picture']],
        'xhr /photo/edit/ as admin' => [self::XHR_WHY . '; ' . self::MARKUP_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'f0badc7b8fecd583', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Upload a picture', 'type' => 'text/html;charset=UTF-8']],
        'get /photo/edit/00000000000040008000000000000063 as owner' => [self::PAGE_NAME_WHY . '; ' . self::MARKUP_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => '1b4beb8e1efc6a12', 'shell' => 'idno_pages_entity_edit']],
        'xhr /photo/edit/00000000000040008000000000000063 as owner' => [self::XHR_WHY . '; ' . self::MARKUP_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'ce6f0f0e88b2c270', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Edit picture details', 'type' => 'text/html;charset=UTF-8']],
        'get /photo/edit/00000000000040008000000000000063 as admin' => [self::PAGE_NAME_WHY . '; ' . self::MARKUP_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => '60ca3f6935fb75a6', 'shell' => 'idno_pages_entity_edit']],
        'xhr /photo/edit/00000000000040008000000000000063 as admin' => [self::XHR_WHY . '; ' . self::MARKUP_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'fd578f4f81802766', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Edit picture details', 'type' => 'text/html;charset=UTF-8']],
        'get /media/edit/ as owner' => [self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => '1f75b802b86a75fd', 'shell' => 'idno_pages_entity_edit', 'title' => 'Upload audio']],
        'xhr /media/edit/ as owner' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '1f75b802b86a75fd', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Upload audio', 'type' => 'text/html;charset=UTF-8']],
        'get /media/edit/ as member' => [self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => 'c0e7e2678afb246b', 'shell' => 'idno_pages_entity_edit', 'title' => 'Upload audio']],
        'xhr /media/edit/ as member' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'c0e7e2678afb246b', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Upload audio', 'type' => 'text/html;charset=UTF-8']],
        'get /media/edit/ as admin' => [self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => '5d48c2dea63e96df', 'shell' => 'idno_pages_entity_edit', 'title' => 'Upload audio']],
        'xhr /media/edit/ as admin' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '5d48c2dea63e96df', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Upload audio', 'type' => 'text/html;charset=UTF-8']],
        'get /media/edit/00000000000040008000000000000064 as owner' => [self::PAGE_NAME_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => '74ff04ed794eb876', 'shell' => 'idno_pages_entity_edit']],
        'xhr /media/edit/00000000000040008000000000000064 as owner' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '45fa8d82c088bb6a', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Edit audio details', 'type' => 'text/html;charset=UTF-8']],
        'get /media/edit/00000000000040008000000000000064 as admin' => [self::PAGE_NAME_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => 'cacb9edd54d3622e', 'shell' => 'idno_pages_entity_edit']],
        'xhr /media/edit/00000000000040008000000000000064 as admin' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '04021ba0b11dbcae', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Edit audio details', 'type' => 'text/html;charset=UTF-8']],
        'get /like/edit/ as owner' => [self::PAGE_NAME_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => '979a877054ea528b', 'shell' => 'idno_pages_entity_edit']],
        'xhr /like/edit/ as owner' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '979a877054ea528b', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'New bookmark', 'type' => 'text/html;charset=UTF-8']],
        'get /like/edit/ as member' => [self::PAGE_NAME_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => 'f9d5a97d4a4514ff', 'shell' => 'idno_pages_entity_edit']],
        'xhr /like/edit/ as member' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'f9d5a97d4a4514ff', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'New bookmark', 'type' => 'text/html;charset=UTF-8']],
        'get /like/edit/ as admin' => [self::PAGE_NAME_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => '4c0d741e1d250d36', 'shell' => 'idno_pages_entity_edit']],
        'xhr /like/edit/ as admin' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '4c0d741e1d250d36', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'New bookmark', 'type' => 'text/html;charset=UTF-8']],
        'get /like/edit/00000000000040008000000000000065 as owner' => [self::PAGE_NAME_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => '47a8de057fd02bfa', 'shell' => 'idno_pages_entity_edit']],
        'xhr /like/edit/00000000000040008000000000000065 as owner' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '7495944a110296c1', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Edit bookmark', 'type' => 'text/html;charset=UTF-8']],
        'get /like/edit/00000000000040008000000000000065 as admin' => [self::PAGE_NAME_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => '242ff1be06d172d1', 'shell' => 'idno_pages_entity_edit']],
        'xhr /like/edit/00000000000040008000000000000065 as admin' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::EDITOR_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '121ec015413cf130', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Edit bookmark', 'type' => 'text/html;charset=UTF-8']],
        'get /checkin/edit/ as owner' => [self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . 'the check-in form shows its place, address and position fields at once, where the legacy form hid them behind a waiting message that a script took away (and that script never ran in the built-in look)' . '; ' . 'it has buttons and a status line for finding the member\'s place, and no inline styles' . '; ' . self::EDITOR_WHY . '; ' . self::CHECKIN_CREDIT_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => 'b6f3f9843ff95975', 'shell' => 'idno_pages_entity_edit', 'title' => 'Where are you?']],
        'xhr /checkin/edit/ as owner' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . 'the check-in form shows its place, address and position fields at once, where the legacy form hid them behind a waiting message that a script took away (and that script never ran in the built-in look)' . '; ' . 'it has buttons and a status line for finding the member\'s place, and no inline styles' . '; ' . self::EDITOR_WHY . '; ' . self::CHECKIN_CREDIT_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'b6f3f9843ff95975', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Where are you?', 'type' => 'text/html;charset=UTF-8']],
        'get /checkin/edit/ as member' => [self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . 'the check-in form shows its place, address and position fields at once, where the legacy form hid them behind a waiting message that a script took away (and that script never ran in the built-in look)' . '; ' . 'it has buttons and a status line for finding the member\'s place, and no inline styles' . '; ' . self::EDITOR_WHY . '; ' . self::CHECKIN_CREDIT_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => '5ad2263fa16c50d5', 'shell' => 'idno_pages_entity_edit', 'title' => 'Where are you?']],
        'xhr /checkin/edit/ as member' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . 'the check-in form shows its place, address and position fields at once, where the legacy form hid them behind a waiting message that a script took away (and that script never ran in the built-in look)' . '; ' . 'it has buttons and a status line for finding the member\'s place, and no inline styles' . '; ' . self::EDITOR_WHY . '; ' . self::CHECKIN_CREDIT_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '5ad2263fa16c50d5', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Where are you?', 'type' => 'text/html;charset=UTF-8']],
        'get /checkin/edit/ as admin' => [self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . 'the check-in form shows its place, address and position fields at once, where the legacy form hid them behind a waiting message that a script took away (and that script never ran in the built-in look)' . '; ' . 'it has buttons and a status line for finding the member\'s place, and no inline styles' . '; ' . self::EDITOR_WHY . '; ' . self::CHECKIN_CREDIT_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => '8447cfaf3b0364d5', 'shell' => 'idno_pages_entity_edit', 'title' => 'Where are you?']],
        'xhr /checkin/edit/ as admin' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . 'the check-in form shows its place, address and position fields at once, where the legacy form hid them behind a waiting message that a script took away (and that script never ran in the built-in look)' . '; ' . 'it has buttons and a status line for finding the member\'s place, and no inline styles' . '; ' . self::EDITOR_WHY . '; ' . self::CHECKIN_CREDIT_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '8447cfaf3b0364d5', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Where are you?', 'type' => 'text/html;charset=UTF-8']],
        'get /checkin/edit/00000000000040008000000000000066 as owner' => [self::PAGE_NAME_WHY . '; ' . 'the check-in form shows its place, address and position fields at once, where the legacy form hid them behind a waiting message that a script took away (and that script never ran in the built-in look)' . '; ' . 'it has buttons and a status line for finding the member\'s place, and no inline styles' . '; ' . self::EDITOR_WHY . '; ' . self::CHECKIN_CREDIT_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => '46b0a5bfa7034ccf', 'shell' => 'idno_pages_entity_edit']],
        'xhr /checkin/edit/00000000000040008000000000000066 as owner' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . 'the check-in form shows its place, address and position fields at once, where the legacy form hid them behind a waiting message that a script took away (and that script never ran in the built-in look)' . '; ' . 'it has buttons and a status line for finding the member\'s place, and no inline styles' . '; ' . self::EDITOR_WHY . '; ' . self::CHECKIN_CREDIT_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '5ab30fcad67548cb', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Edit checkin', 'type' => 'text/html;charset=UTF-8']],
        'get /checkin/edit/00000000000040008000000000000066 as admin' => [self::PAGE_NAME_WHY . '; ' . 'the check-in form shows its place, address and position fields at once, where the legacy form hid them behind a waiting message that a script took away (and that script never ran in the built-in look)' . '; ' . 'it has buttons and a status line for finding the member\'s place, and no inline styles' . '; ' . self::EDITOR_WHY . '; ' . self::CHECKIN_CREDIT_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => 'b3054047e0d61396', 'shell' => 'idno_pages_entity_edit']],
        'xhr /checkin/edit/00000000000040008000000000000066 as admin' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . 'the check-in form shows its place, address and position fields at once, where the legacy form hid them behind a waiting message that a script took away (and that script never ran in the built-in look)' . '; ' . 'it has buttons and a status line for finding the member\'s place, and no inline styles' . '; ' . self::EDITOR_WHY . '; ' . self::CHECKIN_CREDIT_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'c865ba4001adafd0', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Edit checkin', 'type' => 'text/html;charset=UTF-8']],
        'get /event/edit/ as owner' => [self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::EDITOR_WHY . '; ' . self::EVENT_START_HINT_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => 'dd8969611c4e01cb', 'shell' => 'idno_pages_entity_edit', 'title' => 'Write an event']],
        'xhr /event/edit/ as owner' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::EDITOR_WHY . '; ' . self::EVENT_START_HINT_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'dd8969611c4e01cb', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Write an event', 'type' => 'text/html;charset=UTF-8']],
        'get /event/edit/ as member' => [self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::EDITOR_WHY . '; ' . self::EVENT_START_HINT_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => '95c9b737e24754cc', 'shell' => 'idno_pages_entity_edit', 'title' => 'Write an event']],
        'xhr /event/edit/ as member' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::EDITOR_WHY . '; ' . self::EVENT_START_HINT_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '95c9b737e24754cc', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Write an event', 'type' => 'text/html;charset=UTF-8']],
        'get /event/edit/ as admin' => [self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::EDITOR_WHY . '; ' . self::EVENT_START_HINT_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => '2723e554ce270175', 'shell' => 'idno_pages_entity_edit', 'title' => 'Write an event']],
        'xhr /event/edit/ as admin' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::EDITOR_WHY . '; ' . self::EVENT_START_HINT_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '2723e554ce270175', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Write an event', 'type' => 'text/html;charset=UTF-8']],
        'get /event/edit/00000000000040008000000000000067 as owner' => [self::PAGE_NAME_WHY . '; ' . self::EDITOR_WHY . '; ' . self::EVENT_START_HINT_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => '869e3b3453a532b0', 'shell' => 'idno_pages_entity_edit']],
        'xhr /event/edit/00000000000040008000000000000067 as owner' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::EDITOR_WHY . '; ' . self::EVENT_START_HINT_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '057ea71a19666003', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Edit event', 'type' => 'text/html;charset=UTF-8']],
        'get /event/edit/00000000000040008000000000000067 as admin' => [self::PAGE_NAME_WHY . '; ' . self::EDITOR_WHY . '; ' . self::EVENT_START_HINT_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => 'bdd3292f73b9ffd6', 'shell' => 'idno_pages_entity_edit']],
        'xhr /event/edit/00000000000040008000000000000067 as admin' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::EDITOR_WHY . '; ' . self::EVENT_START_HINT_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'fd8b77f37a18524b', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Edit event', 'type' => 'text/html;charset=UTF-8']],
        'get /rsvp/edit/ as owner' => [self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => 'c9167a1dc7c06743', 'shell' => 'idno_pages_entity_edit', 'title' => 'Write an RSVP']],
        'xhr /rsvp/edit/ as owner' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'c9167a1dc7c06743', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Write an RSVP', 'type' => 'text/html;charset=UTF-8']],
        'get /rsvp/edit/ as member' => [self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => '2f650dab5763b5f3', 'shell' => 'idno_pages_entity_edit', 'title' => 'Write an RSVP']],
        'xhr /rsvp/edit/ as member' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '2f650dab5763b5f3', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Write an RSVP', 'type' => 'text/html;charset=UTF-8']],
        'get /rsvp/edit/ as admin' => [self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => '462ee7a56e04487f', 'shell' => 'idno_pages_entity_edit', 'title' => 'Write an RSVP']],
        'xhr /rsvp/edit/ as admin' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '462ee7a56e04487f', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Write an RSVP', 'type' => 'text/html;charset=UTF-8']],
        'get /rsvp/edit/00000000000040008000000000000068 as owner' => [self::PAGE_NAME_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => '52fadbaaca6b2961', 'shell' => 'idno_pages_entity_edit']],
        'xhr /rsvp/edit/00000000000040008000000000000068 as owner' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '7994477a996623f2', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Edit RSVP', 'type' => 'text/html;charset=UTF-8']],
        'get /rsvp/edit/00000000000040008000000000000068 as admin' => [self::PAGE_NAME_WHY . '; ' . self::ACCESS_IDS_WHY, ['main' => '67774a80ea8e55f1', 'shell' => 'idno_pages_entity_edit']],
        'xhr /rsvp/edit/00000000000040008000000000000068 as admin' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::ACCESS_IDS_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '180d15bcec1a1413', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Edit RSVP', 'type' => 'text/html;charset=UTF-8']],
        'get /profile/bob/edit/ as owner' => [self::MARKUP_WHY, ['main' => 'd43201b3cf2e80a6']],
        'xhr /profile/bob/edit/ as owner' => [self::XHR_WHY . '; ' . self::MARKUP_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'd43201b3cf2e80a6', 'other' => 'link,x-clacks-overhead']],
        'xhr /profile/bob/edit/ as {admin,member,owner,readonly,visitor,visitor@private}' => [self::XHR_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'link,x-clacks-overhead']],
        'post /profile/bob/edit/ as {admin,member,owner,readonly,visitor}' => [self::PROFILE_EDIT_POST_WHY, ['access-control-allow-origin' => '*', 'location' => '-', 'main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'token' => 'none', 'type' => 'text/html;charset=UTF-8', 'vary' => '-']],
        'put /profile/bob/edit/ as {admin,member,owner,readonly,visitor}' => [self::METHOD_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'vary' => '-']],
        'delete /profile/bob/edit/ as {admin,member,owner,readonly,visitor}' => [self::METHOD_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'vary' => '-']],
        'host /profile/bob/edit/ as visitor' => [self::HOST_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'vary' => '-']],
        'xhr /profile/bob/edit/ as {member-signed,owner-signed}' => [self::XHR_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'put /profile/bob/edit/ as {member-signed,owner-signed}' => [self::METHOD_WHY, ['keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        'delete /profile/bob/edit/ as {member-signed,owner-signed}' => [self::METHOD_WHY, ['keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        'host /profile/bob/edit/ as owner-signed' => [self::HOST_WHY, ['keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        'host /profile/bob/edit/ as member-signed' => [self::HOST_WHY, ['main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        'post /profile/bob/edit/ as visitor@private' => [self::PROFILE_EDIT_POST_WALLED_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.']],
        'put /profile/bob/edit/ as visitor@private' => [self::METHOD_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.']],
        'delete /profile/bob/edit/ as visitor@private' => [self::METHOD_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.']],
        'get /share/ as {admin,member,owner,readonly}' => [self::SHARE_WHY, ['access-control-allow-origin' => '-', 'location' => '{site}/status/edit?body=+&hidenav=&sharing=1&share_type=note', 'main' => '-', 'shell' => 'none', 'status' => '302', 'title' => '-', 'type' => 'text/html; charset=UTF-8']],
        'get /status/edit/0000000000004000800000000000006a as {admin,member,owner}' => [self::OTHER_TYPE_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_entity_edit', 'status' => '404', 'title' => 'This page can\'t be found.']],
        'get {/reply/delete/00000000000040008000000000000061,/status/delete/00000000000040008000000000000041,/status/delete/0000000000004000800000000000006a} as visitor@private' => [self::DELETE_GET_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.']],
        'get {/reply/delete/00000000000040008000000000000061,/status/delete/00000000000040008000000000000041,/status/delete/0000000000004000800000000000006a} as {admin,member,owner,readonly,visitor}' => [self::DELETE_GET_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'vary' => '-']],
        'get {/reply/edit/,/status/edit/,/status/edit/0000000000004000800000000000006a} as {readonly,visitor,visitor@private}' => [self::PAGE_NAME_WHY, ['shell' => 'idno_pages_entity_edit']],
        'get {/reply/edit/,/status/edit/} as {admin,member,owner}' => [self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY, ['shell' => 'idno_pages_entity_edit', 'title' => 'What are you up to?']],
        'get {/reply/edit/00000000000040008000000000000061,/status/edit/00000000000040008000000000000041} as member' => [self::NOT_EDITOR_WHY . '; ' . self::PAGE_NAME_WHY, ['main' => '52bf519e5915e677', 'shell' => 'idno_pages_entity_edit', 'status' => '403', 'title' => '']],
        'get {/reply/edit/00000000000040008000000000000061,/status/edit/00000000000040008000000000000041} as {admin,owner,readonly,visitor,visitor@private}' => [self::PAGE_NAME_WHY, ['shell' => 'idno_pages_entity_edit']],
        'host /annotation/post/ as visitor' => [self::HOST_WHY, ['access-control-allow-origin' => '*', 'location' => '-', 'main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'type' => 'text/html;charset=UTF-8', 'vary' => '-']],
        'host /annotation/post/ as {member-signed,owner-signed}' => [self::HOST_WHY, ['access-control-allow-origin' => '*', 'keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead', 'shell' => 'json', 'status' => '404', 'type' => 'application/json', 'vary' => '-']],
        'host {/reply/delete/00000000000040008000000000000061,/reply/edit/,/reply/edit/00000000000040008000000000000061,/status/delete/00000000000040008000000000000041,/status/delete/0000000000004000800000000000006a,/status/edit/,/status/edit/00000000000040008000000000000041,/status/edit/0000000000004000800000000000006a} as visitor' => [self::HOST_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'vary' => '-']],
        'host {/reply/delete/00000000000040008000000000000061,/reply/edit/,/reply/edit/00000000000040008000000000000061,/status/delete/00000000000040008000000000000041,/status/delete/0000000000004000800000000000006a,/status/edit/,/status/edit/00000000000040008000000000000041,/status/edit/0000000000004000800000000000006a} as {member-signed,owner-signed}' => [self::HOST_WHY, ['keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        'json /share/ as {admin,member,owner,readonly}' => [self::SHARE_WHY, ['access-control-allow-origin' => '-', 'keys' => '(none)', 'location' => '{site}/status/edit?body=+&hidenav=&sharing=1&share_type=note&_t=json', 'main' => '-', 'other' => 'link,x-clacks-overhead', 'shell' => 'none', 'status' => '302', 'type' => 'text/html; charset=UTF-8']],
        'xhr /share/ as {visitor,visitor@private}' => [self::XHR_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'link,x-clacks-overhead']],
        'post /share/ as {admin,member,owner,readonly,visitor}' => [self::METHOD_WHY, ['access-control-allow-origin' => '*', 'location' => '-', 'main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'token' => 'none', 'type' => 'text/html;charset=UTF-8', 'vary' => '-']],
        'put /share/ as {admin,member,owner,readonly,visitor}' => [self::METHOD_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'vary' => '-']],
        'delete /share/ as {admin,member,owner,readonly,visitor}' => [self::METHOD_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'vary' => '-']],
        'xhr /share/ as {admin,member,owner,readonly}' => [self::SHARE_WHY . '; ' . self::XHR_WHY, ['access-control-allow-origin' => '-', 'cache-control' => 'no-store, no-cache, must-revalidate', 'location' => '{site}/status/edit?body=+&hidenav=&sharing=1&share_type=note', 'main' => '-', 'other' => 'link,x-clacks-overhead', 'shell' => 'none', 'status' => '302', 'title' => '-', 'type' => 'text/html; charset=UTF-8']],
        'host /share/ as visitor' => [self::HOST_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'vary' => '-']],
        'get /share/ as {member-signed,owner-signed}' => [self::SHARE_SIGNED_WHY, ['access-control-allow-origin' => '-', 'keys' => 'location', 'main' => 'body:75a8eeabb54035c4', 'other' => 'link,x-clacks-overhead']],
        'json /share/ as {member-signed,owner-signed}' => [self::SHARE_SIGNED_WHY, ['access-control-allow-origin' => '-', 'keys' => 'location', 'main' => 'body:75a8eeabb54035c4', 'other' => 'link,x-clacks-overhead']],
        'xhr /share/ as {member-signed,owner-signed}' => [self::SHARE_SIGNED_WHY, ['access-control-allow-origin' => '-', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'location', 'main' => 'body:75a8eeabb54035c4', 'other' => 'link,x-clacks-overhead']],
        'put /share/ as {member-signed,owner-signed}' => [self::METHOD_WHY, ['keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        'delete /share/ as {member-signed,owner-signed}' => [self::METHOD_WHY, ['keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        'host /share/ as {member-signed,owner-signed}' => [self::HOST_WHY, ['keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        'post /share/ as visitor@private' => [self::METHOD_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.']],
        'put /share/ as visitor@private' => [self::METHOD_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.']],
        'delete /share/ as visitor@private' => [self::METHOD_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.']],
        'json /status/edit/0000000000004000800000000000006a as {admin,member,owner}' => [self::OTHER_TYPE_WHY, ['keys' => 'messages,title', 'main' => 'body:7fc6b7346d76d1c6', 'status' => '404']],
        'json {/reply/delete/00000000000040008000000000000061,/status/delete/00000000000040008000000000000041,/status/delete/0000000000004000800000000000006a} as visitor@private' => [self::DELETE_GET_WHY, ['main' => 'body:7fc6b7346d76d1c6', 'status' => '404']],
        'json {/reply/delete/00000000000040008000000000000061,/status/delete/00000000000040008000000000000041,/status/delete/0000000000004000800000000000006a} as {admin,member,owner}' => [self::DELETE_GET_WHY, ['keys' => 'messages,title', 'main' => 'body:7fc6b7346d76d1c6', 'status' => '404', 'vary' => '-']],
        'json {/reply/delete/00000000000040008000000000000061,/status/delete/00000000000040008000000000000041,/status/delete/0000000000004000800000000000006a} as {readonly,visitor}' => [self::DELETE_GET_WHY, ['main' => 'body:7fc6b7346d76d1c6', 'status' => '404', 'vary' => '-']],
        'json {/reply/edit/,/status/edit/} as admin' => [self::NEW_TITLE_WHY, ['main' => 'body:4036652eb8fd7df5']],
        'json {/reply/edit/,/status/edit/} as member' => [self::NEW_TITLE_WHY, ['main' => 'body:e6685ade9d99876d']],
        'json {/reply/edit/,/status/edit/} as owner' => [self::NEW_TITLE_WHY, ['main' => 'body:3399cc267b989492']],
        'json {/reply/edit/00000000000040008000000000000061,/status/edit/00000000000040008000000000000041} as member' => [self::NOT_EDITOR_WHY, ['keys' => 'messages,title', 'main' => 'body:5023c0104074710c', 'status' => '403']],
        'post /status/edit/0000000000004000800000000000006a as member-signed' => [self::OTHER_TYPE_WHY, ['main' => 'body:4555ee6c0175c396', 'status' => '404']],
        'post {/reply/delete/00000000000040008000000000000061,/status/delete/00000000000040008000000000000041,/status/delete/0000000000004000800000000000006a} as visitor@private' => [self::PAGE_NAME_WHY, ['shell' => 'idno_pages_entity_delete']],
        'post {/reply/edit/,/reply/edit/00000000000040008000000000000061,/status/edit/,/status/edit/00000000000040008000000000000041,/status/edit/0000000000004000800000000000006a} as visitor@private' => [self::PAGE_NAME_WHY, ['shell' => 'idno_pages_entity_edit']],
        'xhr /annotation/post/ as {admin,member,owner,readonly,visitor}' => [self::ANNOTATION_XHR_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'link,x-clacks-overhead', 'shell' => 'none', 'type' => 'text/html; charset=UTF-8']],
        'xhr /annotation/post/ as {member-signed,owner-signed,visitor@private}' => [self::ANNOTATION_XHR_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'link,x-clacks-overhead']],
        'xhr /reply/edit/00000000000040008000000000000061 as owner-signed' => [self::XHR_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'content_type,formFields,messages,object,posseLinks,services,tags,title,url', 'main' => 'body:9a6d7e64d520fb2d', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'xhr /status/edit/00000000000040008000000000000041 as owner-signed' => [self::XHR_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'content_type,formFields,messages,object,posseLinks,services,tags,title,url', 'main' => 'body:36ef4c9962f39936', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'xhr /status/edit/0000000000004000800000000000006a as {admin,member,owner}' => [self::OTHER_TYPE_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'db2831805e5de5f5', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'status' => '404', 'title' => 'This page can\'t be found.', 'type' => 'text/html;charset=UTF-8']],
        'xhr /status/edit/0000000000004000800000000000006a as {member-signed,owner-signed}' => [self::OTHER_TYPE_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead', 'status' => '404']],
        'xhr {/reply/delete/00000000000040008000000000000061,/status/delete/00000000000040008000000000000041,/status/delete/0000000000004000800000000000006a} as visitor@private' => [self::DELETE_GET_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'db2831805e5de5f5', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.']],
        'xhr {/reply/delete/00000000000040008000000000000061,/status/delete/00000000000040008000000000000041,/status/delete/0000000000004000800000000000006a} as {admin,member,owner}' => [self::DELETE_GET_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'db2831805e5de5f5', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'type' => 'text/html;charset=UTF-8', 'vary' => '-']],
        'xhr {/reply/delete/00000000000040008000000000000061,/status/delete/00000000000040008000000000000041,/status/delete/0000000000004000800000000000006a} as {member-signed,owner-signed}' => [self::DELETE_GET_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead', 'status' => '404', 'vary' => '-']],
        'xhr {/reply/delete/00000000000040008000000000000061,/status/delete/00000000000040008000000000000041,/status/delete/0000000000004000800000000000006a} as {readonly,visitor}' => [self::DELETE_GET_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'db2831805e5de5f5', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'vary' => '-']],
        'xhr {/reply/edit/,/reply/edit/00000000000040008000000000000061,/status/edit/,/status/edit/00000000000040008000000000000041,/status/edit/0000000000004000800000000000006a} as {readonly,visitor,visitor@private}' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit']],
        'xhr {/reply/edit/,/status/edit/} as admin' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '93781bd2fa932ae8', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'What are you up to?', 'type' => 'text/html;charset=UTF-8']],
        'xhr {/reply/edit/,/status/edit/} as member' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'c4bc58cf50f87df9', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'What are you up to?', 'type' => 'text/html;charset=UTF-8']],
        'xhr {/reply/edit/,/status/edit/} as member-signed' => [self::XHR_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'content_type,formFields,messages,object,posseLinks,services,tags,title,url', 'main' => 'body:fa17ccd53aaa7a55', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'xhr {/reply/edit/,/status/edit/} as owner' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'a6b986ad643e4a4d', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'What are you up to?', 'type' => 'text/html;charset=UTF-8']],
        'xhr {/reply/edit/,/status/edit/} as owner-signed' => [self::XHR_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'content_type,formFields,messages,object,posseLinks,services,tags,title,url', 'main' => 'body:a856f33c820d3677', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'xhr {/reply/edit/00000000000040008000000000000061,/status/edit/00000000000040008000000000000041} as member' => [self::NOT_EDITOR_WHY . '; ' . self::XHR_WHY . '; ' . self::PAGE_NAME_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '52bf519e5915e677', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'status' => '403', 'title' => '', 'type' => 'text/html;charset=UTF-8']],
        'xhr {/reply/edit/00000000000040008000000000000061,/status/edit/00000000000040008000000000000041} as member-signed' => [self::NOT_EDITOR_WHY . '; ' . self::XHR_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'messages,title', 'main' => 'body:113889ea007d8ed5', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead', 'status' => '403']],
        '{delete,put} /annotation/post/ as visitor@private' => [self::METHOD_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.']],
        '{delete,put} /annotation/post/ as {admin,member,owner,readonly,visitor}' => [self::METHOD_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'vary' => '-']],
        '{delete,put} /annotation/post/ as {member-signed,owner-signed}' => [self::METHOD_WHY, ['keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        '{delete,put} {/reply/delete/00000000000040008000000000000061,/reply/edit/,/reply/edit/00000000000040008000000000000061,/status/delete/00000000000040008000000000000041,/status/delete/0000000000004000800000000000006a,/status/edit/,/status/edit/00000000000040008000000000000041,/status/edit/0000000000004000800000000000006a} as visitor@private' => [self::METHOD_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.']],
        '{delete,put} {/reply/delete/00000000000040008000000000000061,/reply/edit/,/reply/edit/00000000000040008000000000000061,/status/delete/00000000000040008000000000000041,/status/delete/0000000000004000800000000000006a,/status/edit/,/status/edit/00000000000040008000000000000041,/status/edit/0000000000004000800000000000006a} as {admin,member,owner,readonly,visitor}' => [self::METHOD_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'vary' => '-']],
        '{delete,put} {/reply/delete/00000000000040008000000000000061,/reply/edit/,/reply/edit/00000000000040008000000000000061,/status/delete/00000000000040008000000000000041,/status/delete/0000000000004000800000000000006a,/status/edit/,/status/edit/00000000000040008000000000000041,/status/edit/0000000000004000800000000000006a} as {member-signed,owner-signed}' => [self::METHOD_WHY, ['keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        '{get,json} /annotation/post/ as {member-signed,owner-signed}' => [self::JSON_LOCATION_WHY, ['keys' => 'location', 'shell' => 'json', 'type' => 'application/json']],
        '{get,json} /status/edit/0000000000004000800000000000006a as {member-signed,owner-signed}' => [self::OTHER_TYPE_WHY, ['keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'status' => '404']],
        '{get,json} {/reply/delete/00000000000040008000000000000061,/status/delete/00000000000040008000000000000041,/status/delete/0000000000004000800000000000006a} as {member-signed,owner-signed}' => [self::DELETE_GET_WHY, ['keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        '{get,json} {/reply/edit/,/status/edit/} as member-signed' => [self::NEW_TITLE_WHY, ['main' => 'body:fa17ccd53aaa7a55']],
        '{get,json} {/reply/edit/,/status/edit/} as owner-signed' => [self::NEW_TITLE_WHY, ['main' => 'body:a856f33c820d3677']],
        '{get,json} {/reply/edit/00000000000040008000000000000061,/status/edit/00000000000040008000000000000041} as member-signed' => [self::NOT_EDITOR_WHY, ['keys' => 'messages,title', 'main' => 'body:113889ea007d8ed5', 'status' => '403']],
        'get /entry/edit/ as {admin,member,owner,readonly,visitor,visitor@private}' => [self::PAGE_NAME_WHY, ['shell' => 'idno_pages_entity_edit']],
        'get /media/edit/ as {admin,member,owner}' => [self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY, ['shell' => 'idno_pages_entity_edit', 'title' => 'Upload audio']],
        'get /photo/edit/ as {admin,member,owner}' => [self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY, ['shell' => 'idno_pages_entity_edit', 'title' => 'Upload a picture']],
        'get /photo/edit/00000000000040008000000000000042 as {admin,member,owner}' => [self::OTHER_TYPE_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_entity_edit', 'status' => '404', 'title' => 'This page can\'t be found.']],
        'get {/entry/delete/00000000000040008000000000000062,/media/delete/00000000000040008000000000000064,/photo/delete/00000000000040008000000000000042,/photo/delete/00000000000040008000000000000063} as visitor@private' => [self::DELETE_GET_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.']],
        'get {/entry/delete/00000000000040008000000000000062,/media/delete/00000000000040008000000000000064,/photo/delete/00000000000040008000000000000042,/photo/delete/00000000000040008000000000000063} as {admin,member,owner,readonly,visitor}' => [self::DELETE_GET_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'vary' => '-']],
        'get {/entry/edit/00000000000040008000000000000062,/media/edit/00000000000040008000000000000064,/photo/edit/00000000000040008000000000000063} as member' => [self::NOT_EDITOR_WHY . '; ' . self::PAGE_NAME_WHY, ['main' => '52bf519e5915e677', 'shell' => 'idno_pages_entity_edit', 'status' => '403', 'title' => '']],
        'get {/entry/edit/00000000000040008000000000000062,/media/edit/00000000000040008000000000000064,/photo/edit/00000000000040008000000000000063} as {admin,owner,readonly,visitor,visitor@private}' => [self::PAGE_NAME_WHY, ['shell' => 'idno_pages_entity_edit']],
        'get {/media/edit/,/photo/edit/,/photo/edit/00000000000040008000000000000042} as {readonly,visitor,visitor@private}' => [self::PAGE_NAME_WHY, ['shell' => 'idno_pages_entity_edit']],
        'host {/entry/delete/00000000000040008000000000000062,/entry/edit/,/entry/edit/00000000000040008000000000000062,/media/delete/00000000000040008000000000000064,/media/edit/,/media/edit/00000000000040008000000000000064,/photo/delete/00000000000040008000000000000042,/photo/delete/00000000000040008000000000000063,/photo/edit/,/photo/edit/00000000000040008000000000000042,/photo/edit/00000000000040008000000000000063} as visitor' => [self::HOST_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'vary' => '-']],
        'host {/entry/delete/00000000000040008000000000000062,/entry/edit/,/entry/edit/00000000000040008000000000000062,/media/delete/00000000000040008000000000000064,/media/edit/,/media/edit/00000000000040008000000000000064,/photo/delete/00000000000040008000000000000042,/photo/delete/00000000000040008000000000000063,/photo/edit/,/photo/edit/00000000000040008000000000000042,/photo/edit/00000000000040008000000000000063} as {member-signed,owner-signed}' => [self::HOST_WHY, ['keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        'json /media/edit/ as admin' => [self::NEW_TITLE_WHY, ['main' => 'body:6b8b7516ffee7cc8']],
        'json /media/edit/ as member' => [self::NEW_TITLE_WHY, ['main' => 'body:5f85c76398b3fc54']],
        'json /media/edit/ as owner' => [self::NEW_TITLE_WHY, ['main' => 'body:6d9d78176540fee9']],
        'json /photo/edit/ as admin' => [self::NEW_TITLE_WHY, ['main' => 'body:607c511d7f4c2465']],
        'json /photo/edit/ as member' => [self::NEW_TITLE_WHY, ['main' => 'body:6f9377925ebacc8d']],
        'json /photo/edit/ as owner' => [self::NEW_TITLE_WHY, ['main' => 'body:24bc739c1acb250c']],
        'json /photo/edit/00000000000040008000000000000042 as {admin,member,owner}' => [self::OTHER_TYPE_WHY, ['keys' => 'messages,title', 'main' => 'body:7fc6b7346d76d1c6', 'status' => '404']],
        'json {/entry/delete/00000000000040008000000000000062,/media/delete/00000000000040008000000000000064,/photo/delete/00000000000040008000000000000042,/photo/delete/00000000000040008000000000000063} as visitor@private' => [self::DELETE_GET_WHY, ['main' => 'body:7fc6b7346d76d1c6', 'status' => '404']],
        'json {/entry/delete/00000000000040008000000000000062,/media/delete/00000000000040008000000000000064,/photo/delete/00000000000040008000000000000042,/photo/delete/00000000000040008000000000000063} as {admin,member,owner}' => [self::DELETE_GET_WHY, ['keys' => 'messages,title', 'main' => 'body:7fc6b7346d76d1c6', 'status' => '404', 'vary' => '-']],
        'json {/entry/delete/00000000000040008000000000000062,/media/delete/00000000000040008000000000000064,/photo/delete/00000000000040008000000000000042,/photo/delete/00000000000040008000000000000063} as {readonly,visitor}' => [self::DELETE_GET_WHY, ['main' => 'body:7fc6b7346d76d1c6', 'status' => '404', 'vary' => '-']],
        'json {/entry/edit/00000000000040008000000000000062,/media/edit/00000000000040008000000000000064,/photo/edit/00000000000040008000000000000063} as member' => [self::NOT_EDITOR_WHY, ['keys' => 'messages,title', 'main' => 'body:5023c0104074710c', 'status' => '403']],
        'post /photo/edit/00000000000040008000000000000042 as member-signed' => [self::OTHER_TYPE_WHY, ['main' => 'body:4555ee6c0175c396', 'status' => '404']],
        'post {/entry/delete/00000000000040008000000000000062,/media/delete/00000000000040008000000000000064,/photo/delete/00000000000040008000000000000042,/photo/delete/00000000000040008000000000000063} as visitor@private' => [self::PAGE_NAME_WHY, ['shell' => 'idno_pages_entity_delete']],
        'post {/entry/edit/,/entry/edit/00000000000040008000000000000062,/media/edit/,/media/edit/00000000000040008000000000000064,/photo/edit/,/photo/edit/00000000000040008000000000000042,/photo/edit/00000000000040008000000000000063} as visitor@private' => [self::PAGE_NAME_WHY, ['shell' => 'idno_pages_entity_edit']],
        'xhr /entry/edit/ as member-signed' => [self::XHR_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'content_type,formFields,messages,object,posseLinks,services,title', 'main' => 'body:17d31f407d139826', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'xhr /entry/edit/ as owner-signed' => [self::XHR_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'content_type,formFields,messages,object,posseLinks,services,title', 'main' => 'body:48cee1c4410f9cc2', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'xhr /entry/edit/00000000000040008000000000000062 as owner-signed' => [self::XHR_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'content_type,formFields,messages,object,posseLinks,services,title', 'main' => 'body:a040d9d7d67b3b8d', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'xhr /media/edit/ as member-signed' => [self::XHR_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'content_type,formFields,label,messages,object,posseLinks,services,title', 'main' => 'body:532528219944e695', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'xhr /media/edit/ as owner-signed' => [self::XHR_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'content_type,formFields,label,messages,object,posseLinks,services,title', 'main' => 'body:cbc6bda212178915', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'xhr /media/edit/00000000000040008000000000000064 as owner-signed' => [self::XHR_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'content_type,formFields,label,messages,object,posseLinks,services,title', 'main' => 'body:fbb857efb6d29752', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'xhr /photo/edit/ as member-signed' => [self::XHR_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'content_type,formFields,hide-delete,hide-existing,label,messages,object,posseLinks,services,title', 'main' => 'body:58b5db21574f74b9', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'xhr /photo/edit/ as owner-signed' => [self::XHR_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'content_type,formFields,hide-delete,hide-existing,label,messages,object,posseLinks,services,title', 'main' => 'body:15775345e277d8b8', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'xhr /photo/edit/00000000000040008000000000000042 as {admin,member,owner}' => [self::OTHER_TYPE_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'db2831805e5de5f5', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'status' => '404', 'title' => 'This page can\'t be found.', 'type' => 'text/html;charset=UTF-8']],
        'xhr /photo/edit/00000000000040008000000000000042 as {member-signed,owner-signed}' => [self::OTHER_TYPE_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead', 'status' => '404']],
        'xhr /photo/edit/00000000000040008000000000000063 as owner-signed' => [self::XHR_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'content_type,formFields,hide-delete,hide-existing,label,messages,object,posseLinks,services,title', 'main' => 'body:484a63502ed1ba1d', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'xhr {/entry/delete/00000000000040008000000000000062,/media/delete/00000000000040008000000000000064,/photo/delete/00000000000040008000000000000042,/photo/delete/00000000000040008000000000000063} as visitor@private' => [self::DELETE_GET_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'db2831805e5de5f5', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.']],
        'xhr {/entry/delete/00000000000040008000000000000062,/media/delete/00000000000040008000000000000064,/photo/delete/00000000000040008000000000000042,/photo/delete/00000000000040008000000000000063} as {admin,member,owner}' => [self::DELETE_GET_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'db2831805e5de5f5', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'type' => 'text/html;charset=UTF-8', 'vary' => '-']],
        'xhr {/entry/delete/00000000000040008000000000000062,/media/delete/00000000000040008000000000000064,/photo/delete/00000000000040008000000000000042,/photo/delete/00000000000040008000000000000063} as {member-signed,owner-signed}' => [self::DELETE_GET_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead', 'status' => '404', 'vary' => '-']],
        'xhr {/entry/delete/00000000000040008000000000000062,/media/delete/00000000000040008000000000000064,/photo/delete/00000000000040008000000000000042,/photo/delete/00000000000040008000000000000063} as {readonly,visitor}' => [self::DELETE_GET_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'db2831805e5de5f5', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'vary' => '-']],
        'xhr {/entry/edit/,/entry/edit/00000000000040008000000000000062,/media/edit/,/media/edit/00000000000040008000000000000064,/photo/edit/,/photo/edit/00000000000040008000000000000042,/photo/edit/00000000000040008000000000000063} as {readonly,visitor,visitor@private}' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit']],
        'xhr {/entry/edit/00000000000040008000000000000062,/media/edit/00000000000040008000000000000064,/photo/edit/00000000000040008000000000000063} as member' => [self::XHR_WHY . '; ' . self::NOT_EDITOR_WHY . '; ' . self::PAGE_NAME_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '52bf519e5915e677', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'status' => '403', 'title' => '', 'type' => 'text/html;charset=UTF-8']],
        'xhr {/entry/edit/00000000000040008000000000000062,/media/edit/00000000000040008000000000000064,/photo/edit/00000000000040008000000000000063} as member-signed' => [self::XHR_WHY . '; ' . self::NOT_EDITOR_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'messages,title', 'main' => 'body:113889ea007d8ed5', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead', 'status' => '403']],
        '{delete,put} {/entry/delete/00000000000040008000000000000062,/entry/edit/,/entry/edit/00000000000040008000000000000062,/media/delete/00000000000040008000000000000064,/media/edit/,/media/edit/00000000000040008000000000000064,/photo/delete/00000000000040008000000000000042,/photo/delete/00000000000040008000000000000063,/photo/edit/,/photo/edit/00000000000040008000000000000042,/photo/edit/00000000000040008000000000000063} as visitor@private' => [self::METHOD_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.']],
        '{delete,put} {/entry/delete/00000000000040008000000000000062,/entry/edit/,/entry/edit/00000000000040008000000000000062,/media/delete/00000000000040008000000000000064,/media/edit/,/media/edit/00000000000040008000000000000064,/photo/delete/00000000000040008000000000000042,/photo/delete/00000000000040008000000000000063,/photo/edit/,/photo/edit/00000000000040008000000000000042,/photo/edit/00000000000040008000000000000063} as {admin,member,owner,readonly,visitor}' => [self::METHOD_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'vary' => '-']],
        '{delete,put} {/entry/delete/00000000000040008000000000000062,/entry/edit/,/entry/edit/00000000000040008000000000000062,/media/delete/00000000000040008000000000000064,/media/edit/,/media/edit/00000000000040008000000000000064,/photo/delete/00000000000040008000000000000042,/photo/delete/00000000000040008000000000000063,/photo/edit/,/photo/edit/00000000000040008000000000000042,/photo/edit/00000000000040008000000000000063} as {member-signed,owner-signed}' => [self::METHOD_WHY, ['keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        '{get,json} /media/edit/ as member-signed' => [self::NEW_TITLE_WHY, ['main' => 'body:532528219944e695']],
        '{get,json} /media/edit/ as owner-signed' => [self::NEW_TITLE_WHY, ['main' => 'body:cbc6bda212178915']],
        '{get,json} /photo/edit/ as member-signed' => [self::NEW_TITLE_WHY, ['main' => 'body:58b5db21574f74b9']],
        '{get,json} /photo/edit/ as owner-signed' => [self::NEW_TITLE_WHY, ['main' => 'body:15775345e277d8b8']],
        '{get,json} /photo/edit/00000000000040008000000000000042 as {member-signed,owner-signed}' => [self::OTHER_TYPE_WHY, ['keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'status' => '404']],
        '{get,json} {/entry/delete/00000000000040008000000000000062,/media/delete/00000000000040008000000000000064,/photo/delete/00000000000040008000000000000042,/photo/delete/00000000000040008000000000000063} as {member-signed,owner-signed}' => [self::DELETE_GET_WHY, ['keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        '{get,json} {/entry/edit/00000000000040008000000000000062,/media/edit/00000000000040008000000000000064,/photo/edit/00000000000040008000000000000063} as member-signed' => [self::NOT_EDITOR_WHY, ['keys' => 'messages,title', 'main' => 'body:113889ea007d8ed5', 'status' => '403']],
        'get /checkin/delete/00000000000040008000000000000066 as {admin,member,owner,readonly,visitor}' => [self::DELETE_GET_WHY, ['access-control-allow-origin' => '*', 'main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'type' => 'text/html;charset=UTF-8', 'vary' => '-']],
        'get /checkin/edit/00000000000040008000000000000066 as {readonly,visitor}' => [self::PAGE_NAME_WHY, ['shell' => 'idno_pages_entity_edit']],
        'get /checkin/edit/00000000000040008000000000000066 as member' => [self::NOT_EDITOR_WHY . '; ' . self::PAGE_NAME_WHY, ['main' => '52bf519e5915e677', 'shell' => 'idno_pages_entity_edit', 'status' => '403', 'title' => '']],
        'get /event/edit/ as {admin,member,owner}' => [self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY, ['shell' => 'idno_pages_entity_edit', 'title' => 'Write an event']],
        'get /like/edit/ as {admin,member,owner,readonly,visitor}' => [self::PAGE_NAME_WHY, ['shell' => 'idno_pages_entity_edit']],
        'get /rsvp/edit/ as {admin,member,owner}' => [self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY, ['shell' => 'idno_pages_entity_edit', 'title' => 'Write an RSVP']],
        'get {/checkin/delete/00000000000040008000000000000066,/event/delete/00000000000040008000000000000067,/like/delete/00000000000040008000000000000065,/rsvp/delete/00000000000040008000000000000068} as visitor@private' => [self::DELETE_GET_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.']],
        'get {/checkin/edit/,/event/edit/,/rsvp/edit/} as {readonly,visitor}' => [self::PAGE_NAME_WHY, ['shell' => 'idno_pages_entity_edit']],
        'get {/event/edit/00000000000040008000000000000067,/like/edit/00000000000040008000000000000065,/rsvp/edit/00000000000040008000000000000068} as member' => [self::NOT_EDITOR_WHY . '; ' . self::PAGE_NAME_WHY, ['main' => '52bf519e5915e677', 'shell' => 'idno_pages_entity_edit', 'status' => '403', 'title' => '']],
        'get {/event/edit/00000000000040008000000000000067,/like/edit/00000000000040008000000000000065,/rsvp/edit/00000000000040008000000000000068} as {admin,owner,readonly,visitor}' => [self::PAGE_NAME_WHY, ['shell' => 'idno_pages_entity_edit']],
        'get {/event/delete/00000000000040008000000000000067,/like/delete/00000000000040008000000000000065,/rsvp/delete/00000000000040008000000000000068} as {admin,member,owner,readonly,visitor}' => [self::DELETE_GET_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'vary' => '-']],
        'host /checkin/delete/00000000000040008000000000000066 as visitor' => [self::HOST_WHY, ['access-control-allow-origin' => '*', 'main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'type' => 'text/html;charset=UTF-8', 'vary' => '-']],
        'host /checkin/delete/00000000000040008000000000000066 as {member-signed,owner-signed}' => [self::HOST_WHY, ['access-control-allow-origin' => '*', 'keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead', 'shell' => 'json', 'status' => '404', 'type' => 'application/json', 'vary' => '-']],
        'host {/checkin/edit/,/checkin/edit/00000000000040008000000000000066,/event/delete/00000000000040008000000000000067,/event/edit/,/event/edit/00000000000040008000000000000067,/like/delete/00000000000040008000000000000065,/like/edit/,/like/edit/00000000000040008000000000000065,/rsvp/delete/00000000000040008000000000000068,/rsvp/edit/,/rsvp/edit/00000000000040008000000000000068} as visitor' => [self::HOST_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'vary' => '-']],
        'host {/checkin/edit/,/checkin/edit/00000000000040008000000000000066,/event/delete/00000000000040008000000000000067,/event/edit/,/event/edit/00000000000040008000000000000067,/like/delete/00000000000040008000000000000065,/like/edit/,/like/edit/00000000000040008000000000000065,/rsvp/delete/00000000000040008000000000000068,/rsvp/edit/,/rsvp/edit/00000000000040008000000000000068} as {member-signed,owner-signed}' => [self::HOST_WHY, ['keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        'json /checkin/delete/00000000000040008000000000000066 as {admin,member,owner,readonly,visitor}' => [self::DELETE_GET_WHY, ['access-control-allow-origin' => '*', 'keys' => 'messages,title', 'main' => 'body:7fc6b7346d76d1c6', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead', 'shell' => 'json', 'status' => '404', 'type' => 'application/json', 'vary' => '-']],
        'json /checkin/edit/ as admin' => [self::NEW_TITLE_WHY, ['main' => 'body:67184d4446fb0e46']],
        'json /checkin/edit/ as member' => [self::NEW_TITLE_WHY, ['main' => 'body:5a44bfe4f2f1ab82']],
        'json /checkin/edit/ as owner' => [self::NEW_TITLE_WHY, ['main' => 'body:eb6297772d44d015']],
        'json /event/edit/00000000000040008000000000000067 as {admin,owner}' => [self::EVENT_START_HINT_WHY, ['main' => 'body:3505b8983e64faad']],
        '{get,json} /event/edit/00000000000040008000000000000067 as owner-signed' => [self::EVENT_START_HINT_WHY, ['main' => 'body:bffb6a3a8811d715']],
        'json /event/edit/ as admin' => [self::NEW_TITLE_WHY . '; ' . self::EVENT_START_HINT_WHY, ['main' => 'body:cd573bca05e8e1d6']],
        'json /event/edit/ as member' => [self::NEW_TITLE_WHY . '; ' . self::EVENT_START_HINT_WHY, ['main' => 'body:a8d91b0b6330ca00']],
        'json /event/edit/ as owner' => [self::NEW_TITLE_WHY . '; ' . self::EVENT_START_HINT_WHY, ['main' => 'body:ca49dd96a1a92a31']],
        'json /rsvp/edit/ as admin' => [self::NEW_TITLE_WHY, ['main' => 'body:ac4c802b2a5fa7f8']],
        'json /rsvp/edit/ as member' => [self::NEW_TITLE_WHY, ['main' => 'body:c02df427ed0e0e6f']],
        'json /rsvp/edit/ as owner' => [self::NEW_TITLE_WHY, ['main' => 'body:844f81e6245ccacb']],
        'json {/checkin/delete/00000000000040008000000000000066,/event/delete/00000000000040008000000000000067,/like/delete/00000000000040008000000000000065,/rsvp/delete/00000000000040008000000000000068} as visitor@private' => [self::DELETE_GET_WHY, ['main' => 'body:7fc6b7346d76d1c6', 'status' => '404']],
        'json {/checkin/edit/00000000000040008000000000000066,/event/edit/00000000000040008000000000000067,/like/edit/00000000000040008000000000000065,/rsvp/edit/00000000000040008000000000000068} as member' => [self::NOT_EDITOR_WHY, ['keys' => 'messages,title', 'main' => 'body:5023c0104074710c', 'status' => '403']],
        'json {/event/delete/00000000000040008000000000000067,/like/delete/00000000000040008000000000000065,/rsvp/delete/00000000000040008000000000000068} as {admin,member,owner}' => [self::DELETE_GET_WHY, ['keys' => 'messages,title', 'main' => 'body:7fc6b7346d76d1c6', 'status' => '404', 'vary' => '-']],
        'json {/event/delete/00000000000040008000000000000067,/like/delete/00000000000040008000000000000065,/rsvp/delete/00000000000040008000000000000068} as {readonly,visitor}' => [self::DELETE_GET_WHY, ['main' => 'body:7fc6b7346d76d1c6', 'status' => '404', 'vary' => '-']],
        'post {/checkin/delete/00000000000040008000000000000066,/event/delete/00000000000040008000000000000067,/like/delete/00000000000040008000000000000065,/rsvp/delete/00000000000040008000000000000068} as visitor@private' => [self::PAGE_NAME_WHY, ['shell' => 'idno_pages_entity_delete']],
        'xhr /checkin/delete/00000000000040008000000000000066 as {admin,member,owner,readonly,visitor}' => [self::DELETE_GET_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'db2831805e5de5f5', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'type' => 'text/html;charset=UTF-8', 'vary' => '-']],
        'xhr /checkin/edit/ as member-signed' => [self::XHR_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'content_type,formFields,label,messages,object,posseLinks,services,title', 'main' => 'body:a1d5e33a662d4111', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'xhr /checkin/edit/ as owner-signed' => [self::XHR_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'content_type,formFields,label,messages,object,posseLinks,services,title', 'main' => 'body:9fa19c78c983b072', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'xhr /checkin/edit/00000000000040008000000000000066 as owner-signed' => [self::XHR_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'content_type,formFields,label,messages,object,posseLinks,services,title', 'main' => 'body:081bcbc8c0171121', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'xhr /event/edit/ as member-signed' => [self::XHR_WHY . '; ' . self::EVENT_START_HINT_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'content_type,formFields,messages,object,posseLinks,services,title', 'main' => 'body:dddc7cbe775c77aa', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'xhr /event/edit/ as owner-signed' => [self::XHR_WHY . '; ' . self::EVENT_START_HINT_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'content_type,formFields,messages,object,posseLinks,services,title', 'main' => 'body:787bb90fa7047761', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'xhr /event/edit/00000000000040008000000000000067 as owner-signed' => [self::XHR_WHY . '; ' . self::EVENT_START_HINT_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'content_type,formFields,messages,object,posseLinks,services,title', 'main' => 'body:bffb6a3a8811d715', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'xhr /like/edit/ as member-signed' => [self::XHR_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'content_type,formFields,label,messages,object,posseLinks,services,title,url', 'main' => 'body:ea930f63aacc934d', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'xhr /like/edit/ as owner-signed' => [self::XHR_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'content_type,formFields,label,messages,object,posseLinks,services,title,url', 'main' => 'body:31de399985186ccb', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'xhr /like/edit/00000000000040008000000000000065 as owner-signed' => [self::XHR_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'content_type,formFields,label,messages,object,posseLinks,services,title,url', 'main' => 'body:440a4cfa46ee5599', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'xhr /rsvp/edit/ as member-signed' => [self::XHR_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'content_type,formFields,messages,object,posseLinks,services,title,url', 'main' => 'body:99269f4ea0575352', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'xhr /rsvp/edit/ as owner-signed' => [self::XHR_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'content_type,formFields,messages,object,posseLinks,services,title,url', 'main' => 'body:d50ffeca083b6428', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'xhr /rsvp/edit/00000000000040008000000000000068 as owner-signed' => [self::XHR_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'content_type,formFields,id,messages,object,posseLinks,services,title,url', 'main' => 'body:6bb2244140945c9b', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'xhr {/checkin/delete/00000000000040008000000000000066,/event/delete/00000000000040008000000000000067,/like/delete/00000000000040008000000000000065,/rsvp/delete/00000000000040008000000000000068} as visitor@private' => [self::DELETE_GET_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'db2831805e5de5f5', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.']],
        'xhr {/checkin/delete/00000000000040008000000000000066,/event/delete/00000000000040008000000000000067,/like/delete/00000000000040008000000000000065,/rsvp/delete/00000000000040008000000000000068} as {member-signed,owner-signed}' => [self::DELETE_GET_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead', 'status' => '404', 'vary' => '-']],
        'xhr {/checkin/edit/,/checkin/edit/00000000000040008000000000000066,/event/edit/,/event/edit/00000000000040008000000000000067,/like/edit/,/like/edit/00000000000040008000000000000065,/rsvp/edit/,/rsvp/edit/00000000000040008000000000000068} as {readonly,visitor,visitor@private}' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit']],
        'xhr {/checkin/edit/00000000000040008000000000000066,/event/edit/00000000000040008000000000000067,/like/edit/00000000000040008000000000000065,/rsvp/edit/00000000000040008000000000000068} as member' => [self::NOT_EDITOR_WHY . '; ' . self::XHR_WHY . '; ' . self::PAGE_NAME_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '52bf519e5915e677', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'status' => '403', 'title' => '', 'type' => 'text/html;charset=UTF-8']],
        'xhr {/checkin/edit/00000000000040008000000000000066,/event/edit/00000000000040008000000000000067,/like/edit/00000000000040008000000000000065,/rsvp/edit/00000000000040008000000000000068} as member-signed' => [self::NOT_EDITOR_WHY . '; ' . self::XHR_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'messages,title', 'main' => 'body:113889ea007d8ed5', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead', 'status' => '403']],
        'xhr {/event/delete/00000000000040008000000000000067,/like/delete/00000000000040008000000000000065,/rsvp/delete/00000000000040008000000000000068} as {admin,member,owner}' => [self::DELETE_GET_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'db2831805e5de5f5', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'type' => 'text/html;charset=UTF-8', 'vary' => '-']],
        'xhr {/event/delete/00000000000040008000000000000067,/like/delete/00000000000040008000000000000065,/rsvp/delete/00000000000040008000000000000068} as {readonly,visitor}' => [self::DELETE_GET_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'db2831805e5de5f5', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'vary' => '-']],
        '{delete,put} {/checkin/delete/00000000000040008000000000000066,/checkin/edit/,/checkin/edit/00000000000040008000000000000066,/event/delete/00000000000040008000000000000067,/event/edit/,/event/edit/00000000000040008000000000000067,/like/delete/00000000000040008000000000000065,/like/edit/,/like/edit/00000000000040008000000000000065,/rsvp/delete/00000000000040008000000000000068,/rsvp/edit/,/rsvp/edit/00000000000040008000000000000068} as visitor@private' => [self::METHOD_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.']],
        '{delete,put} {/checkin/delete/00000000000040008000000000000066,/checkin/edit/,/checkin/edit/00000000000040008000000000000066,/event/delete/00000000000040008000000000000067,/event/edit/,/event/edit/00000000000040008000000000000067,/like/delete/00000000000040008000000000000065,/like/edit/,/like/edit/00000000000040008000000000000065,/rsvp/delete/00000000000040008000000000000068,/rsvp/edit/,/rsvp/edit/00000000000040008000000000000068} as {admin,member,owner,readonly,visitor}' => [self::METHOD_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'vary' => '-']],
        '{delete,put} {/checkin/delete/00000000000040008000000000000066,/checkin/edit/,/checkin/edit/00000000000040008000000000000066,/event/delete/00000000000040008000000000000067,/event/edit/,/event/edit/00000000000040008000000000000067,/like/delete/00000000000040008000000000000065,/like/edit/,/like/edit/00000000000040008000000000000065,/rsvp/delete/00000000000040008000000000000068,/rsvp/edit/,/rsvp/edit/00000000000040008000000000000068} as {member-signed,owner-signed}' => [self::METHOD_WHY, ['keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        '{get,json} /checkin/delete/00000000000040008000000000000066 as {member-signed,owner-signed}' => [self::DELETE_GET_WHY, ['access-control-allow-origin' => '*', 'keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead', 'shell' => 'json', 'status' => '404', 'type' => 'application/json', 'vary' => '-']],
        '{get,json} /checkin/edit/ as member-signed' => [self::NEW_TITLE_WHY, ['main' => 'body:a1d5e33a662d4111']],
        '{get,json} /checkin/edit/ as owner-signed' => [self::NEW_TITLE_WHY, ['main' => 'body:9fa19c78c983b072']],
        '{get,json} /event/edit/ as member-signed' => [self::NEW_TITLE_WHY . '; ' . self::EVENT_START_HINT_WHY, ['main' => 'body:dddc7cbe775c77aa']],
        '{get,json} /event/edit/ as owner-signed' => [self::NEW_TITLE_WHY . '; ' . self::EVENT_START_HINT_WHY, ['main' => 'body:787bb90fa7047761']],
        '{get,json} /rsvp/edit/ as member-signed' => [self::NEW_TITLE_WHY, ['main' => 'body:99269f4ea0575352']],
        '{get,json} /rsvp/edit/ as owner-signed' => [self::NEW_TITLE_WHY, ['main' => 'body:d50ffeca083b6428']],
        '{get,json} {/checkin/edit/00000000000040008000000000000066,/event/edit/00000000000040008000000000000067,/like/edit/00000000000040008000000000000065,/rsvp/edit/00000000000040008000000000000068} as member-signed' => [self::NOT_EDITOR_WHY, ['keys' => 'messages,title', 'main' => 'body:113889ea007d8ed5', 'status' => '403']],
        '{get,json} {/event/delete/00000000000040008000000000000067,/like/delete/00000000000040008000000000000065,/rsvp/delete/00000000000040008000000000000068} as {member-signed,owner-signed}' => [self::DELETE_GET_WHY, ['keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        '{get,post} {/checkin/edit/,/checkin/edit/00000000000040008000000000000066,/event/edit/,/event/edit/00000000000040008000000000000067,/like/edit/,/like/edit/00000000000040008000000000000065,/rsvp/edit/,/rsvp/edit/00000000000040008000000000000068} as visitor@private' => [self::PAGE_NAME_WHY, ['shell' => 'idno_pages_entity_edit']],
        'get /service/geo/geocoder/ as readonly' => [self::LOOKUP_WRITE_WHY, ['access-control-allow-origin' => '*', 'main' => '52bf519e5915e677', 'shell' => 'idno_pages_service_geo_geocoder', 'status' => '403', 'title' => '', 'type' => 'text/html;charset=UTF-8']],
        'host /service/geo/geocoder/ as visitor' => [self::HOST_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'vary' => '-']],
        'host /service/geo/geocoder/ as {member-signed,owner-signed}' => [self::HOST_WHY, ['access-control-allow-origin' => '*', 'keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead', 'shell' => 'json', 'status' => '404', 'type' => 'application/json', 'vary' => '-']],
        'json /service/geo/geocoder/ as readonly' => [self::LOOKUP_WRITE_WHY, ['access-control-allow-origin' => '*', 'keys' => 'messages,title', 'main' => 'body:5023c0104074710c', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead', 'shell' => 'json', 'status' => '403', 'type' => 'application/json']],
        'post /service/geo/geocoder/ as {admin,member,owner,readonly,visitor}' => [self::METHOD_WHY, ['access-control-allow-origin' => '*', 'location' => '-', 'main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'token' => 'none', 'type' => 'text/html;charset=UTF-8', 'vary' => '-']],
        'xhr /service/geo/geocoder/ as readonly' => [self::LOOKUP_WRITE_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '52bf519e5915e677', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_service_geo_geocoder', 'status' => '403', 'title' => '', 'type' => 'text/html;charset=UTF-8']],
        'xhr /service/geo/geocoder/ as {admin,member,member-signed,owner,owner-signed}' => [self::XHR_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'link,x-clacks-overhead', 'shell' => 'none', 'type' => 'text/html; charset=UTF-8']],
        'xhr /service/geo/geocoder/ as {visitor,visitor@private}' => [self::XHR_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'link,x-clacks-overhead']],
        '{delete,post,put} /service/geo/geocoder/ as visitor@private' => [self::METHOD_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.']],
        '{delete,put} /service/geo/geocoder/ as {admin,member,owner,readonly,visitor}' => [self::METHOD_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'vary' => '-']],
        '{delete,put} /service/geo/geocoder/ as {member-signed,owner-signed}' => [self::METHOD_WHY, ['keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        'get /attachment/00000000000040008000000000000063/00000000000040008000000000000013/ as visitor@private' => [self::ATTACHMENT_GET_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.']],
        'get /attachment/00000000000040008000000000000063/00000000000040008000000000000013/ as {admin,member,owner,readonly,visitor}' => [self::ATTACHMENT_GET_WHY, ['access-control-allow-origin' => '*', 'main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'type' => 'text/html;charset=UTF-8', 'vary' => '-']],
        'get /delete/00000000000040008000000000000041 as visitor@private' => [self::DELETE_GET_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.']],
        'get /delete/00000000000040008000000000000041 as {admin,member,owner,readonly,visitor}' => [self::DELETE_GET_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'vary' => '-']],
        'host /attachment/00000000000040008000000000000063/00000000000040008000000000000013/ as visitor' => [self::HOST_WHY, ['access-control-allow-origin' => '*', 'main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'type' => 'text/html;charset=UTF-8', 'vary' => '-']],
        'host /attachment/00000000000040008000000000000063/00000000000040008000000000000013/ as {member-signed,owner-signed}' => [self::HOST_WHY, ['access-control-allow-origin' => '*', 'keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead', 'shell' => 'json', 'status' => '404', 'type' => 'application/json', 'vary' => '-']],
        'host /delete/00000000000040008000000000000041 as visitor' => [self::HOST_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'vary' => '-']],
        'host /delete/00000000000040008000000000000041 as {member-signed,owner-signed}' => [self::HOST_WHY, ['main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        'host /edit/00000000000040008000000000000041 as member-signed' => [self::HOST_WHY, ['access-control-allow-origin' => '*', 'keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead', 'shell' => 'json', 'status' => '404', 'type' => 'application/json', 'vary' => '-']],
        'host /edit/00000000000040008000000000000041 as owner-signed' => [self::HOST_WHY, ['keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        'host /edit/00000000000040008000000000000041 as visitor' => [self::HOST_WHY, ['access-control-allow-origin' => '*', 'location' => '-', 'main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'type' => 'text/html;charset=UTF-8', 'vary' => '-']],
        'json /attachment/00000000000040008000000000000063/00000000000040008000000000000013/ as visitor@private' => [self::ATTACHMENT_GET_WHY, ['main' => 'body:7fc6b7346d76d1c6', 'status' => '404']],
        'json /attachment/00000000000040008000000000000063/00000000000040008000000000000013/ as {admin,member,owner,readonly,visitor}' => [self::ATTACHMENT_GET_WHY, ['access-control-allow-origin' => '*', 'keys' => 'messages,title', 'main' => 'body:7fc6b7346d76d1c6', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead', 'shell' => 'json', 'status' => '404', 'type' => 'application/json', 'vary' => '-']],
        'json /delete/00000000000040008000000000000041 as visitor@private' => [self::DELETE_GET_WHY, ['main' => 'body:7fc6b7346d76d1c6', 'status' => '404']],
        'json /delete/00000000000040008000000000000041 as {admin,member,owner,readonly,visitor}' => [self::DELETE_GET_WHY, ['main' => 'body:7fc6b7346d76d1c6', 'status' => '404', 'vary' => '-']],
        'post /edit/00000000000040008000000000000041 as member-signed' => [self::POST_EDIT_WHY, ['keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        'post /edit/00000000000040008000000000000041 as visitor@private' => [self::POST_EDIT_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.']],
        'post /edit/00000000000040008000000000000041 as {admin,member,owner,readonly,visitor}' => [self::POST_EDIT_WHY, ['access-control-allow-origin' => '*', 'location' => '-', 'main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'token' => 'none', 'type' => 'text/html;charset=UTF-8', 'vary' => '-']],
        'xhr /attachment/00000000000040008000000000000063/00000000000040008000000000000013/ as visitor@private' => [self::ATTACHMENT_GET_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'db2831805e5de5f5', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.']],
        'xhr /attachment/00000000000040008000000000000063/00000000000040008000000000000013/ as {admin,member,owner,readonly,visitor}' => [self::ATTACHMENT_GET_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'db2831805e5de5f5', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'type' => 'text/html;charset=UTF-8', 'vary' => '-']],
        'xhr /attachment/00000000000040008000000000000063/00000000000040008000000000000013/ as {member-signed,owner-signed}' => [self::ATTACHMENT_GET_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead', 'status' => '404', 'vary' => '-']],
        'xhr /delete/00000000000040008000000000000041 as visitor@private' => [self::DELETE_GET_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'db2831805e5de5f5', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.']],
        'xhr /delete/00000000000040008000000000000041 as {admin,member,owner,readonly,visitor}' => [self::DELETE_GET_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'db2831805e5de5f5', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'vary' => '-']],
        'xhr /delete/00000000000040008000000000000041 as {member-signed,owner-signed}' => [self::DELETE_GET_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'body:4555ee6c0175c396', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead', 'status' => '404', 'vary' => '-']],
        'xhr /edit/00000000000040008000000000000041 as owner-signed' => [self::XHR_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'xhr /edit/00000000000040008000000000000041 as {admin,member-signed,owner,visitor@private}' => [self::XHR_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'link,x-clacks-overhead']],
        'xhr /edit/00000000000040008000000000000041 as {member,readonly,visitor}' => [self::XHR_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'link,x-clacks-overhead', 'shell' => 'none', 'type' => 'text/html; charset=UTF-8']],
        '{delete,put} {/attachment/00000000000040008000000000000063/00000000000040008000000000000013/,/delete/00000000000040008000000000000041,/edit/00000000000040008000000000000041} as visitor@private' => [self::METHOD_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.']],
        '{delete,put} {/attachment/00000000000040008000000000000063/00000000000040008000000000000013/,/delete/00000000000040008000000000000041,/edit/00000000000040008000000000000041} as {admin,member,owner,readonly,visitor}' => [self::METHOD_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'vary' => '-']],
        '{delete,put} {/attachment/00000000000040008000000000000063/00000000000040008000000000000013/,/delete/00000000000040008000000000000041,/edit/00000000000040008000000000000041} as {member-signed,owner-signed}' => [self::METHOD_WHY, ['keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        '{get,json} /attachment/00000000000040008000000000000063/00000000000040008000000000000013/ as {member-signed,owner-signed}' => [self::ATTACHMENT_GET_WHY, ['access-control-allow-origin' => '*', 'keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead', 'shell' => 'json', 'status' => '404', 'type' => 'application/json', 'vary' => '-']],
        '{get,json} /delete/00000000000040008000000000000041 as {member-signed,owner-signed}' => [self::DELETE_GET_WHY, ['main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        '{get,json} /edit/00000000000040008000000000000041 as member-signed' => [self::JSON_LOCATION_WHY, ['keys' => 'location', 'shell' => 'json', 'type' => 'application/json']],
    ];

    /** Cells whose `main` shows the server in a way no fragment can name, by glob => what varies. */
    public const ENVIRONMENT = [];

    /** Fragments of an answer that vary, by glob => list of [pattern, replacement, what varies]. */
    public const MASKS = [
        '* /{status,reply,entry,photo,media,like,checkin,event,rsvp}/edit/ as *' => [
            ['/("(?:published|updated)": ")\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d"/', '$1{now}"', 'the times of the post a new-post form describes, which does not exist yet: made when the page is drawn'],
        ],
        '* /share/ as *' => [
            ['/("(?:published|updated)": ")\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d"/', '$1{now}"', 'the times of the post the share page\'s form describes, which does not exist yet'],
        ],
        '**' => [
            ['/("id": "(?:body|editor-))\d{1,4}"/', '$1{n}"', 'the id of a rich text field in the JSON of a form, a number from rand() (PageNormaliser numbers it only in HTML)'],
        ],
    ];

    /** The segment of each content type's addresses => the fixed id of Bob's post of that type (`PermalinkSiteCase`). */
    private const SEGMENTS = [
        'status' => '00000000000040008000000000000041',
        'reply' => '00000000000040008000000000000061',
        'entry' => '00000000000040008000000000000062',
        'photo' => '00000000000040008000000000000063',
        'media' => '00000000000040008000000000000064',
        'like' => '00000000000040008000000000000065',
        'checkin' => '00000000000040008000000000000066',
        'event' => '00000000000040008000000000000067',
        'rsvp' => '00000000000040008000000000000068',
    ];

    /** Bob's public note and his photo, and the file of the photo. */
    private const NOTE = '00000000000040008000000000000041';

    private const PHOTO = '00000000000040008000000000000063';

    private const PHOTO_FILE = '00000000000040008000000000000013';

    /** Bob's note for the members and his photo for the members: posts of one type asked for at the addresses of another. */
    private const SITE_NOTE = '00000000000040008000000000000042';

    private const SITE_PHOTO = '0000000000004000800000000000006a';

    private const SESSION_CALLERS = ['visitor', 'owner', 'member', 'admin', 'readonly'];

    private const HANDLES = ['owner' => 'bob', 'member' => 'carol', 'admin' => 'ada', 'readonly' => 'dora'];

    /** @var array<string, array<string, string>> the session cookie of each handle, by test class */
    private static array $cookies = [];

    /** @var array<string, array<string, string>> the form token of each handle's session, by test class */
    private static array $tokens = [];

    /** @var array<string, array<string, string>> the API key of each handle a signed caller signs with, by test class */
    private static array $keys = [];

    /** The address of the same site served as a private one (`walled_garden`). */
    private string $privateUrl = '';

    /** @var array<string, string> the message the site adds when a POST has no valid form token, by test class */
    private static array $refusals = [];

    protected function seedSharedSite(): void
    {
        $this->seedPermalinkContent();
        $this->seedReadOnlyMember();
        $class = static::class;
        self::$keys[$class] = ['bob' => $this->storedKeyOf('bob'), 'carol' => $this->storedKeyOf('carol')];
        foreach (self::HANDLES as $handle) {
            self::$cookies[$class][$handle] = $this->sessionOf($handle);
            self::$tokens[$class][$handle] = $this->tokenWith(['Cookie' => self::$cookies[$class][$handle]]);
        }
        // the message the site adds for a POST with no form token, as it makes it, so that no wording is kept here
        $this->site()->request('POST', 'status/edit/', ['Cookie' => self::$cookies[$class]['bob']], '');
        $refusal = $this->matrixMessagesAfter(self::$cookies[$class]['bob'], $this->site());
        $this->assertCount(1, $refusal, 'a POST with no form token leaves one message in the session');
        self::$refusals[$class] = $refusal[0];
    }

    /** A session of the member, logged in through the form (a member the site lets read and not write has no account settings to check it with). */
    private function sessionOf(string $handle): string
    {
        $form = $this->site()->request('GET', 'session/login');
        $cookie = self::sessionCookie($form);
        $login = $this->site()->request('POST', 'session/login', ['Cookie' => $cookie], self::formToken($form->body, 'session/login') + ['email' => $handle, 'password' => self::PASSWORD]);
        $this->assertSame(302, $login->status, $handle . ' logs in');
        $cookie = self::sessionCookieOrNull($login) ?? $cookie;
        $me = $this->site()->request('GET', 'currentUser?_t=json', ['Cookie' => $cookie]);
        $this->assertSame(200, $me->status, $handle . ' is logged in');
        $this->assertStringContainsString('profile\\/' . $handle, $me->body, $handle . ' is the member logged in');

        return $cookie;
    }

    public static function tearDownAfterClass(): void
    {
        unset(self::$cookies[static::class], self::$tokens[static::class], self::$keys[static::class], self::$refusals[static::class]);
        parent::tearDownAfterClass();
    }

    /**
     * The addresses, each with whether a signed member's POST to it is refused before anything is written (Bob's post's edit and delete addresses and
     * his photo's file).
     *
     * @return array<string, bool>
     */
    private static function addresses(): array
    {
        $addresses = [];
        foreach (self::SEGMENTS as $segment => $id) {
            $addresses['/' . $segment . '/edit/'] = false;
            $addresses['/' . $segment . '/edit/' . $id] = true;
            $addresses['/' . $segment . '/delete/' . $id] = true;
        }

        return $addresses + [
            '/status/edit/' . self::SITE_PHOTO => true,
            '/status/delete/' . self::SITE_PHOTO => true,
            '/photo/edit/' . self::SITE_NOTE => true,
            '/photo/delete/' . self::SITE_NOTE => true,
            '/edit/' . self::NOTE => true,
            '/delete/' . self::NOTE => true,
            '/attachment/' . self::PHOTO . '/' . self::PHOTO_FILE . '/' => true,
            '/annotation/post/' => false,
            '/share/' => false,
            '/profile/bob/edit/' => false,
            '/service/geo/geocoder/' => false,
        ];
    }

    protected function matrixCells(): array
    {
        $cells = [];
        $cell = static fn (string $form, string $path, string $caller, string $site = 'open'): array => [
            'key' => $form . ' ' . $path . ' as ' . $caller . ($site === 'private' ? '@private' : ''), 'form' => $form, 'path' => $path, 'caller' => $caller, 'site' => $site,
        ];
        foreach (self::addresses() as $path => $refusesSignedMember) {
            foreach (self::SESSION_CALLERS as $caller) {
                foreach (['get', 'json', 'xhr', 'post', 'put', 'delete'] as $form) {
                    $cells[] = $cell($form, $path, $caller);
                }
            }
            $cells[] = $cell('host', $path, 'visitor');
            foreach (['owner-signed', 'member-signed'] as $caller) {
                foreach (['get', 'json', 'xhr', 'put', 'delete', 'host'] as $form) {
                    $cells[] = $cell($form, $path, $caller);
                }
            }
            // a visitor of the same site served as a private one, refused at its door
            foreach (['get', 'json', 'xhr', 'post', 'put', 'delete'] as $form) {
                $cells[] = $cell($form, $path, 'visitor', 'private');
            }
            if ($refusesSignedMember) {
                $cells[] = $cell('post', $path, 'member-signed');
            }
        }

        return $cells;
    }

    /**
     * Catches: a moved page that opens to a visitor, a member the site does not let write or another member's request, or changes status, shell, title,
     * redirect, caching lines or what its `<main>` shows, for any form of request.
     */
    public function testEveryCallerGetsTheAnswerItGotBefore(): void
    {
        $this->privateUrl = $this->startExtraServer(['IDNO_WALLED_GARDEN' => '1']);
        $this->runAnswerMatrix();
    }

    protected function matrixAnswer(array $cell): array
    {
        ['key' => $key, 'form' => $form, 'path' => $path, 'caller' => $caller] = $cell;
        $class = static::class;
        $private = ($cell['site'] ?? 'open') === 'private';
        $client = $private ? new HttpSiteClient($this->privateUrl) : $this->site();
        $base = $private ? $this->privateUrl : $this->baseUrl();
        $handle = self::HANDLES[str_replace('-signed', '', $caller)] ?? null;
        $headers = [];
        $query = '';
        if ($form === 'json') {
            $query = '?_t=json';
        } elseif ($form === 'xhr') {
            $headers['X-Requested-With'] = 'XMLHttpRequest';
        } elseif ($form === 'host') {
            $headers['Host'] = 'bad host!';
        }
        if (str_ends_with($caller, '-signed')) {
            $headers += self::signedHeadersFor((string) $handle, self::$keys[$class][$handle], $path . $query);
        } elseif ($handle !== null) {
            $headers['Cookie'] = self::$cookies[$class][$handle];
        }
        $method = match ($form) {
            'post' => 'POST',
            'put' => 'PUT',
            'delete' => 'DELETE',
            default => 'GET',
        };
        $response = $client->request($method, $path . $query, $headers, $method === 'GET' ? null : '');
        $this->matrixNoteLeaks($key, $this->leaksIn($response, $handle !== null && !str_ends_with($caller, '-signed') ? $handle : null));
        $token = null;
        if (in_array($form, ['post', 'put', 'delete'], true)) {
            // A refused POST leaves the refusal's message in the session; the session is read afterwards (which uses the message up)
            $cookie = $headers['Cookie'] ?? self::sessionCookieOrNull($response);
            $messages = $cookie === null ? [] : $this->matrixMessagesAfter($cookie, $client);
            if ($form === 'post') {
                $token = str_ends_with($caller, '-signed') ? 'signed' : ($messages === [] ? 'none' : (in_array(self::$refusals[$class], $messages, true) ? 'refused' : 'other'));
            }
        }

        return $this->matrixDescribe($response, $base, $key, $token);
    }

    /**
     * The seeded secrets an answer holds anywhere: the signing members' API keys, the password, a password hash, and the form token and session id of any
     * session but the caller's own.
     *
     * @return list<string>
     */
    private function leaksIn(SiteResponse $r, ?string $own): array
    {
        $class = static::class;
        $secrets = ['the API key of bob' => self::$keys[$class]['bob'], 'the API key of carol' => self::$keys[$class]['carol'], 'the seeded password' => self::PASSWORD, 'a password hash' => '$2y$'];
        foreach (self::HANDLES as $handle) {
            if ($handle !== $own) {
                $secrets['the form token of ' . $handle . '\'s session'] = self::$tokens[$class][$handle];
                $secrets['the session id of ' . $handle] = substr(self::$cookies[$class][$handle], (int) strpos(self::$cookies[$class][$handle], '=') + 1);
            }
        }
        $haystack = $r->status . "\n" . implode("\n", $r->lines) . "\n" . $r->body;
        $found = [];
        foreach ($secrets as $what => $secret) {
            if (str_contains($haystack, $secret)) {
                $found[] = $what;
            }
        }

        return $found;
    }

    protected static function matrixFixture(): string
    {
        return __DIR__ . '/fixtures/content-pages-matrix.txt';
    }

    protected static function matrixHeading(): string
    {
        return '# What every page that edits, deletes or uploads content answers to every kind of caller, recorded from the pages as they are: see ContentPagesMatrixTest.';
    }

    protected static function matrixScratchPrefix(): string
    {
        return 'idno-content-matrix-';
    }

    protected function matrixSecrets(): array
    {
        $class = static::class;

        return [...array_values(self::$keys[$class] ?? []), self::PASSWORD, ...array_map(static fn (string $cookie): string => substr($cookie, (int) strpos($cookie, '=') + 1), array_values(self::$cookies[$class] ?? []))];
    }

    protected function matrixSecretMasks(): array
    {
        $class = static::class;

        return ['{bob-key}' => self::$keys[$class]['bob'], '{carol-key}' => self::$keys[$class]['carol']];
    }

    protected function matrixKnownAddresses(): array
    {
        return ['ada@example.com', 'bob@example.com', 'carol@example.com', 'dora@example.com', 'site@example.com'];
    }
}
