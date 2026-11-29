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

    private const SHARE_WHY = 'the share page sends the member to the status form with what it found in the form\'s address, because that form is a page of the site now (the legacy share page drew the status plugin\'s own edit page inside itself)';

    /** Cells that answer differently ON PURPOSE, by glob of the cell's key => [reason, [field => value now]]: see AnswerMatrix. */
    public const CHANGED = [
        'get /share/ as {admin,member,owner,readonly}' => [self::SHARE_WHY, ['access-control-allow-origin' => '-', 'location' => '{site}/status/edit?body=+&hidenav=&sharing=1&share_type=note', 'main' => '-', 'shell' => 'none', 'status' => '302', 'title' => '-', 'type' => 'text/html; charset=UTF-8']],
        'get /status/edit/0000000000004000800000000000006a as {admin,member,owner}' => [self::OTHER_TYPE_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_entity_edit', 'status' => '404', 'title' => 'This page can\'t be found.']],
        'get {/reply/delete/00000000000040008000000000000061,/status/delete/00000000000040008000000000000041,/status/delete/0000000000004000800000000000006a} as visitor@private' => [self::DELETE_GET_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.']],
        'get {/reply/delete/00000000000040008000000000000061,/status/delete/00000000000040008000000000000041,/status/delete/0000000000004000800000000000006a} as {admin,member,owner,readonly,visitor}' => [self::DELETE_GET_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'vary' => '-']],
        'get {/reply/edit/,/status/edit/,/status/edit/0000000000004000800000000000006a} as {readonly,visitor,visitor@private}' => [self::PAGE_NAME_WHY, ['shell' => 'idno_pages_entity_edit']],
        'get {/reply/edit/,/status/edit/} as {admin,member,owner}' => [self::PAGE_NAME_WHY . '; ' . self::NEW_TITLE_WHY, ['shell' => 'idno_pages_entity_edit', 'title' => 'What are you up to?']],
        'get {/reply/edit/00000000000040008000000000000061,/status/edit/00000000000040008000000000000041} as member' => [self::NOT_EDITOR_WHY . '; ' . self::PAGE_NAME_WHY, ['main' => '52bf519e5915e677', 'shell' => 'idno_pages_entity_edit', 'status' => '403', 'title' => '']],
        'get {/reply/edit/00000000000040008000000000000061,/status/edit/00000000000040008000000000000041} as {admin,owner,readonly,visitor,visitor@private}' => [self::PAGE_NAME_WHY, ['shell' => 'idno_pages_entity_edit']],
        'host {/reply/delete/00000000000040008000000000000061,/reply/edit/,/reply/edit/00000000000040008000000000000061,/status/delete/00000000000040008000000000000041,/status/delete/0000000000004000800000000000006a,/status/edit/,/status/edit/00000000000040008000000000000041,/status/edit/0000000000004000800000000000006a} as visitor' => [self::HOST_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'vary' => '-']],
        'host {/reply/delete/00000000000040008000000000000061,/reply/edit/,/reply/edit/00000000000040008000000000000061,/status/delete/00000000000040008000000000000041,/status/delete/0000000000004000800000000000006a,/status/edit/,/status/edit/00000000000040008000000000000041,/status/edit/0000000000004000800000000000006a} as {member-signed,owner-signed}' => [self::HOST_WHY, ['keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        'json /share/ as {admin,member,owner,readonly}' => [self::SHARE_WHY, ['access-control-allow-origin' => '-', 'keys' => '(none)', 'location' => '{site}/status/edit?body=+&hidenav=&sharing=1&share_type=note&_t=json', 'main' => '-', 'other' => 'link,x-clacks-overhead', 'shell' => 'none', 'status' => '302', 'type' => 'text/html; charset=UTF-8']],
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
        'xhr /reply/edit/00000000000040008000000000000061 as admin' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'aac8d9ae008675b8', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Edit status update', 'type' => 'text/html;charset=UTF-8']],
        'xhr /reply/edit/00000000000040008000000000000061 as owner' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '07de3128998a71ee', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Edit status update', 'type' => 'text/html;charset=UTF-8']],
        'xhr /reply/edit/00000000000040008000000000000061 as owner-signed' => [self::XHR_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'content_type,formFields,messages,object,posseLinks,services,tags,title,url', 'main' => 'body:9a6d7e64d520fb2d', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'xhr /share/ as {admin,member,owner,readonly}' => [self::SHARE_WHY, ['access-control-allow-origin' => '-', 'location' => '{site}/status/edit?body=+&hidenav=&sharing=1&share_type=note', 'main' => '-', 'shell' => 'json', 'status' => '302', 'title' => '-', 'type' => 'application/json']],
        'xhr /share/ as {member-signed,owner-signed}' => [self::SHARE_WHY, ['access-control-allow-origin' => '-', 'keys' => 'location', 'main' => 'body:75a8eeabb54035c4', 'other' => 'last-modified,link,x-clacks-overhead']],
        'xhr /status/edit/00000000000040008000000000000041 as admin' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'ba66d86e979e0cd6', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Edit status update', 'type' => 'text/html;charset=UTF-8']],
        'xhr /status/edit/00000000000040008000000000000041 as owner' => [self::XHR_WHY . '; ' . self::PAGE_NAME_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '061f842a15363b12', 'other' => 'link,x-clacks-overhead', 'shell' => 'idno_pages_entity_edit', 'title' => 'Edit status update', 'type' => 'text/html;charset=UTF-8']],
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
        '{delete,put} {/reply/delete/00000000000040008000000000000061,/reply/edit/,/reply/edit/00000000000040008000000000000061,/status/delete/00000000000040008000000000000041,/status/delete/0000000000004000800000000000006a,/status/edit/,/status/edit/00000000000040008000000000000041,/status/edit/0000000000004000800000000000006a} as visitor@private' => [self::METHOD_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.']],
        '{delete,put} {/reply/delete/00000000000040008000000000000061,/reply/edit/,/reply/edit/00000000000040008000000000000061,/status/delete/00000000000040008000000000000041,/status/delete/0000000000004000800000000000006a,/status/edit/,/status/edit/00000000000040008000000000000041,/status/edit/0000000000004000800000000000006a} as {admin,member,owner,readonly,visitor}' => [self::METHOD_WHY, ['main' => 'db2831805e5de5f5', 'shell' => 'idno_pages_homepage', 'status' => '404', 'title' => 'This page can\'t be found.', 'vary' => '-']],
        '{delete,put} {/reply/delete/00000000000040008000000000000061,/reply/edit/,/reply/edit/00000000000040008000000000000061,/status/delete/00000000000040008000000000000041,/status/delete/0000000000004000800000000000006a,/status/edit/,/status/edit/00000000000040008000000000000041,/status/edit/0000000000004000800000000000006a} as {member-signed,owner-signed}' => [self::METHOD_WHY, ['keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        '{get,host,json} /share/ as {member-signed,owner-signed}' => [self::SHARE_WHY, ['access-control-allow-origin' => '-', 'keys' => '(none)', 'main' => 'body:75a8eeabb54035c4', 'other' => 'link,x-clacks-overhead', 'shell' => 'none', 'type' => 'text/html; charset=UTF-8']],
        '{get,json} /status/edit/0000000000004000800000000000006a as {member-signed,owner-signed}' => [self::OTHER_TYPE_WHY, ['keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'status' => '404']],
        '{get,json} {/reply/delete/00000000000040008000000000000061,/status/delete/00000000000040008000000000000041,/status/delete/0000000000004000800000000000006a} as {member-signed,owner-signed}' => [self::DELETE_GET_WHY, ['keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        '{get,json} {/reply/edit/,/status/edit/} as member-signed' => [self::NEW_TITLE_WHY, ['main' => 'body:fa17ccd53aaa7a55']],
        '{get,json} {/reply/edit/,/status/edit/} as owner-signed' => [self::NEW_TITLE_WHY, ['main' => 'body:a856f33c820d3677']],
        '{get,json} {/reply/edit/00000000000040008000000000000061,/status/edit/00000000000040008000000000000041} as member-signed' => [self::NOT_EDITOR_WHY, ['keys' => 'messages,title', 'main' => 'body:113889ea007d8ed5', 'status' => '403']],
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
