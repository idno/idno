<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\AnswerMatrix;
use Tests\Support\PrivateSiteTestCase;
use Tests\Support\RecordedAnswers;

/**
 * What every `/account` and `/admin` address (and the user search) answers to every kind of caller, in every form: one line a cell in
 * `fixtures/settings-pages-matrix.txt`, generated from the legacy route table's keys (`Tests/Kernel/fixtures/core-routes.php`) and recorded from the
 * pages as they were. It is the one place the rules every one of these pages shares are held: who is let in, the status, the type, where a refusal
 * goes, the shell, the caching lines, and what the page says (as a hash: what a page DOES is held by the recordings and goldens of its area, and what
 * the administrator sees by the golden pages).
 *
 * Callers: `visitor`, `member` and `admin` (by session), `member-signed` and `admin-signed` (an API signature and no cookie). Forms: `get`, `json`
 * (`?_t=json`), `jsonp`, `xhr` (a GET with `X-Requested-With`), `post` and `put` (no form token, empty body), and `host` (a GET with a malformed `Host`,
 * visitor only). Two sites share one database: an open one, and the same site served as a private one (`walled_garden`, a visitor of which is refused at
 * the door), whose cells are written `<caller>@private` and are fewer (a visitor in every form, and `get` for the others, and a `post` for a member
 * and a signed member: a refusal at the door is the same for every form).
 *
 * What a line holds: `status`; `type`; `location` (the redirect, its query kept, the site's address and a `fwd` address decoded); `shell` (the first
 * class of `<body>`, or `json`, `jsonp`, `none`); `title` (the `<title>` text: on these pages it names the shell, `The Matrix Site — Admin`, not the
 * page, so it is no more than a check of the shell, and the page is held by `main`); `main`; for a JSON answer `keys` (its top-level keys, sorted, in
 * clear); and the caching, `Vary`, `X-Robots-Tag`, `X-Content-Type-Options`, `Referrer-Policy` and CORS headers, and the sorted names of the other
 * headers. `main` is the first 16 hex digits of the SHA-256 of the page's `<main>`, or of the whole normalised body when the answer has no `<main>`
 * (`body:<hex>`: every JSON answer, the user search, a feed's refusal), `golden` for the administrator's `get` of a page a golden page holds, `env` for
 * the cells of ENVIRONMENT, and `-` for an empty body. Before the hash the site's address, ids and form tokens are normalised (`PageNormaliser`), the
 * two seeded API keys are masked (each by its own marker, so a page that shows one member the other's key fails), the time zone `<select>` is reduced
 * to the zone it has selected (its labels move with the date and its list with the PHP build), and the page of an exception is reduced to its message
 * (it holds the server's paths and a trace). MASKS names, for a page whose answer shows the server or the release, the fragments that vary, which are
 * replaced before the hash, so the rest of the page is still compared.
 *
 * Globs (CHANGED, ENVIRONMENT, MASKS) are matched against a cell's key, `<form> <path> as <caller>`: `*` matches within one segment (it does not cross a
 * `/`), `**` matches anything, `?` one character but a `/`, and `{a,b}` either text (no nesting), so one entry names the routes and callers of a change (each alternative must match a cell, or the entry fails the test: a misspelt one is never silently dead). So `put **` is every PUT, `* /admin/about/ as admin` is every form of that cell and
 * `get /admin/* as admin` matches no page (the path has a `/` after its name). An entry that matches no cell fails the test, and so does a GOLDEN path
 * that is no route.
 *
 * A CHANGED entry (a cell that answers differently ON PURPOSE) lists the fields that hold now, with the reason (`(none)` for a field the answer has not): it replaces ONLY those fields; every
 * other field of the cell is still compared with the recording.
 *
 * No cell writes: a POST or PUT is refused for want of a form token, or by the account pages' refusal of an API request, or by the administrator's gate,
 * and the shared site's fingerprint, compared after the test, says nothing changed. The two pages whose first load writes the time of a sweep
 * (`/admin/export/`, `/admin/import/`) are loaded once when the site is seeded.
 *
 * The environment rule: a line must not depend on the PHP version, the database, the machine, the release or the date. So every header, the status, type,
 * location, shell and title are compared always; what a page shows of the server is masked where the varying part can be named exactly, and left out
 * (`env`) where it cannot, with what varies written in ENVIRONMENT. An `env` cell still compares everything else.
 *
 * A capture writes the fixture and fails naming it (`IDNO_TEST_CAPTURE_GOLDENS=verify` runs the whole matrix twice and writes only when both agree).
 * It also empties and fills a directory of the temporary directory (never committed) with the normalised `<main>` or body of each cell and `defects.txt`,
 * so that a later difference in a hash can be diffed against a capture made before the change. The defect scan, which reports and asserts nothing, lists
 * a status above 501, a PHP message, a stack trace, a filesystem path, a password hash, a 64-digit hex run and an address outside the two seeded in a body,
 * looked for BEFORE the body is normalised.
 */
final class SettingsPagesMatrixTest extends PrivateSiteTestCase
{
    use RecordedAnswers;
    use AnswerMatrix;

    protected const SHARED_SITE = true;

    private const ADA_KEY = 'ada-api-key-for-the-matrix';

    private const BOB_KEY = 'bob-api-key-for-the-matrix';

    private const PASSWORD = 'matrix-passphrase-7';

    private const METHOD_WHY = 'a method the page does not declare is the legacy router\'s 404 page, as for every page that moved to a controller (the legacy page answered the form token\'s refusal, or its own 501 or 403)';

    private const HOST_WHY = 'a request with a malformed Host is served by the legacy router, which has no page for the address now: its 404 page (the legacy page drew the answer for the request)';

    private const KEY_WHY = 'a script\'s request for the API key carries the page\'s form token, and without a valid one it is the site\'s 403 page, the rule of every site page (the legacy page forwarded, which a script\'s request cannot follow, so it answered an empty 200); the answer with the key is held by the tools recordings, not the matrix';

    private const FOLLOW_WHY = 'the follow bookmarklet\'s page with no address to fetch is a message on the following settings page at status 400 (the legacy page threw an exception: the 500 page, reported as a failure and mailed to the administrator)';

    private const XHR_WHY = 'an XHR GET gets the headers of the same request that is not XHR (the legacy router sent its own: a second Cache-Control line, a time of the request as Last-Modified)';

    private const GENERATE_WHY = 'the address the full archive is started from asks for an administrator for every method, like every administration page (a GET of it was a redirect to the export page for anyone, a signed request included)';

    private const RESERVED_WHY = 'the page JSON prints the number of kept-back usernames, which is now their number and not the number of every entity of the site';

    private const API_KEY_LABEL_WHY = 'the label of the API key is one translatable string with its colon (`Your API key:`), with no space after the colon';

    private const MEMBER_ID_WHY = 'the action links name the member by record id, which the form posts as `user` (it was the public id)';

    private const LINK_WHY = 'each action link submits its form with `document.getElementById(...)` and submits it when it is there (the legacy template called jQuery, which the look does not load, so the link did nothing)';

    private const SEARCH_JSON_WHY = 'the search is JSON sent as `application/json` with `nosniff` (it was the same text sent as `text/html`, or, for a request that names a type, the type of the shell); ' . self::LINK_WHY;

    private const SEARCH_JSONP_WHY = 'a JSONP request for a settings page is answered as the HTML settings shell, never as a script (the legacy page drew its refusal as JSONP: a script any site could load); the user search is a settings page for that';

    private const SEARCH_DOOR_WHY = 'a visitor refused at the door of a private site is answered in the page\'s own type, JSON (the legacy page was not asked yet, so the refusal was the HTML page)';

    private const PLUGIN_LIST_WHY = 'the plugins page lists the bundled Moderation, Portfolios and Video plugins, which are switched off here, and lists the Atmosphere plugin (once called StandardSiteSync) by its new name';

    private const LANGUAGE_WHY = 'the site settings form has the site language field, with the sentences under it';

    private const TEST_MAIL_WHY = 'the test mail is a POST only: any other method is the legacy router\'s 404 page (the legacy page had no handler for it, and answered its 501 page, or a private site\'s 403 to a visitor)';

    private const DIAGNOSTICS_WHY = 'a refusal of a site page carries the session\'s caching lines (the legacy page set its no-cache lines before its gatekeeper); the administrator\'s answers keep the page\'s own no-cache lines, less the obsolete `post-check=0, pre-check=0` line';

    /**
     * Cells that answer differently ON PURPOSE, by glob of the cell's key (see the class's comment) with the reason and the fields of the line that
     * hold now (`field => value`). Only those fields are replaced: every other field is compared with the recording.
     *
     * @var array<string, array{0: string, 1: array<string, string>}>
     */
    public const CHANGED = [
        'post /search/users/ as {admin,member,member@private,visitor}' => [self::METHOD_WHY, ['status' => '404', 'type' => 'text/html;charset=UTF-8', 'location' => '-', 'shell' => 'idno_pages_homepage', 'title' => "This page can't be found.", 'main' => 'f623130b746c3ddb', 'token' => 'none', 'vary' => '-', 'access-control-allow-origin' => '*']],
        'post /search/users/ as {admin-signed,member-signed,member-signed@private}' => [self::METHOD_WHY, ['status' => '404', 'main' => 'body:4555ee6c0175c396', 'keys' => 'messages,title', 'vary' => '-']],
        '{post,put,host} /search/users/ as visitor@private' => [self::METHOD_WHY, ['status' => '404', 'shell' => 'idno_pages_homepage', 'title' => "This page can't be found.", 'main' => 'f623130b746c3ddb']],
        'put /search/users/ as {admin,member,visitor}' => [self::METHOD_WHY, ['status' => '404', 'shell' => 'idno_pages_homepage', 'title' => "This page can't be found.", 'main' => 'f623130b746c3ddb', 'vary' => '-']],
        'put /search/users/ as {admin-signed,member-signed}' => [self::METHOD_WHY, ['status' => '404', 'main' => 'body:4555ee6c0175c396', 'keys' => 'messages,title', 'vary' => '-']],
        'host /search/users/ as visitor' => [self::HOST_WHY, ['status' => '404', 'type' => 'text/html;charset=UTF-8', 'shell' => 'idno_pages_homepage', 'title' => "This page can't be found.", 'main' => 'f623130b746c3ddb', 'keys' => '(none)', 'vary' => '-', 'other' => 'link,x-clacks-overhead']],
        'xhr /search/users/ as {member,member-signed,admin-signed,visitor}' => [self::XHR_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'xhr /search/users/ as admin' => [self::XHR_WHY . '; ' . self::LINK_WHY . '; ' . self::MEMBER_ID_WHY, ['main' => 'body:33abd6a6c3bf269b', 'cache-control' => 'no-store, no-cache, must-revalidate', 'x-content-type-options' => 'nosniff', 'other' => 'link,x-clacks-overhead']],
        'jsonp /account/settings/tools/ as {admin,member}' => [self::LINK_WHY . '; ' . self::API_KEY_LABEL_WHY, ['main' => 'c9547a96ff6b1f31']],
        'jsonp /admin/themes/ as admin' => [self::LINK_WHY, ['main' => '9aebca4d59a43916']],
        'json /admin/legacytables/ as admin' => ['the legacy tables page also lists the references an upgrade could not match (`unresolved`, and their count, `unresolved_count`)', ['main' => 'body:f9ddf7ed4f4381d0', 'keys' => 'available,deletable,messages,offset,page_size,reappeared,reject_count,rejects,restored,restored_message,tables,title,unresolved,unresolved_count']],
        'xhr /admin/plugins/ as admin' => [self::XHR_WHY . '; ' . self::PLUGIN_LIST_WHY, ['main' => '15c53108649e944f', 'cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'link,x-clacks-overhead']],
        'jsonp /admin/plugins/ as admin' => [self::PLUGIN_LIST_WHY, ['main' => '288b31aadaeeba63']],
        'get /admin/plugins/ as admin@private' => [self::PLUGIN_LIST_WHY, ['main' => '15c53108649e944f']],
        'json /admin/plugins/ as admin' => ['the plugins page also lists the plugins the site left out because they could not be loaded, with the reason (`plugins_broken`, empty here), and the plugins on the stored list (`plugins_on_list`), so that one that broke can still be switched off; the page also prints each loaded plugin\'s `Main` public properties, and StaticPages\' `Main` lost an unused public property; the bundled Moderation, Portfolios and Video plugins are listed', ['main' => 'body:746f14bb17049f05', 'keys' => 'messages,plugin,plugins_always_on,plugins_barred,plugins_broken,plugins_loaded,plugins_on_list,plugins_stored,plugins_visible,title']],
        'xhr /search/users/ as visitor@private' => [self::SEARCH_DOOR_WHY, ['type' => 'application/json', 'shell' => 'json', 'title' => '-', 'main' => 'body:5023c0104074710c', 'keys' => 'messages,title', 'cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'jsonp /search/users/ as visitor' => [self::SEARCH_JSONP_WHY, ['type' => 'text/html; charset=utf-8', 'shell' => 'account-template', 'title' => 'The Matrix Site — Account', 'main' => 'c51b95d4a1f6f455', 'keys' => '(none)', 'x-content-type-options' => 'nosniff', 'access-control-allow-origin' => '-', 'other' => 'link,x-clacks-overhead']],
        'jsonp /search/users/ as member' => [self::SEARCH_JSONP_WHY, ['type' => 'text/html; charset=utf-8', 'shell' => 'account-template', 'title' => 'The Matrix Site — Account', 'main' => '9104338a0b74a2db', 'keys' => '(none)', 'x-content-type-options' => 'nosniff', 'access-control-allow-origin' => '-', 'other' => 'link,x-clacks-overhead']],
        'jsonp /search/users/ as {admin-signed,member-signed}' => [self::SEARCH_JSONP_WHY, ['type' => 'text/html; charset=utf-8', 'shell' => 'account-template', 'title' => 'The Matrix Site — Account', 'main' => 'd2005287e3bd9b3b', 'keys' => '(none)', 'x-content-type-options' => 'nosniff', 'access-control-allow-origin' => '-', 'other' => 'link,x-clacks-overhead']],
        'jsonp /search/users/ as visitor@private' => [self::SEARCH_JSONP_WHY, ['type' => 'text/html; charset=utf-8', 'shell' => 'account-template', 'title' => 'The Matrix Site — Account', 'main' => '90577eb890da0a41', 'x-content-type-options' => 'nosniff', 'access-control-allow-origin' => '-', 'other' => 'link,x-clacks-overhead']],
        '{get,json,jsonp} /search/users/ as admin' => [self::SEARCH_JSON_WHY, ['type' => 'application/json', 'shell' => 'json', 'main' => 'body:f56ff2718dd0b2cd', 'keys' => 'count,rendered', 'x-content-type-options' => 'nosniff']],
        'get /search/users/ as admin@private' => [self::SEARCH_JSON_WHY, ['type' => 'application/json', 'shell' => 'json', 'main' => 'body:f56ff2718dd0b2cd', 'keys' => 'count,rendered', 'x-content-type-options' => 'nosniff']],
        'get /search/users/ as visitor@private' => [self::SEARCH_DOOR_WHY, ['type' => 'application/json', 'shell' => 'json', 'title' => '-', 'main' => 'body:5023c0104074710c', 'keys' => 'messages,title', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'post /admin/{about,diagnostics,statistics,welcome}/ as {admin,member,member@private,visitor}' => [self::METHOD_WHY, ['status' => '404', 'type' => 'text/html;charset=UTF-8', 'location' => '-', 'shell' => 'admin-template', 'title' => 'The Matrix Site — Admin', 'main' => '855e8484ba9b350c', 'token' => 'none', 'vary' => '-', 'access-control-allow-origin' => '*']],
        'post /admin/{about,diagnostics,statistics,welcome}/ as {admin-signed,member-signed,member-signed@private}' => [self::METHOD_WHY, ['status' => '404', 'main' => 'body:4555ee6c0175c396', 'keys' => 'messages,title', 'vary' => '-']],
        'post /admin/{about,diagnostics,statistics,welcome}/ as visitor@private' => [self::METHOD_WHY, ['status' => '404', 'main' => '855e8484ba9b350c']],
        'put /admin/{about,diagnostics,email,emailtest,legacytables,plugins,statistics,themes,users,welcome}/ as {admin,member,visitor}' => [self::METHOD_WHY, ['status' => '404', 'main' => '855e8484ba9b350c', 'vary' => '-']],
        'put /admin/{about,diagnostics,email,emailtest,legacytables,plugins,statistics,themes,users,welcome}/ as {admin-signed,member-signed}' => [self::METHOD_WHY, ['status' => '404', 'main' => 'body:4555ee6c0175c396', 'keys' => 'messages,title', 'vary' => '-']],
        'put /admin/{about,diagnostics,email,emailtest,legacytables,plugins,statistics,themes,users,welcome}/ as visitor@private' => [self::METHOD_WHY, ['status' => '404', 'main' => '855e8484ba9b350c']],
        'host /admin/{about,email,legacytables,plugins,statistics,themes,users,welcome}/ as visitor' => [self::HOST_WHY, ['status' => '404', 'main' => '855e8484ba9b350c', 'vary' => '-']],
        'host /admin/{about,diagnostics,email,emailtest,legacytables,plugins,statistics,themes,users,welcome}/ as visitor@private' => [self::HOST_WHY, ['status' => '404', 'main' => '855e8484ba9b350c']],
        'host /admin/diagnostics/ as visitor' => [self::HOST_WHY, ['status' => '404', 'main' => '855e8484ba9b350c', 'cache-control' => 'no-store, no-cache, must-revalidate', 'vary' => '-']],
        'xhr /admin/{about,diagnostics,email,legacytables,plugins,statistics,themes,users,welcome}/ as {member,visitor,visitor@private}' => [self::XHR_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'link,x-clacks-overhead']],
        'xhr /admin/{about,email,legacytables,themes,users,welcome}/ as admin' => [self::XHR_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'link,x-clacks-overhead']],
        'xhr /admin/statistics/ as admin' => [self::XHR_WHY . ', and the JSON the page builds is sent with nosniff', ['cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'link,x-clacks-overhead', 'x-content-type-options' => 'nosniff']],
        'xhr /admin/{about,diagnostics,email,legacytables,plugins,statistics,themes,users,welcome}/ as {admin-signed,member-signed}' => [self::XHR_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'xhr /admin/diagnostics/ as admin' => [self::XHR_WHY . ', the report is plain text, and what the page builds itself is sent with nosniff', ['type' => 'text/plain; charset=utf-8', 'shell' => 'none', 'cache-control' => 'no-store, no-cache, must-revalidate, max-age=0', 'x-content-type-options' => 'nosniff', 'other' => 'link,x-clacks-overhead']],
        'put /admin/ as {admin,member,visitor}' => [self::METHOD_WHY, ['status' => '404', 'main' => '855e8484ba9b350c', 'vary' => '-']],
        'put /admin/ as {admin-signed,member-signed}' => [self::METHOD_WHY, ['status' => '404', 'main' => 'body:4555ee6c0175c396', 'keys' => 'messages,title', 'vary' => '-']],
        'put /admin/ as visitor@private' => [self::METHOD_WHY, ['status' => '404', 'main' => '855e8484ba9b350c']],
        'host /admin/ as visitor' => [self::HOST_WHY, ['status' => '404', 'main' => '855e8484ba9b350c', 'vary' => '-']],
        'host /admin/ as visitor@private' => [self::HOST_WHY, ['status' => '404', 'main' => '855e8484ba9b350c']],
        'xhr /admin/ as {member,visitor,visitor@private}' => [self::XHR_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'link,x-clacks-overhead']],
        'xhr /admin/ as admin' => [self::XHR_WHY . '; ' . self::LANGUAGE_WHY, ['main' => '15346ef6fde776c8', 'cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'link,x-clacks-overhead']],
        'get /admin/ as admin@private' => [self::LANGUAGE_WHY, ['main' => '5534ba968b2ceec1']],
        'xhr /admin/ as {admin-signed,member-signed}' => [self::XHR_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'get /admin/emailtest/ as {admin-signed,admin-signed@private,member-signed,member-signed@private}' => [self::TEST_MAIL_WHY, ['access-control-allow-origin' => '*', 'keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead', 'shell' => 'json', 'status' => '404', 'type' => 'application/json', 'vary' => '-']],
        'get /admin/emailtest/ as {admin,admin@private,member,member@private,visitor}' => [self::TEST_MAIL_WHY, ['access-control-allow-origin' => '*', 'main' => '855e8484ba9b350c', 'shell' => 'admin-template', 'status' => '404', 'title' => 'The Matrix Site — Admin', 'type' => 'text/html;charset=UTF-8', 'vary' => '-']],
        'get /admin/emailtest/ as visitor@private' => [self::TEST_MAIL_WHY, ['main' => '855e8484ba9b350c', 'status' => '404']],
        'host /admin/emailtest/ as visitor' => [self::TEST_MAIL_WHY, ['access-control-allow-origin' => '*', 'main' => '855e8484ba9b350c', 'shell' => 'admin-template', 'status' => '404', 'title' => 'The Matrix Site — Admin', 'type' => 'text/html;charset=UTF-8', 'vary' => '-']],
        'json /admin/emailtest/ as {admin-signed,member-signed}' => [self::TEST_MAIL_WHY, ['access-control-allow-origin' => '*', 'keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead', 'shell' => 'json', 'status' => '404', 'type' => 'application/json', 'vary' => '-']],
        'json /admin/emailtest/ as {admin,member,visitor}' => [self::TEST_MAIL_WHY, ['access-control-allow-origin' => '*', 'keys' => 'messages,title', 'main' => 'body:7fc6b7346d76d1c6', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead', 'shell' => 'json', 'status' => '404', 'type' => 'application/json', 'vary' => '-']],
        'json /admin/emailtest/ as visitor@private' => [self::TEST_MAIL_WHY, ['main' => 'body:7fc6b7346d76d1c6', 'status' => '404']],
        'jsonp /admin/emailtest/ as {admin,member,visitor}' => [self::TEST_MAIL_WHY, ['main' => '855e8484ba9b350c', 'shell' => 'admin-template', 'status' => '404', 'title' => 'The Matrix Site — Admin', 'type' => 'text/html; charset=utf-8', 'vary' => '-', 'x-content-type-options' => 'nosniff']],
        'jsonp /admin/emailtest/ as visitor@private' => [self::TEST_MAIL_WHY, ['main' => '855e8484ba9b350c', 'status' => '404']],
        'jsonp /admin/emailtest/ as {admin-signed,member-signed}' => [self::TEST_MAIL_WHY, ['main' => '9ef6a3f0f3d580e4', 'shell' => 'admin-template', 'status' => '404', 'title' => 'The Matrix Site — Admin', 'type' => 'text/html; charset=utf-8', 'vary' => '-', 'x-content-type-options' => 'nosniff']],
        'xhr /admin/emailtest/ as {admin-signed,member-signed}' => [self::TEST_MAIL_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead', 'status' => '404', 'vary' => '-']],
        'xhr /admin/emailtest/ as {admin,member,visitor}' => [self::TEST_MAIL_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '855e8484ba9b350c', 'other' => 'link,x-clacks-overhead', 'shell' => 'admin-template', 'status' => '404', 'title' => 'The Matrix Site — Admin', 'type' => 'text/html;charset=UTF-8', 'vary' => '-']],
        'xhr /admin/emailtest/ as visitor@private' => [self::TEST_MAIL_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '855e8484ba9b350c', 'other' => 'link,x-clacks-overhead', 'status' => '404']],
        'get /admin/diagnostics/ as {admin-signed,admin-signed@private,member,member-signed,member-signed@private,member@private,visitor}' => [self::DIAGNOSTICS_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate']],
        'get /admin/diagnostics/ as {admin,admin@private}' => [self::DIAGNOSTICS_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate, max-age=0']],
        'json /admin/diagnostics/ as {admin-signed,member,member-signed,visitor}' => [self::DIAGNOSTICS_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate']],
        'json /admin/diagnostics/ as admin' => [self::DIAGNOSTICS_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate, max-age=0']],
        'jsonp /admin/diagnostics/ as {admin-signed,member,member-signed,visitor}' => [self::DIAGNOSTICS_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate']],
        'jsonp /admin/diagnostics/ as admin' => [self::DIAGNOSTICS_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate, max-age=0']],
        'xhr /admin/export/ as {admin,member,visitor,visitor@private}' => [self::XHR_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'link,x-clacks-overhead']],
        'xhr /admin/export/generate/ as visitor@private' => [self::XHR_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'link,x-clacks-overhead']],
        'post /admin/export/ as {admin,member,member@private,visitor}' => [self::METHOD_WHY, ['access-control-allow-origin' => '*', 'location' => '-', 'main' => '855e8484ba9b350c', 'shell' => 'admin-template', 'status' => '404', 'title' => 'The Matrix Site — Admin', 'token' => 'none', 'type' => 'text/html;charset=UTF-8', 'vary' => '-']],
        'put /admin/{export,export/generate,export/rss,export/wxr}/ as {admin,member,visitor}' => [self::METHOD_WHY, ['main' => '855e8484ba9b350c', 'status' => '404', 'vary' => '-']],
        'xhr /admin/export/ as {admin-signed,member-signed}' => [self::XHR_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'post /admin/export/ as {admin-signed,member-signed,member-signed@private}' => [self::METHOD_WHY, ['keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        'put /admin/{export,export/generate,export/rss,export/wxr}/ as {admin-signed,member-signed}' => [self::METHOD_WHY, ['keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        'host /admin/export/ as visitor' => [self::HOST_WHY, ['main' => '855e8484ba9b350c', 'status' => '404', 'vary' => '-']],
        'get /admin/export/generate/ as visitor' => [self::GENERATE_WHY, ['access-control-allow-origin' => '*', 'location' => '-', 'main' => '7bd60d83c9a1b467', 'shell' => 'admin-template', 'status' => '403', 'title' => 'The Matrix Site — Admin', 'type' => 'text/html;charset=UTF-8']],
        'json /admin/export/generate/ as {member,visitor}' => [self::GENERATE_WHY, ['access-control-allow-origin' => '*', 'keys' => 'messages,title', 'location' => '-', 'main' => 'body:5023c0104074710c', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead', 'shell' => 'json', 'status' => '403', 'type' => 'application/json']],
        'jsonp /admin/export/generate/ as visitor' => [self::GENERATE_WHY, ['location' => '-', 'main' => '110aaf12536611ab', 'shell' => 'admin-template', 'status' => '403', 'title' => 'The Matrix Site — Admin', 'type' => 'text/html; charset=utf-8', 'x-content-type-options' => 'nosniff']],
        'xhr /admin/export/generate/ as visitor' => [self::GENERATE_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'location' => '-', 'main' => '7bd60d83c9a1b467', 'other' => 'link,x-clacks-overhead', 'shell' => 'admin-template', 'status' => '403', 'title' => 'The Matrix Site — Admin', 'type' => 'text/html;charset=UTF-8']],
        'get /admin/export/generate/ as {member,member@private}' => [self::GENERATE_WHY, ['access-control-allow-origin' => '*', 'location' => '-', 'main' => '6168fde9e31fa4ea', 'shell' => 'admin-template', 'status' => '403', 'title' => 'The Matrix Site — Admin', 'type' => 'text/html;charset=UTF-8']],
        'jsonp /admin/export/generate/ as member' => [self::GENERATE_WHY, ['location' => '-', 'main' => '6168fde9e31fa4ea', 'shell' => 'admin-template', 'status' => '403', 'title' => 'The Matrix Site — Admin', 'type' => 'text/html; charset=utf-8', 'x-content-type-options' => 'nosniff']],
        'xhr /admin/export/generate/ as member' => [self::GENERATE_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'location' => '-', 'main' => '6168fde9e31fa4ea', 'other' => 'link,x-clacks-overhead', 'shell' => 'admin-template', 'status' => '403', 'title' => 'The Matrix Site — Admin', 'type' => 'text/html;charset=UTF-8']],
        'xhr /admin/export/generate/ as admin' => [self::XHR_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'link,x-clacks-overhead', 'shell' => 'none', 'type' => 'text/html; charset=UTF-8']],
        'get /admin/export/generate/ as {admin-signed,admin-signed@private,member-signed,member-signed@private}' => [self::GENERATE_WHY, ['access-control-allow-origin' => '*', 'keys' => 'messages,title', 'main' => 'body:113889ea007d8ed5', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead', 'shell' => 'json', 'status' => '403', 'type' => 'application/json']],
        'json /admin/export/generate/ as {admin-signed,member-signed}' => [self::GENERATE_WHY, ['access-control-allow-origin' => '*', 'keys' => 'messages,title', 'main' => 'body:113889ea007d8ed5', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead', 'shell' => 'json', 'status' => '403', 'type' => 'application/json']],
        'jsonp /admin/export/generate/ as {admin-signed,member-signed}' => [self::GENERATE_WHY, ['main' => 'da61423517494982', 'shell' => 'admin-template', 'status' => '403', 'title' => 'The Matrix Site — Admin', 'type' => 'text/html; charset=utf-8', 'x-content-type-options' => 'nosniff']],
        'xhr /admin/export/generate/ as {admin-signed,member-signed}' => [self::GENERATE_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'messages,title', 'main' => 'body:113889ea007d8ed5', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead', 'status' => '403']],
        'host /admin/export/generate/ as visitor' => [self::HOST_WHY, ['access-control-allow-origin' => '*', 'location' => '-', 'main' => '855e8484ba9b350c', 'shell' => 'admin-template', 'status' => '404', 'title' => 'The Matrix Site — Admin', 'type' => 'text/html;charset=UTF-8', 'vary' => '-']],
        'get /admin/export/{rss,wxr}/ as {admin,admin@private,member,member@private,visitor}' => [self::METHOD_WHY, ['access-control-allow-origin' => '*', 'main' => '855e8484ba9b350c', 'shell' => 'admin-template', 'status' => '404', 'title' => 'The Matrix Site — Admin', 'type' => 'text/html;charset=UTF-8', 'vary' => '-']],
        'json /admin/export/{rss,wxr}/ as {admin,member,visitor}' => [self::METHOD_WHY, ['access-control-allow-origin' => '*', 'keys' => 'messages,title', 'main' => 'body:7fc6b7346d76d1c6', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead', 'shell' => 'json', 'status' => '404', 'type' => 'application/json', 'vary' => '-']],
        'jsonp /admin/export/{rss,wxr}/ as {admin,member,visitor}' => [self::METHOD_WHY, ['main' => '855e8484ba9b350c', 'shell' => 'admin-template', 'status' => '404', 'title' => 'The Matrix Site — Admin', 'type' => 'text/html; charset=utf-8', 'vary' => '-', 'x-content-type-options' => 'nosniff']],
        'xhr /admin/export/{rss,wxr}/ as {admin,member,visitor}' => [self::METHOD_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '855e8484ba9b350c', 'other' => 'link,x-clacks-overhead', 'shell' => 'admin-template', 'status' => '404', 'title' => 'The Matrix Site — Admin', 'type' => 'text/html;charset=UTF-8', 'vary' => '-']],
        'get /admin/export/{rss,wxr}/ as {admin-signed,admin-signed@private,member-signed,member-signed@private}' => [self::METHOD_WHY, ['access-control-allow-origin' => '*', 'keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead', 'shell' => 'json', 'status' => '404', 'type' => 'application/json', 'vary' => '-']],
        'json /admin/export/{rss,wxr}/ as {admin-signed,member-signed}' => [self::METHOD_WHY, ['access-control-allow-origin' => '*', 'keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead', 'shell' => 'json', 'status' => '404', 'type' => 'application/json', 'vary' => '-']],
        'jsonp /admin/export/{rss,wxr}/ as {admin-signed,member-signed}' => [self::METHOD_WHY, ['main' => '9ef6a3f0f3d580e4', 'shell' => 'admin-template', 'status' => '404', 'title' => 'The Matrix Site — Admin', 'type' => 'text/html; charset=utf-8', 'vary' => '-', 'x-content-type-options' => 'nosniff']],
        'xhr /admin/export/{rss,wxr}/ as {admin-signed,member-signed}' => [self::METHOD_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead', 'status' => '404', 'vary' => '-']],
        'host /admin/export/{rss,wxr}/ as visitor' => [self::HOST_WHY, ['access-control-allow-origin' => '*', 'main' => '855e8484ba9b350c', 'shell' => 'admin-template', 'status' => '404', 'title' => 'The Matrix Site — Admin', 'type' => 'text/html;charset=UTF-8', 'vary' => '-']],
        'json /admin/users/ as admin' => [self::RESERVED_WHY, ['main' => 'body:5e2f705dc65b0a2e']],
        'post /admin/export/ as visitor@private' => [self::METHOD_WHY, ['main' => '855e8484ba9b350c', 'status' => '404']],
        'put /admin/{export,export/generate,export/rss,export/wxr}/ as visitor@private' => [self::METHOD_WHY, ['main' => '855e8484ba9b350c', 'status' => '404']],
        'host /admin/{export,export/generate,export/rss,export/wxr}/ as visitor@private' => [self::HOST_WHY, ['main' => '855e8484ba9b350c', 'status' => '404']],
        'get /admin/export/{rss,wxr}/ as visitor@private' => [self::METHOD_WHY, ['main' => '855e8484ba9b350c', 'status' => '404']],
        'json /admin/export/{rss,wxr}/ as visitor@private' => [self::METHOD_WHY, ['main' => 'body:7fc6b7346d76d1c6', 'status' => '404']],
        'jsonp /admin/export/{rss,wxr}/ as visitor@private' => [self::METHOD_WHY, ['main' => '855e8484ba9b350c', 'status' => '404']],
        'xhr /admin/export/{rss,wxr}/ as visitor@private' => [self::METHOD_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '855e8484ba9b350c', 'other' => 'link,x-clacks-overhead', 'status' => '404']],
        'xhr /admin/import/ as {admin,member,visitor,visitor@private}' => [self::XHR_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'link,x-clacks-overhead']],
        'xhr /admin/import/ as {admin-signed,member-signed}' => [self::XHR_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'put /admin/import/ as {admin,member,visitor}' => [self::METHOD_WHY, ['main' => '855e8484ba9b350c', 'status' => '404', 'vary' => '-']],
        'put /admin/import/ as {admin-signed,member-signed}' => [self::METHOD_WHY, ['keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        'host /admin/import/ as visitor' => [self::HOST_WHY, ['main' => '855e8484ba9b350c', 'status' => '404', 'vary' => '-']],
        'put /admin/import/ as visitor@private' => [self::METHOD_WHY, ['main' => '855e8484ba9b350c', 'status' => '404']],
        'host /admin/import/ as visitor@private' => [self::HOST_WHY, ['main' => '855e8484ba9b350c', 'status' => '404']],
        'xhr /account/settings/ as {admin,member,visitor,visitor@private}' => [self::XHR_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'link,x-clacks-overhead']],
        'xhr /account/settings/ as {admin-signed,member-signed}' => [self::XHR_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'put /account/settings/ as {admin,member,visitor}' => [self::METHOD_WHY, ['main' => '46d4a9360e9c7b70', 'status' => '404', 'vary' => '-']],
        'put /account/settings/ as {admin-signed,member-signed}' => [self::METHOD_WHY, ['keys' => 'messages,title', 'main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        'put /account/settings/ as visitor@private' => [self::METHOD_WHY, ['main' => '46d4a9360e9c7b70', 'status' => '404']],
        'host /account/settings/ as visitor' => [self::HOST_WHY, ['main' => '46d4a9360e9c7b70', 'status' => '404', 'vary' => '-']],
        'host /account/settings/ as visitor@private' => [self::HOST_WHY, ['main' => '46d4a9360e9c7b70', 'status' => '404']],
        'xhr /account/settings/{tools,following}/ as {visitor,visitor@private}' => [self::XHR_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'link,x-clacks-overhead']],
        'xhr /account/settings/following/ as {admin,member}' => [self::XHR_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'link,x-clacks-overhead']],
        'xhr /account/settings/{tools,following}/ as {admin-signed,member-signed}' => [self::XHR_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'xhr /account/settings/tools/ as {admin,member}' => [self::KEY_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '9104338a0b74a2db', 'other' => 'link,x-clacks-overhead', 'shell' => 'account-template', 'status' => '403', 'title' => 'The Matrix Site — Account', 'type' => 'text/html;charset=UTF-8']],
        'post /account/settings/following/ as {admin,member,member@private,visitor}' => [self::METHOD_WHY, ['access-control-allow-origin' => '*', 'location' => '-', 'main' => '46d4a9360e9c7b70', 'shell' => 'account-template', 'status' => '404', 'title' => 'The Matrix Site — Account', 'token' => 'none', 'type' => 'text/html;charset=UTF-8', 'vary' => '-']],
        'post /account/settings/following/ as {admin-signed,member-signed,member-signed@private}' => [self::METHOD_WHY, ['main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        'put /account/settings/{tools,following}/ as {admin,member,visitor}' => [self::METHOD_WHY, ['main' => '46d4a9360e9c7b70', 'status' => '404', 'vary' => '-']],
        'put /account/settings/{tools,following}/ as {admin-signed,member-signed}' => [self::METHOD_WHY, ['main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        'host /account/settings/{tools,following}/ as visitor' => [self::HOST_WHY, ['main' => '46d4a9360e9c7b70', 'status' => '404', 'vary' => '-']],
        'post /account/settings/following/ as visitor@private' => [self::METHOD_WHY, ['main' => '46d4a9360e9c7b70', 'status' => '404']],
        'put /account/settings/{tools,following}/ as visitor@private' => [self::METHOD_WHY, ['main' => '46d4a9360e9c7b70', 'status' => '404']],
        'host /account/settings/{tools,following}/ as visitor@private' => [self::HOST_WHY, ['main' => '46d4a9360e9c7b70', 'status' => '404']],
        'xhr /account/settings/following/bookmarklet/ as {visitor,visitor@private}' => [self::XHR_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'link,x-clacks-overhead']],
        'xhr /account/settings/following/bookmarklet/ as {admin-signed,member-signed}' => [self::XHR_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'get /account/settings/following/bookmarklet/ as {admin,member}' => [self::FOLLOW_WHY, ['status' => '400', 'main' => 'c900ecfcf79517e0']],
        'xhr /account/settings/following/bookmarklet/ as {admin,member}' => [self::FOLLOW_WHY . '; ' . self::XHR_WHY, ['status' => '400', 'main' => 'c900ecfcf79517e0', 'cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'link,x-clacks-overhead']],
        'get /account/settings/following/bookmarklet/ as {admin@private,member@private}' => [self::FOLLOW_WHY, ['status' => '400', 'main' => 'c900ecfcf79517e0']],
        'jsonp /account/settings/following/bookmarklet/ as {admin,member}' => [self::FOLLOW_WHY, ['status' => '400', 'main' => '4a40aed01607a5da']],
        'json /account/settings/following/bookmarklet/ as {admin,member}' => [self::FOLLOW_WHY, ['status' => '400', 'keys' => 'messages,title', 'main' => 'body:ac2211efa7eee9c0', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'put /account/settings/following/bookmarklet/ as {admin,member,visitor}' => [self::METHOD_WHY, ['main' => '46d4a9360e9c7b70', 'status' => '404', 'vary' => '-']],
        'put /account/settings/following/bookmarklet/ as {admin-signed,member-signed}' => [self::METHOD_WHY, ['main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        'put /account/settings/following/bookmarklet/ as visitor@private' => [self::METHOD_WHY, ['main' => '46d4a9360e9c7b70', 'status' => '404']],
        'host /account/settings/following/bookmarklet/ as visitor' => [self::HOST_WHY, ['main' => '46d4a9360e9c7b70', 'status' => '404', 'vary' => '-']],
        'host /account/settings/following/bookmarklet/ as visitor@private' => [self::HOST_WHY, ['main' => '46d4a9360e9c7b70', 'status' => '404']],
        'xhr /account/export/ as {admin,member,visitor,visitor@private}' => [self::XHR_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'link,x-clacks-overhead']],
        'post /account/export/ as {admin,member,member@private,visitor}' => [self::METHOD_WHY, ['access-control-allow-origin' => '*', 'location' => '-', 'main' => '46d4a9360e9c7b70', 'shell' => 'account-template', 'status' => '404', 'title' => 'The Matrix Site — Account', 'token' => 'none', 'type' => 'text/html;charset=UTF-8', 'vary' => '-']],
        'put /account/{export,export/rss,export/wxr}/ as {admin,member,visitor}' => [self::METHOD_WHY, ['main' => '46d4a9360e9c7b70', 'status' => '404', 'vary' => '-']],
        'xhr /account/export/ as {admin-signed,member-signed}' => [self::XHR_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead']],
        'post /account/export/ as {admin-signed,member-signed,member-signed@private}' => [self::METHOD_WHY, ['main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        'put /account/{export,export/rss,export/wxr}/ as {admin-signed,member-signed}' => [self::METHOD_WHY, ['main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        'host /account/export/ as visitor' => [self::HOST_WHY, ['main' => '46d4a9360e9c7b70', 'status' => '404', 'vary' => '-']],
        'get /account/export/{rss,wxr}/ as {admin,admin@private,member,member@private,visitor}' => [self::METHOD_WHY, ['access-control-allow-origin' => '*', 'main' => '46d4a9360e9c7b70', 'shell' => 'account-template', 'status' => '404', 'title' => 'The Matrix Site — Account', 'type' => 'text/html;charset=UTF-8', 'vary' => '-']],
        'json /account/export/{rss,wxr}/ as {admin,member,visitor}' => [self::METHOD_WHY, ['access-control-allow-origin' => '*', 'keys' => 'messages,title', 'main' => 'body:7fc6b7346d76d1c6', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead', 'shell' => 'json', 'status' => '404', 'type' => 'application/json', 'vary' => '-']],
        'jsonp /account/export/{rss,wxr}/ as {admin,member,visitor}' => [self::METHOD_WHY, ['main' => '46d4a9360e9c7b70', 'shell' => 'account-template', 'status' => '404', 'title' => 'The Matrix Site — Account', 'type' => 'text/html; charset=utf-8', 'vary' => '-', 'x-content-type-options' => 'nosniff']],
        'xhr /account/export/{rss,wxr}/ as {admin,member,visitor}' => [self::METHOD_WHY, ['access-control-allow-origin' => '*', 'cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '46d4a9360e9c7b70', 'other' => 'link,x-clacks-overhead', 'shell' => 'account-template', 'status' => '404', 'title' => 'The Matrix Site — Account', 'type' => 'text/html;charset=UTF-8', 'vary' => '-']],
        'get /account/export/{rss,wxr}/ as {admin-signed,admin-signed@private,member-signed,member-signed@private}' => [self::METHOD_WHY, ['main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        'json /account/export/{rss,wxr}/ as {admin-signed,member-signed}' => [self::METHOD_WHY, ['main' => 'body:4555ee6c0175c396', 'status' => '404', 'vary' => '-']],
        'jsonp /account/export/{rss,wxr}/ as {admin-signed,member-signed}' => [self::METHOD_WHY, ['main' => '88f93457cd8e3aa7', 'status' => '404', 'vary' => '-']],
        'xhr /account/export/{rss,wxr}/ as {admin-signed,member-signed}' => [self::METHOD_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'main' => 'body:4555ee6c0175c396', 'other' => 'access-control-allow-credentials,access-control-allow-headers,link,x-clacks-overhead', 'status' => '404', 'vary' => '-']],
        'host /account/export/{rss,wxr}/ as visitor' => [self::HOST_WHY, ['access-control-allow-origin' => '*', 'main' => '46d4a9360e9c7b70', 'shell' => 'account-template', 'status' => '404', 'title' => 'The Matrix Site — Account', 'type' => 'text/html;charset=UTF-8', 'vary' => '-']],
        'post /account/export/ as visitor@private' => [self::METHOD_WHY, ['main' => '46d4a9360e9c7b70', 'status' => '404']],
        'put /account/{export,export/rss,export/wxr}/ as visitor@private' => [self::METHOD_WHY, ['main' => '46d4a9360e9c7b70', 'status' => '404']],
        'host /account/{export,export/rss,export/wxr}/ as visitor@private' => [self::HOST_WHY, ['main' => '46d4a9360e9c7b70', 'status' => '404']],
        'get /account/export/{rss,wxr}/ as visitor@private' => [self::METHOD_WHY, ['main' => '46d4a9360e9c7b70', 'status' => '404']],
        'json /account/export/{rss,wxr}/ as visitor@private' => [self::METHOD_WHY, ['main' => 'body:7fc6b7346d76d1c6', 'status' => '404']],
        'jsonp /account/export/{rss,wxr}/ as visitor@private' => [self::METHOD_WHY, ['main' => '46d4a9360e9c7b70', 'status' => '404']],
        'xhr /account/export/{rss,wxr}/ as visitor@private' => [self::METHOD_WHY, ['cache-control' => 'no-store, no-cache, must-revalidate', 'main' => '46d4a9360e9c7b70', 'other' => 'link,x-clacks-overhead', 'status' => '404']],
    ];

    /**
     * The cells whose answer shows the server or the release in a way no fragment can name, by glob of the key, with what varies: their `main` is
     * recorded as `env`.
     *
     * @var array<string, string>
     */
    public const ENVIRONMENT = [
        'json /admin/diagnostics/ as admin' => 'the JSON holds the PHP version installed and whether the site runs from a git checkout and over HTTPS',
        'xhr /admin/diagnostics/ as admin' => 'the report holds the server\'s paths, the date, the PHP version and the whole running configuration',
    ];

    /**
     * For a page whose answer shows the server or the release in a fragment that can be named exactly: glob of the key => list of `[pattern, replacement,
     * what varies]`, applied to the normalised `<main>` or body before the hash.
     *
     * @var array<string, list<array{0: string, 1: string, 2: string}>>
     */
    public const MASKS = [
        '* /admin/about/ as admin' => [
            ['/Version: [0-9][^<\n]*/', 'Version: {release}', 'the version and the build of the release'],
            ['~\n?<p id="idno-latest-version"[^>]*></p>~', '', 'the line the About page fills in after it has drawn'],
            ['~\n?<script>(?:(?!</script>).)*?idno-(?:latest|newer)-version(?:(?!</script>).)*</script>~s', '', 'the script that asks whether a newer version exists (found by the element it fills in: any other script still changes the cell)'],
        ],
        '* /admin/about/ as admin@private' => [
            ['/Version: [0-9][^<\n]*/', 'Version: {release}', 'the version and the build of the release'],
            ['~\n?<p id="idno-latest-version"[^>]*></p>~', '', 'the line the About page fills in after it has drawn'],
            ['~\n?<script>(?:(?!</script>).)*?idno-(?:latest|newer)-version(?:(?!</script>).)*</script>~s', '', 'the script that asks whether a newer version exists (found by the element it fills in: any other script still changes the cell)'],
        ],
        '* /admin/ as admin' => [
            ['~\n?<div id="idno-newer-version"[^>]*></div>~', '', 'the notice the admin home fills in after it has drawn'],
            ['~\n?<script>(?:(?!</script>).)*?idno-(?:latest|newer)-version(?:(?!</script>).)*</script>~s', '', 'the script that asks whether a newer version exists (found by the element it fills in: any other script still changes the cell)'],
        ],
        '* /admin/ as admin@private' => [
            ['~\n?<div id="idno-newer-version"[^>]*></div>~', '', 'the notice the admin home fills in after it has drawn'],
            ['~\n?<script>(?:(?!</script>).)*?idno-(?:latest|newer)-version(?:(?!</script>).)*</script>~s', '', 'the script that asks whether a newer version exists (found by the element it fills in: any other script still changes the cell)'],
        ],
        '* /admin/version/ as admin' => [['/"installed":"[^"]*"/', '"installed":"{version}"', 'the version of the release']],
        '* /admin/version/ as admin@private' => [['/"installed":"[^"]*"/', '"installed":"{version}"', 'the version of the release']],
        '{get,jsonp} /admin/diagnostics/ as admin' => [
            ['/Version: [0-9][^<\n]*/', 'Version: {release}', 'the version and the build of the release'],
            ['~<span class="idno-badge idno-badge-ok">[0-9][^ <]* installed</span>~', '<span class="idno-badge idno-badge-ok">{php} installed</span>', 'the PHP version installed'],
            ['~\n?<div class="idno-notice idno-notice-warning">You appear to be running directly from a git checkout\.[^<]*</div>~', '', 'the warning of a site run from a git checkout (a release is not one)'],
            ['~\n?<div class="idno-notice idno-notice-warning">Your site doesn\'t seem to be loaded over HTTPS\.[^<]*</div>~', '', 'the warning of a site that is not on HTTPS (the test sites are not)'],
        ],
        'get /admin/diagnostics/ as admin@private' => [
            ['/Version: [0-9][^<\n]*/', 'Version: {release}', 'the version and the build of the release'],
            ['~<span class="idno-badge idno-badge-ok">[0-9][^ <]* installed</span>~', '<span class="idno-badge idno-badge-ok">{php} installed</span>', 'the PHP version installed'],
            ['~\n?<div class="idno-notice idno-notice-warning">You appear to be running directly from a git checkout\.[^<]*</div>~', '', 'the warning of a site run from a git checkout (a release is not one)'],
            ['~\n?<div class="idno-notice idno-notice-warning">Your site doesn\'t seem to be loaded over HTTPS\.[^<]*</div>~', '', 'the warning of a site that is not on HTTPS (the test sites are not)'],
        ],
        '* /admin/export/ as admin' => [
            ['~(<strong>Keep it as carefully as a database backup\.</strong>.*?</p>\n).*?(</div>\n</div>\n</main>)~s', "$1{the archive: a form where this PHP has the zip extension, a notice where it has not}\n$2", 'what follows the warning about the archive: a form (with its token and the Create archive button) where this PHP has the zip extension, a notice where it has not'],
            ['/"zip_available": (?:true|false)/', '"zip_available": {zip}', 'whether this PHP has the zip extension'],
        ],
        '* /admin/export/ as admin@private' => [
            ['~(<strong>Keep it as carefully as a database backup\.</strong>.*?</p>\n).*?(</div>\n</div>\n</main>)~s', "$1{the archive: a form where this PHP has the zip extension, a notice where it has not}\n$2", 'what follows the warning about the archive: a form (with its token and the Create archive button) where this PHP has the zip extension, a notice where it has not'],
            ['/"zip_available": (?:true|false)/', '"zip_available": {zip}', 'whether this PHP has the zip extension'],
        ],
    ];

    /** The administrator's GET of these is checked by the golden page of the same address. */
    private const GOLDEN = [
        '/admin/', '/admin/plugins/', '/admin/themes/', '/admin/email/', '/admin/users/', '/admin/import/', '/admin/legacytables/',
        '/account/export/', '/account/settings/', '/account/settings/tools/', '/account/settings/following/',
    ];

    /** The pages a visitor of a site open to everybody may load: the three of the registration and the password reset are not this matrix's. */
    private const NOT_HERE = ['/account/register/?', '/account/password/?', '/account/password/reset/?'];

    /** @var array<string, array<string, string>> the session cookies by test class and handle */
    private static array $cookies = [];

    /** @var array<string, array<string, string>> the form token of each handle's session, by test class */
    private static array $tokens = [];

    /** @var array<string, string> the message the site adds when a POST has no valid form token, by test class: read from a page known to refuse one */
    private static array $refusals = [];

    /** The address of the second server, which serves the same site as a private one. */
    private string $privateUrl = '';

    protected function siteEnvironment(): array
    {
        return [];
    }

    protected function seedSharedSite(): void
    {
        $seeded = $this->runInSite(str_replace(
            ['%ADA_KEY%', '%BOB_KEY%', '%PASSWORD%'],
            [$this->literal(self::ADA_KEY), $this->literal(self::BOB_KEY), $this->literal(self::PASSWORD)],
            <<<'PHP'
        $site = \Idno\Core\Idno::site();
        $site->config()->title = 'The Matrix Site';
        $site->config()->save();
        $at = static fn (string $when): int => (int) strtotime($when . ' UTC');
        $make = static function (string $id, string $handle, string $name, string $key, bool $admin) use ($at): void {
            $user = new \Idno\Entities\User();
            $user->_id = $id;
            $user->uuid = 'https://matrix.example/view/' . $id;
            $user->handle = $handle;
            $user->email = $handle . '@example.com';
            $user->setTitle($name);
            $user->setPassword(%PASSWORD%);
            if ($admin) {
                $user->setAdmin(true);
            }
            $user->created = $at('2026-01-02 09:00:00');
            $user->profile = ['description' => ''];
            $user->apikey = $key;
            if (!$user->save(true)) {
                throw new \RuntimeException($handle . ' not saved');
            }
        };
        $make('00000000000040008000000000000001', 'ada', 'Ada Administrator', %ADA_KEY%, true);
        $make('00000000000040008000000000000002', 'bob', 'Bob Member', %BOB_KEY%, false);
        $store = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class);
        foreach (['ada', 'bob'] as $handle) {
            $user = \Idno\Entities\User::getByHandle($handle);
            $record = $store->findById('entities', (string) $user->getID());
            $record['updated'] = $at('2026-03-20 12:00:00');
            $store->save('entities', $record);
        }

        return true;
        PHP
        ));
        $this->assertTrue($seeded);
        $class = static::class;
        self::$cookies[$class] = ['ada' => $this->loginCookie('ada', self::PASSWORD), 'bob' => $this->loginCookie('bob', self::PASSWORD)];
        foreach (['ada', 'bob'] as $handle) {
            $page = $this->site()->request('GET', 'account/settings/', ['Cookie' => self::$cookies[$class][$handle]]);
            $this->assertSame(1, preg_match('/name="__bTk" value="([0-9a-f]{64})"/', $page->body, $found), $handle . '\'s form carries a token');
            self::$tokens[$class][$handle] = $found[1];
        }
        // the message the site adds for a POST with no form token, as it makes it: from a page known to refuse one (the account settings), so the cells
        // compare with what the site says and no wording is kept here
        $this->site()->request('POST', 'account/settings/', ['Cookie' => self::$cookies[$class]['bob']], '');
        $refusal = $this->matrixMessagesAfter(self::$cookies[$class]['bob'], $this->site());
        $this->assertCount(1, $refusal, 'a POST with no form token leaves one message in the session');
        self::$refusals[$class] = $refusal[0];
        // what a page writes the first time it is loaded (the time of a sweep) is written now, so that no cell writes
        foreach ($this->routes() as $path) {
            $this->site()->request('GET', $path, ['Cookie' => self::$cookies[$class]['ada']]);
        }
    }

    public static function tearDownAfterClass(): void
    {
        unset(self::$cookies[static::class], self::$tokens[static::class], self::$refusals[static::class]);
        parent::tearDownAfterClass();
    }

    /**
     * The sample paths of the routes: the keys of the recorded core table under /account and /admin, and the user search, less the three pages a visitor
     * uses, and /admin/welcome/, which core registers after the table was recorded. A pattern's sample path is the pattern without its trailing `/?` and
     * a slash.
     *
     * @return list<string>
     */
    private function routes(): array
    {
        $core = require dirname(__DIR__) . '/Kernel/fixtures/core-routes.php';
        $keys = ['/admin/welcome/?', '/admin/version/?'];
        foreach ($core['routes'] as $key) {
            if ((str_starts_with($key, '/account') || str_starts_with($key, '/admin') || $key === '/search/users/?') && !in_array($key, self::NOT_HERE, true) && !isset($core['omitted'][$key])) {
                $keys[] = $key;
            }
        }
        $keys = array_values(array_unique($keys));
        sort($keys);

        return array_map(static fn (string $key): string => substr($key, 0, -2) . '/', $keys);
    }

    /**
     * The cells: each with its `key`, `site` (`open` or `private`), `form`, `path` and `caller`.
     *
     * @return list<array<string, string>>
     */
    protected function matrixCells(): array
    {
        $cells = [];
        $cell = static fn (string $site, string $form, string $path, string $caller): array => ['key' => self::keyOf($site, $form, $path, $caller), 'site' => $site, 'form' => $form, 'path' => $path, 'caller' => $caller];
        foreach ($this->routes() as $path) {
            foreach (['visitor', 'member', 'admin', 'member-signed', 'admin-signed'] as $caller) {
                foreach (['get', 'json', 'jsonp', 'xhr', 'post', 'put'] as $form) {
                    $cells[] = $cell('open', $form, $path, $caller);
                }
            }
            $cells[] = $cell('open', 'host', $path, 'visitor');
        }
        foreach ($this->routes() as $path) {
            foreach (['get', 'json', 'jsonp', 'xhr', 'post', 'put'] as $form) {
                $cells[] = $cell('private', $form, $path, 'visitor');
            }
            $cells[] = $cell('private', 'host', $path, 'visitor');
            foreach (['member', 'admin', 'member-signed', 'admin-signed'] as $caller) {
                $cells[] = $cell('private', 'get', $path, $caller);
            }
            foreach (['member', 'member-signed'] as $caller) {
                $cells[] = $cell('private', 'post', $path, $caller);
            }
        }

        return $cells;
    }

    private static function keyOf(string $site, string $form, string $path, string $caller): string
    {
        return $form . ' ' . $path . ' as ' . $caller . ($site === 'private' ? '@private' : '');
    }

    /**
     * Catches: a moved page that opens to a member, a signed request or a visitor, changes shell, status, title, redirect, caching lines, what its
     * `<main>` or its JSON shows, for any form of request, on an open site or a private one.
     */
    public function testEveryCallerGetsTheAnswerItGotBefore(): void
    {
        $this->privateUrl = $this->startExtraServer(['IDNO_WALLED_GARDEN' => '1']);
        $this->runAnswerMatrix();
    }

    /** @return list<string> the GOLDEN paths that are no route */
    protected function matrixUnusedOwnEntries(): array
    {
        return array_map(static fn (string $path): string => 'GOLDEN: ' . $path, array_values(array_diff(self::GOLDEN, $this->routes())));
    }

    protected static function matrixFixture(): string
    {
        return __DIR__ . '/fixtures/settings-pages-matrix.txt';
    }

    protected static function matrixHeading(): string
    {
        return '# What every account and admin address answers to every kind of caller, recorded from the pages as they are: see SettingsPagesMatrixTest.';
    }

    protected static function matrixScratchPrefix(): string
    {
        return 'idno-matrix-';
    }

    protected function matrixSecrets(): array
    {
        return [self::ADA_KEY, self::BOB_KEY, self::PASSWORD, ...array_map(static fn (string $cookie): string => substr($cookie, (int) strpos($cookie, '=') + 1), array_values(self::$cookies[static::class] ?? []))];
    }

    protected function matrixSecretMasks(): array
    {
        return ['{ada-key}' => self::ADA_KEY, '{bob-key}' => self::BOB_KEY];
    }

    protected function matrixKnownAddresses(): array
    {
        return ['ada@example.com', 'bob@example.com'];
    }

    /**
     * Asks one cell.
     *
     * @return array{line: string, content: string, secret: bool, defect: string}
     */
    protected function matrixAnswer(array $cell): array
    {
        ['key' => $key, 'form' => $form, 'path' => $path, 'caller' => $caller] = $cell;
        $private = $cell['site'] === 'private';
        $client = $private ? new HttpSiteClient($this->privateUrl) : $this->site();
        $base = $private ? $this->privateUrl : $this->baseUrl();
        $handle = str_starts_with($caller, 'admin') ? 'ada' : 'bob';
        $headers = [];
        $query = '';
        if ($form === 'json') {
            $query = '?_t=json';
        } elseif ($form === 'jsonp') {
            $query = '?_t=jsonp&callback=cb';
        } elseif ($form === 'xhr') {
            $headers['X-Requested-With'] = 'XMLHttpRequest';
        } elseif ($form === 'host') {
            $headers['Host'] = 'bad host!';
        }
        if (str_ends_with($caller, '-signed')) {
            $headers += self::signedHeadersFor($handle, $handle === 'ada' ? self::ADA_KEY : self::BOB_KEY, $path . $query);
        } elseif ($caller !== 'visitor') {
            $headers['Cookie'] = self::$cookies[static::class][$handle];
        }
        $method = match ($form) {
            'post' => 'POST',
            'put' => 'PUT',
            default => 'GET',
        };
        $response = $client->request($method, $path . $query, $headers, $method === 'GET' ? null : '');
        $this->matrixNoteLeaks($key, $this->leaksIn($response, $caller));
        $token = null;
        if (in_array($form, ['post', 'put'], true)) {
            // A POST with no form token is refused by the site, which leaves its message in the session. A page that ACCEPTED the POST and then sent the same
            // redirect would leave none, so the session is read afterwards (the read uses the message up, so the next cell does not depend on this one).
            $cookie = $headers['Cookie'] ?? self::sessionCookieOrNull($response);
            $messages = $cookie === null ? [] : $this->matrixMessagesAfter($cookie, $client);
            if ($form === 'post') {
                $token = str_ends_with($caller, '-signed') ? 'signed' : ($messages === [] ? 'none' : (in_array(self::$refusals[static::class], $messages, true) ? 'refused' : 'other'));
            }
        }

        $golden = $caller === 'admin' && $form === 'get' && in_array($path, self::GOLDEN, true) && !$private;

        return $this->matrixDescribe($response, $base, $key, $token, $golden);
    }

    /**
     * The seeded secrets an answer holds anywhere (status, every header, the body): both members' API keys, the password, a password hash, the form token and
     * the session id of the other member's session (a visitor's or a signed caller's answer may hold neither member's).
     *
     * @return list<string>
     */
    private function leaksIn(SiteResponse $r, string $caller): array
    {
        $own = $caller === 'visitor' || str_ends_with($caller, '-signed') ? null : (str_starts_with($caller, 'admin') ? 'ada' : 'bob');
        $secrets = ['the API key of ada' => self::ADA_KEY, 'the API key of bob' => self::BOB_KEY, 'the seeded password' => self::PASSWORD, 'a password hash' => '$2y$'];
        foreach (['ada', 'bob'] as $handle) {
            if ($handle !== $own) {
                $secrets['the form token of ' . $handle . '\'s session'] = self::$tokens[static::class][$handle];
                $secrets['the session id of ' . $handle] = substr(self::$cookies[static::class][$handle], (int) strpos(self::$cookies[static::class][$handle], '=') + 1);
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
}
