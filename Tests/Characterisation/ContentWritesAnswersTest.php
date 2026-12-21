<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\RecordedAnswers;

/**
 * What each content type's form does when it is posted, recorded from the pages as they are over HTTP on a site of the test's own (the requests change
 * it): for each of the status update, the reply, the article, the photo, the audio or video post, the bookmark, the check-in, the event and the RSVP, a
 * new post published and saved as a draft, a form that cannot be saved, an edit of Bob's post of that type, a POST to an edit address whose id names no
 * post, a new post made by a signed request, and Bob deleting his post; and a few cases of their own (a note that starts with `@`, a photo too large and
 * one of two files that is no picture, the bookmark form filled from the address of a page). A post the legacy page made for an edit address whose id names
 * none is removed once its page is recorded, so that no later page lists it. A second scenario, on a site of its own (`MORE_CASES`), holds what callers
 * who may not write answer when they send a form token of their own (a member the site lets read only, a visitor's session, another member at Bob's
 * posts: each case checks that no post was made, changed or deleted), an administrator editing and deleting Bob's posts, posts asked for at another type's
 * addresses, forms filled from the query (with values that would be markup), a draft saved again and published, `forward-to` within and off the site,
 * a script's and a JSON request, and photos given another picture or two at once. Each answer that redirects is followed by the page the browser
 * loads next (`<case>-next`). A case that does not answer as recorded is named, and the others still run. The answers are `Tests/Characterisation/fixtures/answers/content-writes/`, kept as the status, the headers and the page's
 * `<main>` (`RECORD_MAIN_ONLY`). Every case name is a literal of CASES. The member is Bob (`owner`), signed in, with his session's form token.
 *
 * Nothing in a recording moves with the clock or the random ids: a post a request makes is given a fixed `created` and `updated` (written after the
 * request, before the next page is loaded), and its id, uuid, slug, address and the ids of its files are replaced by labels (`{post-id}`, `{post-uuid}`,
 * `{post-slug}`, `{post-address}`, `{file-1}`...) in each answer about it; the answer is checked to hold none of them again. A capture that is verified
 * runs the whole scenario on a second site of its own.
 */
final class ContentWritesAnswersTest extends PermalinkSiteCase
{
    use RecordedAnswers;

    protected const GROUP = 'content-writes';

    protected const RECORD_MAIN_ONLY = true;

    /**
     * Every case, in the order the scenario makes them: case => [content type segment, what is done, the case of the page loaded next or null].
     */
    private const CASES = [
        'status-create' => ['status', 'create', 'status-create-next'],
        'status-create-draft' => ['status', 'draft', 'status-create-draft-next'],
        'status-save-refused' => ['status', 'refused', 'status-save-refused-next'],
        'status-edit-stored' => ['status', 'edit', 'status-edit-stored-next'],
        'status-edit-missing' => ['status', 'missing', 'status-edit-missing-next'],
        'status-create-signed' => ['status', 'signed', null],
        'status-at-note' => ['status', 'at-note', 'status-at-note-next'],
        'status-delete-owner' => ['status', 'delete', 'status-delete-owner-next'],
        'reply-create' => ['reply', 'create', 'reply-create-next'],
        'reply-create-draft' => ['reply', 'draft', 'reply-create-draft-next'],
        'reply-save-refused' => ['reply', 'refused', 'reply-save-refused-next'],
        'reply-edit-stored' => ['reply', 'edit', 'reply-edit-stored-next'],
        'reply-edit-missing' => ['reply', 'missing', 'reply-edit-missing-next'],
        'reply-create-signed' => ['reply', 'signed', null],
        'reply-delete-owner' => ['reply', 'delete', 'reply-delete-owner-next'],
        'entry-create' => ['entry', 'create', 'entry-create-next'],
        'entry-create-draft' => ['entry', 'draft', 'entry-create-draft-next'],
        'entry-save-refused' => ['entry', 'refused', 'entry-save-refused-next'],
        'entry-edit-stored' => ['entry', 'edit', 'entry-edit-stored-next'],
        'entry-edit-missing' => ['entry', 'missing', 'entry-edit-missing-next'],
        'entry-create-signed' => ['entry', 'signed', null],
        'entry-delete-owner' => ['entry', 'delete', 'entry-delete-owner-next'],
        'photo-create' => ['photo', 'create', 'photo-create-next'],
        'photo-create-draft' => ['photo', 'draft', 'photo-create-draft-next'],
        'photo-save-refused' => ['photo', 'refused', 'photo-save-refused-next'],
        'photo-too-large-refused' => ['photo', 'too-large', 'photo-too-large-refused-next'],
        'photo-one-bad-file-refused' => ['photo', 'bad-file', 'photo-one-bad-file-refused-next'],
        'photo-edit-stored' => ['photo', 'edit', 'photo-edit-stored-next'],
        'photo-edit-missing' => ['photo', 'missing', 'photo-edit-missing-next'],
        'photo-create-signed' => ['photo', 'signed', null],
        'photo-delete-owner' => ['photo', 'delete', 'photo-delete-owner-next'],
        'media-create' => ['media', 'create', 'media-create-next'],
        'media-save-refused' => ['media', 'refused', 'media-save-refused-next'],
        'media-edit-stored' => ['media', 'edit', 'media-edit-stored-next'],
        'media-edit-missing' => ['media', 'missing', 'media-edit-missing-next'],
        'media-create-signed' => ['media', 'signed', null],
        'media-delete-owner' => ['media', 'delete', 'media-delete-owner-next'],
        'like-form-with-url' => ['like', 'form-with-url', null],
        'like-create' => ['like', 'create', 'like-create-next'],
        'like-create-draft' => ['like', 'draft', 'like-create-draft-next'],
        'like-save-refused' => ['like', 'refused', 'like-save-refused-next'],
        'like-edit-stored' => ['like', 'edit', 'like-edit-stored-next'],
        'like-edit-missing' => ['like', 'missing', 'like-edit-missing-next'],
        'like-create-signed' => ['like', 'signed', null],
        'like-delete-owner' => ['like', 'delete', 'like-delete-owner-next'],
        'checkin-create' => ['checkin', 'create', 'checkin-create-next'],
        'checkin-create-draft' => ['checkin', 'draft', 'checkin-create-draft-next'],
        'checkin-save-refused' => ['checkin', 'refused', 'checkin-save-refused-next'],
        'checkin-edit-stored' => ['checkin', 'edit', 'checkin-edit-stored-next'],
        'checkin-edit-missing' => ['checkin', 'missing', 'checkin-edit-missing-next'],
        'checkin-create-signed' => ['checkin', 'signed', null],
        'checkin-delete-owner' => ['checkin', 'delete', 'checkin-delete-owner-next'],
        'event-create' => ['event', 'create', 'event-create-next'],
        'event-create-draft' => ['event', 'draft', 'event-create-draft-next'],
        'event-save-refused' => ['event', 'refused', 'event-save-refused-next'],
        'event-edit-stored' => ['event', 'edit', 'event-edit-stored-next'],
        'event-edit-missing' => ['event', 'missing', 'event-edit-missing-next'],
        'event-create-signed' => ['event', 'signed', null],
        'event-delete-owner' => ['event', 'delete', 'event-delete-owner-next'],
        'rsvp-create' => ['rsvp', 'create', 'rsvp-create-next'],
        'rsvp-save-refused' => ['rsvp', 'refused', 'rsvp-save-refused-next'],
        'rsvp-edit-stored' => ['rsvp', 'edit', 'rsvp-edit-stored-next'],
        'rsvp-edit-missing' => ['rsvp', 'missing', 'rsvp-edit-missing-next'],
        'rsvp-create-signed' => ['rsvp', 'signed', null],
        'rsvp-delete-owner' => ['rsvp', 'delete', 'rsvp-delete-owner-next'],
    ];

    /**
     * The cases of the second scenario, on a site of its own (the first deletes Bob's posts), in the order it makes them: case => [segment, what is done,
     * the case of the page loaded next or null]. Callers who may not write (a member the site lets read only, a visitor holding a session's form token of
     * their own), another member and an administrator at Bob's posts' addresses; posts asked for at another type's addresses; forms filled from the
     * query; a draft saved again and published; where a form sends the member next; a script's and a JSON request; a photo given another picture.
     */
    private const MORE_CASES = [
        'cross-status-edit-photo' => ['status', 'cross-edit-get', null],
        'cross-status-delete-photo' => ['status', 'cross-delete-get', null],
        'cross-photo-edit-note' => ['photo', 'cross-edit-get', null],
        'cross-photo-delete-note' => ['photo', 'cross-delete-get', null],
        'status-form-prefill' => ['status', 'prefill', null],
        'rsvp-form-prefill' => ['rsvp', 'prefill', null],
        'status-create-readonly' => ['status', 'create-readonly', null],
        'status-create-anonymous' => ['status', 'create-anonymous', null],
        'status-edit-member' => ['status', 'edit-member', null],
        'status-delete-member' => ['status', 'delete-member', null],
        'reply-create-readonly' => ['reply', 'create-readonly', null],
        'reply-create-anonymous' => ['reply', 'create-anonymous', null],
        'reply-edit-member' => ['reply', 'edit-member', null],
        'reply-delete-member' => ['reply', 'delete-member', null],
        'entry-create-readonly' => ['entry', 'create-readonly', null],
        'entry-create-anonymous' => ['entry', 'create-anonymous', null],
        'entry-edit-member' => ['entry', 'edit-member', null],
        'entry-delete-member' => ['entry', 'delete-member', null],
        'photo-create-readonly' => ['photo', 'create-readonly', null],
        'photo-create-anonymous' => ['photo', 'create-anonymous', null],
        'photo-edit-member' => ['photo', 'edit-member', null],
        'photo-delete-member' => ['photo', 'delete-member', null],
        'media-create-readonly' => ['media', 'create-readonly', null],
        'media-create-anonymous' => ['media', 'create-anonymous', null],
        'media-edit-member' => ['media', 'edit-member', null],
        'media-delete-member' => ['media', 'delete-member', null],
        'like-create-readonly' => ['like', 'create-readonly', null],
        'like-create-anonymous' => ['like', 'create-anonymous', null],
        'like-edit-member' => ['like', 'edit-member', null],
        'like-delete-member' => ['like', 'delete-member', null],
        'checkin-create-readonly' => ['checkin', 'create-readonly', null],
        'checkin-create-anonymous' => ['checkin', 'create-anonymous', null],
        'checkin-edit-member' => ['checkin', 'edit-member', null],
        'checkin-delete-member' => ['checkin', 'delete-member', null],
        'event-create-readonly' => ['event', 'create-readonly', null],
        'event-create-anonymous' => ['event', 'create-anonymous', null],
        'event-edit-member' => ['event', 'edit-member', null],
        'event-delete-member' => ['event', 'delete-member', null],
        'rsvp-create-readonly' => ['rsvp', 'create-readonly', null],
        'rsvp-create-anonymous' => ['rsvp', 'create-anonymous', null],
        'rsvp-edit-member' => ['rsvp', 'edit-member', null],
        'rsvp-delete-member' => ['rsvp', 'delete-member', null],
        'status-draft-start' => ['status', 'draft', null],
        'status-draft-resave' => ['status', 'draft-resave', 'status-draft-resave-next'],
        'status-draft-publish' => ['status', 'draft-publish', 'status-draft-publish-next'],
        'status-forward-same-site' => ['status', 'forward-same-site', 'status-forward-same-site-next'],
        'status-forward-off-site' => ['status', 'forward-off-site', null],
        'status-create-xhr' => ['status', 'create-xhr', null],
        'status-create-json' => ['status', 'create-json', null],
        'photo-edit-add-file' => ['photo', 'edit-add-file', 'photo-edit-add-file-next'],
        'photo-create-several' => ['photo', 'create-several', 'photo-create-several-next'],
        'status-edit-admin' => ['status', 'edit-admin', 'status-edit-admin-next'],
        'reply-edit-admin' => ['reply', 'edit-admin', 'reply-edit-admin-next'],
        'entry-edit-admin' => ['entry', 'edit-admin', 'entry-edit-admin-next'],
        'photo-edit-admin' => ['photo', 'edit-admin', 'photo-edit-admin-next'],
        'media-edit-admin' => ['media', 'edit-admin', 'media-edit-admin-next'],
        'like-edit-admin' => ['like', 'edit-admin', 'like-edit-admin-next'],
        'checkin-edit-admin' => ['checkin', 'edit-admin', 'checkin-edit-admin-next'],
        'event-edit-admin' => ['event', 'edit-admin', 'event-edit-admin-next'],
        'rsvp-edit-admin' => ['rsvp', 'edit-admin', 'rsvp-edit-admin-next'],
        'cross-status-edit-photo-post' => ['status', 'cross-edit-post', 'cross-status-edit-photo-post-next'],
        'cross-photo-edit-note-post' => ['photo', 'cross-edit-post', 'cross-photo-edit-note-post-next'],
        'cross-status-delete-photo-post' => ['status', 'cross-delete-post', 'cross-status-delete-photo-post-next'],
        'cross-photo-delete-note-post' => ['photo', 'cross-delete-post', 'cross-photo-delete-note-post-next'],
        'status-delete-admin' => ['status', 'delete-admin', 'status-delete-admin-next'],
        'reply-delete-admin' => ['reply', 'delete-admin', 'reply-delete-admin-next'],
        'entry-delete-admin' => ['entry', 'delete-admin', 'entry-delete-admin-next'],
        'photo-delete-admin' => ['photo', 'delete-admin', 'photo-delete-admin-next'],
        'media-delete-admin' => ['media', 'delete-admin', 'media-delete-admin-next'],
        'like-delete-admin' => ['like', 'delete-admin', 'like-delete-admin-next'],
        'checkin-delete-admin' => ['checkin', 'delete-admin', 'checkin-delete-admin-next'],
        'event-delete-admin' => ['event', 'delete-admin', 'event-delete-admin-next'],
        'rsvp-delete-admin' => ['rsvp', 'delete-admin', 'rsvp-delete-admin-next'],
    ];

    private const REFUSED_WHY = 'a form that cannot be saved is drawn again at 400 with what was typed and the reason, at the address it was posted to (the legacy page sent the member home and dropped what was typed); the page loaded next is the form';

    private const MISSING_WHY = 'an edit address whose id names no post is the missing page and stores nothing (the legacy page made a new post of what was posted); the page loaded next is the form';

    private const SIGNED_WHY = 'the JSON that tells a signed request where to go is application/json, the rule of every site page (the legacy page sent it as text/html)';

    private const DELETED_WHY = 'after a delete the message names the post (`%s was deleted.`), one message for every content type (the plugins had a sentence each)';

    private const NEW_TITLE_WHY = 'the form of a new post is titled as new (the legacy page titled every form as an edit)';

    private const OTHER_TYPE_WHY = 'an edit or delete address naming a post of another type is the missing page, and nothing is read into it or deleted (the legacy page drew, saved or deleted the post of another type through the status form); the page loaded next is the form';

    /** The cases that answer differently ON PURPOSE (case => reason): each is held to `EXPECTED`, not to its recording. */
    protected const CHANGED = [
        'status-save-refused' => self::REFUSED_WHY,
        'status-save-refused-next' => self::REFUSED_WHY,
        'status-edit-missing' => self::MISSING_WHY,
        'status-edit-missing-next' => self::MISSING_WHY,
        'status-create-signed' => self::SIGNED_WHY,
        'status-delete-owner-next' => self::DELETED_WHY,
        'reply-save-refused' => self::REFUSED_WHY,
        'reply-save-refused-next' => self::REFUSED_WHY,
        'reply-edit-missing' => self::MISSING_WHY,
        'reply-edit-missing-next' => self::MISSING_WHY,
        'reply-create-signed' => self::SIGNED_WHY,
        'reply-delete-owner-next' => self::DELETED_WHY,
        'cross-status-edit-photo' => self::OTHER_TYPE_WHY,
        'cross-status-delete-photo' => self::OTHER_TYPE_WHY,
        'status-form-prefill' => self::NEW_TITLE_WHY,
        'cross-status-edit-photo-post' => self::OTHER_TYPE_WHY,
        'cross-status-edit-photo-post-next' => self::OTHER_TYPE_WHY,
        'cross-status-delete-photo-post' => self::OTHER_TYPE_WHY,
        'cross-status-delete-photo-post-next' => self::OTHER_TYPE_WHY,
        'status-delete-admin-next' => self::DELETED_WHY,
        'reply-delete-admin-next' => self::DELETED_WHY,
        'entry-save-refused' => self::REFUSED_WHY,
        'entry-save-refused-next' => self::REFUSED_WHY,
        'entry-edit-missing' => self::MISSING_WHY,
        'entry-edit-missing-next' => self::MISSING_WHY,
        'entry-create-signed' => self::SIGNED_WHY,
        'photo-save-refused' => self::REFUSED_WHY,
        'photo-save-refused-next' => self::REFUSED_WHY . '; ' . self::NEW_TITLE_WHY,
        'photo-too-large-refused' => self::REFUSED_WHY,
        'photo-too-large-refused-next' => self::REFUSED_WHY . '; ' . self::NEW_TITLE_WHY,
        'photo-one-bad-file-refused' => self::REFUSED_WHY,
        'photo-one-bad-file-refused-next' => self::REFUSED_WHY . '; ' . self::NEW_TITLE_WHY,
        'photo-edit-missing' => self::MISSING_WHY,
        'photo-edit-missing-next' => self::MISSING_WHY . '; ' . self::NEW_TITLE_WHY,
        'photo-create-signed' => self::SIGNED_WHY,
        'photo-delete-owner-next' => self::DELETED_WHY,
        'media-save-refused' => self::REFUSED_WHY,
        'media-save-refused-next' => self::REFUSED_WHY . '; ' . self::NEW_TITLE_WHY,
        'media-edit-missing' => self::MISSING_WHY,
        'media-edit-missing-next' => self::MISSING_WHY . '; ' . self::NEW_TITLE_WHY,
        'media-create-signed' => self::SIGNED_WHY,
        'media-delete-owner-next' => self::DELETED_WHY,
        'cross-photo-edit-note' => self::OTHER_TYPE_WHY,
        'like-save-refused' => self::REFUSED_WHY,
        'like-save-refused-next' => self::REFUSED_WHY,
        'like-edit-missing' => self::MISSING_WHY,
        'like-edit-missing-next' => self::MISSING_WHY,
        'like-create-signed' => self::SIGNED_WHY,
        'checkin-save-refused' => self::REFUSED_WHY,
        'checkin-save-refused-next' => self::REFUSED_WHY . '; ' . self::NEW_TITLE_WHY,
        'checkin-edit-missing' => self::MISSING_WHY,
        'checkin-edit-missing-next' => self::MISSING_WHY . '; ' . self::NEW_TITLE_WHY,
        'checkin-create-signed' => self::SIGNED_WHY,
        'event-save-refused' => self::REFUSED_WHY,
        'event-save-refused-next' => self::REFUSED_WHY . '; ' . self::NEW_TITLE_WHY,
        'event-edit-missing' => self::MISSING_WHY,
        'event-edit-missing-next' => self::MISSING_WHY . '; ' . self::NEW_TITLE_WHY,
        'event-create-signed' => self::SIGNED_WHY,
        'rsvp-save-refused' => self::REFUSED_WHY,
        'rsvp-save-refused-next' => self::REFUSED_WHY . '; ' . self::NEW_TITLE_WHY,
        'rsvp-edit-missing' => self::MISSING_WHY,
        'rsvp-edit-missing-next' => self::MISSING_WHY . '; ' . self::NEW_TITLE_WHY,
        'rsvp-create-signed' => self::SIGNED_WHY,
        'like-delete-owner-next' => self::DELETED_WHY,
        'like-delete-admin-next' => self::DELETED_WHY,
        'checkin-delete-owner-next' => self::DELETED_WHY,
        'checkin-delete-admin-next' => self::DELETED_WHY,
        'rsvp-form-prefill' => self::NEW_TITLE_WHY,
        'cross-photo-delete-note' => self::OTHER_TYPE_WHY,
        'cross-photo-edit-note-post' => self::OTHER_TYPE_WHY,
        'cross-photo-edit-note-post-next' => self::OTHER_TYPE_WHY . '; ' . self::NEW_TITLE_WHY,
        'cross-photo-delete-note-post' => self::OTHER_TYPE_WHY,
        'cross-photo-delete-note-post-next' => self::OTHER_TYPE_WHY . '; ' . self::NEW_TITLE_WHY,
        'photo-delete-admin-next' => self::DELETED_WHY,
        'media-delete-admin-next' => self::DELETED_WHY,
    ];

    /**
     * What each case of CHANGED answers now: [status, text the answer holds, text it does not hold].
     *
     * @var array<string, array{int, list<string>, list<string>}>
     */
    private const EXPECTED = [
        'like-save-refused' => [400, ['name="body"', 'idno-message-danger'], ['location:']],
        'like-save-refused-next' => [200, ['name="body"'], []],
        'like-edit-missing' => [404, [], ['location:']],
        'like-edit-missing-next' => [200, ['name="body"'], []],
        'like-create-signed' => [200, ['application/json', '"location"'], []],
        'checkin-save-refused' => [400, ['name="placename"', 'idno-message-danger'], ['location:']],
        'checkin-save-refused-next' => [200, ['name="placename"'], []],
        'checkin-edit-missing' => [404, [], ['location:']],
        'checkin-edit-missing-next' => [200, ['name="placename"'], []],
        'checkin-create-signed' => [200, ['application/json', '"location"'], []],
        'event-save-refused' => [400, ['name="title"', 'idno-message-danger'], ['location:']],
        'event-save-refused-next' => [200, ['name="title"'], []],
        'event-edit-missing' => [404, [], ['location:']],
        'event-edit-missing-next' => [200, ['name="title"'], []],
        'event-create-signed' => [200, ['application/json', '"location"'], []],
        'rsvp-save-refused' => [400, ['name="body"', 'idno-message-danger'], ['location:']],
        'rsvp-save-refused-next' => [200, ['name="body"'], []],
        'rsvp-edit-missing' => [404, [], ['location:']],
        'rsvp-edit-missing-next' => [200, ['name="body"'], []],
        'rsvp-create-signed' => [200, ['application/json', '"location"'], []],
        'like-delete-owner-next' => [200, ['idno-message-info'], ['idno-message-danger']],
        'like-delete-admin-next' => [200, ['idno-message-info'], ['idno-message-danger']],
        'checkin-delete-owner-next' => [200, ['idno-message-info'], ['idno-message-danger']],
        'checkin-delete-admin-next' => [200, ['idno-message-info'], ['idno-message-danger']],
        'rsvp-form-prefill' => [200, ['https://example.org/'], ['<x-canary']],
        'status-save-refused' => [400, ['name="body"', 'idno-message-danger'], ['location:']],
        'status-save-refused-next' => [200, ['name="body"'], []],
        'status-edit-missing' => [404, [], ['location:']],
        'status-edit-missing-next' => [200, ['name="body"'], []],
        'status-create-signed' => [200, ['application/json', '"location"'], []],
        'status-delete-owner-next' => [200, ['idno-message-info'], ['idno-message-danger']],
        'reply-save-refused' => [400, ['name="body"', 'idno-message-danger'], ['location:']],
        'reply-save-refused-next' => [200, ['name="body"'], []],
        'reply-edit-missing' => [404, [], ['location:']],
        'reply-edit-missing-next' => [200, ['name="body"'], []],
        'reply-create-signed' => [200, ['application/json', '"location"'], []],
        'reply-delete-owner-next' => [200, ['idno-message-info'], ['idno-message-danger']],
        'cross-status-edit-photo' => [404, [], ['name="body"']],
        'cross-status-delete-photo' => [404, [], []],
        'status-form-prefill' => [200, ['https://example.org/answered'], ['<x-canary']],
        'cross-status-edit-photo-post' => [404, [], ['location:']],
        'cross-status-edit-photo-post-next' => [200, ['name="body"'], []],
        'cross-status-delete-photo-post' => [404, [], ['location:']],
        'cross-status-delete-photo-post-next' => [200, ['name="body"'], []],
        'status-delete-admin-next' => [200, ['idno-message-info'], ['idno-message-danger']],
        'reply-delete-admin-next' => [200, ['idno-message-info'], ['idno-message-danger']],
        'entry-save-refused' => [400, ['name="title"', 'idno-message-danger'], ['location:']],
        'entry-save-refused-next' => [200, ['name="title"'], []],
        'entry-edit-missing' => [404, [], ['location:']],
        'entry-edit-missing-next' => [200, ['name="title"'], []],
        'entry-create-signed' => [200, ['application/json', '"location"'], []],
        'photo-save-refused' => [400, ['name="title"', 'idno-message-danger'], ['location:']],
        'photo-save-refused-next' => [200, ['name="title"'], []],
        'photo-too-large-refused' => [400, ['name="title"', 'idno-message-danger'], ['location:']],
        'photo-too-large-refused-next' => [200, ['name="title"'], []],
        'photo-one-bad-file-refused' => [400, ['name="title"', 'idno-message-danger'], ['location:']],
        'photo-one-bad-file-refused-next' => [200, ['name="title"'], []],
        'photo-edit-missing' => [404, [], ['location:']],
        'photo-edit-missing-next' => [200, ['name="title"'], []],
        'photo-create-signed' => [200, ['application/json', '"location"'], []],
        'photo-delete-owner-next' => [200, ['idno-message-info'], ['idno-message-danger']],
        'media-save-refused' => [400, ['name="title"', 'idno-message-danger'], ['location:']],
        'media-save-refused-next' => [200, ['name="title"'], []],
        'media-edit-missing' => [404, [], ['location:']],
        'media-edit-missing-next' => [200, ['name="title"'], []],
        'media-create-signed' => [200, ['application/json', '"location"'], []],
        'media-delete-owner-next' => [200, ['idno-message-info'], ['idno-message-danger']],
        'cross-photo-edit-note' => [404, [], ['name="title"']],
        'cross-photo-delete-note' => [404, [], []],
        'cross-photo-edit-note-post' => [404, [], ['location:']],
        'cross-photo-edit-note-post-next' => [200, ['name="title"'], []],
        'cross-photo-delete-note-post' => [404, [], ['location:']],
        'cross-photo-delete-note-post-next' => [200, ['name="title"'], []],
        'photo-delete-admin-next' => [200, ['idno-message-info'], ['idno-message-danger']],
        'media-delete-admin-next' => [200, ['idno-message-info'], ['idno-message-danger']],
    ];

    /** The post of another type each segment's cross-type cases ask for: Bob's photo for the members at the status addresses, his note for the members at the photo addresses. */
    private const OTHER_TYPE = ['status' => '0000000000004000800000000000006a', 'photo' => '00000000000040008000000000000042'];

    /** A value a person can type that would be markup if a form printed it as it came. */
    private const HOSTILE = '"><x-canary a=\'1';

    /** The content type of each segment's posts, and the name of Bob's post of that type among the seeded paths (`PermalinkSiteCase`). */
    private const TYPES = [
        'status' => ['00000000000040008000000000000041', 'bob-public'],
        'reply' => ['00000000000040008000000000000061', 'bob-reply'],
        'entry' => ['00000000000040008000000000000062', 'bob-article'],
        'photo' => ['00000000000040008000000000000063', 'bob-photo'],
        'media' => ['00000000000040008000000000000064', 'bob-media'],
        'like' => ['00000000000040008000000000000065', 'bob-bookmark'],
        'checkin' => ['00000000000040008000000000000066', 'bob-checkin'],
        'event' => ['00000000000040008000000000000067', 'bob-event'],
        'rsvp' => ['00000000000040008000000000000068', 'bob-rsvp'],
    ];

    /** An id no post has. */
    private const MISSING = '0000000000004000800000000000fff1';

    /** The boundary of the multipart bodies the photo and media forms send. */
    private const BOUNDARY = '----idno-content-form-boundary';

    /** A picture of one pixel (PNG). */
    private const PIXEL = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==';

    /** The page the bookmark form is filled from, as another site serves it. */
    private const REMOTE = 'http://93.184.216.34/content-writes-bookmark';

    /** @var int the posts the scenario has made so far on this site (each is given its own fixed time) */
    private int $made = 0;

    /** @var array<string, array<string, string>> the labels of each post the scenario has made, by the case that made it */
    private array $posts = [];

    public static function tearDownAfterClass(): void
    {
        try {
            self::assertRecordedAnswersComplete();
        } finally {
            parent::tearDownAfterClass();
        }
    }

    protected function siteEnvironment(): array
    {
        return parent::siteEnvironment() + ['IDNO_TEST_REMOTE_STAND_IN' => '93.184.216.34:80'];
    }

    /** A small limit on one uploaded file, so that a photo too large is a file of a few kilobytes. */
    protected function siteIni(): array
    {
        return parent::siteIni() + ['upload_max_filesize' => '16K', 'post_max_size' => '8M'];
    }

    protected static function passes(): int
    {
        return 1;
    }

    /**
     * Catches: a moved form that publishes, saves a draft, refuses, edits, deletes or answers a signed request differently from the legacy page, or
     * leaves a different message or post behind for the page the browser loads next.
     */
    public function testWhatEachFormDoesForEachContentType(): void
    {
        $this->runScenario(fn (array $paths): array => $this->eachCase(self::CASES, fn (string $case, string $segment, string $action, ?string $next) => $this->doCase($case, $segment, $action, $next, $paths)));
    }

    /**
     * Catches: a moved form that lets a member the site lets read only, a visitor holding a form token of their own, or another member create, change or
     * delete a post (each case checks that nothing changed), that stops an administrator editing or deleting a member's post, that serves a post at the
     * addresses of another type differently, prints what the query fills in differently (or as markup), saves or publishes a draft differently, sends the
     * member somewhere other than `forward-to` names (and never off the site), or answers a script's or a JSON request differently.
     */
    public function testWhatTheFormsAnswerToOtherCallersAndOtherRequests(): void
    {
        $this->runScenario(function (array $paths): array {
            $this->seedReadOnlyMember();

            return $this->eachCase(self::MORE_CASES, fn (string $case, string $segment, string $action, ?string $next) => $this->doMoreCase($case, $segment, $action, $next, $paths));
        });
    }

    /**
     * Runs a scenario on the site, and again on a second site of its own when a capture is verified (the scenario changes the site); fails once, naming
     * every case that did not answer as recorded.
     *
     * @param \Closure(array<string, mixed>): list<string> $scenario the failures of its cases
     */
    private function runScenario(\Closure $scenario): void
    {
        $failures = $this->freshScenario($scenario);
        if (getenv('IDNO_TEST_CAPTURE_GOLDENS') === 'verify') {
            $this->tearDown();
            $this->setUp();
            $failures = [...$failures, ...$this->freshScenario($scenario)];
        }
        $this->assertSame([], $failures, implode("\n\n", $failures));
    }

    /**
     * @param \Closure(array<string, mixed>): list<string> $scenario
     *
     * @return list<string>
     */
    private function freshScenario(\Closure $scenario): array
    {
        $this->made = 0;
        $this->posts = [];
        $paths = $this->seedPermalinkContent();
        $this->site()->request('PUT', '/_test/remote/content-writes-bookmark', [], "<!doctype html><html><head><title>Bob's remote find</title></head><body><p>A page worth keeping.</p></body></html>");

        return $scenario($paths);
    }

    /**
     * Each case of a table; a case that does not answer as recorded is named in the list returned, and the others still run.
     *
     * @param array<string, array{string, string, ?string}>  $cases
     * @param \Closure(string, string, string, ?string): void $do
     *
     * @return list<string>
     */
    private function eachCase(array $cases, \Closure $do): array
    {
        $failures = [];
        foreach ($cases as $case => [$segment, $action, $next]) {
            try {
                $do($case, $segment, $action, $next);
            } catch (\PHPUnit\Framework\AssertionFailedError $e) {
                $failures[] = $case . ': ' . $e->getMessage();
            }
        }

        return $failures;
    }

    /** @param array<string, mixed> $paths */
    private function doCase(string $case, string $segment, string $action, ?string $next, array $paths): void
    {
        [$id, $name] = self::TYPES[$segment];
        if ($action === 'form-with-url') {
            $this->record($case, 'GET', '/' . $segment . '/edit/?url=' . rawurlencode(self::REMOTE), [], 'owner');

            return;
        }
        $address = match ($action) {
            'edit' => '/' . $segment . '/edit/' . $id,
            'missing' => '/' . $segment . '/edit/' . self::MISSING,
            'delete' => '/' . $segment . '/delete/' . $id,
            default => '/' . $segment . '/edit/',
        };
        [$headers, $body] = $this->filledForm($segment, $action);
        if ($action === 'signed') {
            $headers += self::signedHeadersFor('bob', $this->bobsKey(), $address);
        } else {
            $headers += $this->asViewer('owner');
        }
        if ($action === 'delete') {
            $headers['Referer'] = $this->baseUrl() . ltrim((string) $paths[$name], '/');
        }
        $response = $this->site()->request('POST', $address, $headers, $body);
        $labels = $this->settled($case, $action === 'edit' ? $id : null);
        $this->recordWithNext($case, $response, $next, $segment, 'owner', $labels);
        if ($action === 'missing' && isset($labels['id'])) {
            // the post the legacy page made of an address that names none is removed, so that no later page lists it
            $this->runInSite('return \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->delete("entities", ' . $this->literal($labels['id']) . ');');
        }
    }

    /** @param array<string, mixed> $paths */
    private function doMoreCase(string $case, string $segment, string $action, ?string $next, array $paths): void
    {
        [$id, $name] = self::TYPES[$segment];
        $other = self::OTHER_TYPE[$segment] ?? '';
        $referer = ['Referer' => $this->baseUrl() . ltrim((string) $paths[$name], '/')];
        $token = fn (string $viewer): array => ['__bTk' => $this->tokenOf($viewer)];
        if (in_array($action, ['cross-edit-get', 'cross-delete-get'], true)) {
            $this->record($case, 'GET', '/' . $segment . ($action === 'cross-edit-get' ? '/edit/' : '/delete/') . $other, [], 'owner');

            return;
        }
        if ($action === 'prefill') {
            $query = $segment === 'status'
                ? '?url=' . rawurlencode('https://example.org/answered' . self::HOSTILE) . '&body=' . rawurlencode('Bob starts' . self::HOSTILE) . '&tags=' . rawurlencode('#bob' . self::HOSTILE)
                : '?url=' . rawurlencode('https://example.org/event/5' . self::HOSTILE);
            $response = $this->record($case, 'GET', '/' . $segment . '/edit/' . $query, [], 'owner');
            $this->assertStringNotContainsString('<x-canary', $response->body, $case . ': what the query fills in is printed as text');

            return;
        }
        if (in_array($action, ['create-readonly', 'create-anonymous', 'edit-member', 'delete-member'], true)) {
            $viewer = match ($action) {
                'create-readonly' => 'readonly',
                'create-anonymous' => 'anonymous',
                default => 'member',
            };
            [$headers, $body] = match ($action) {
                'delete-member' => [$referer, $token('member')],
                default => $this->filledForm($segment, $action === 'edit-member' ? 'edit' : 'create', $viewer),
            };
            $address = match ($action) {
                'edit-member' => '/' . $segment . '/edit/' . $id,
                'delete-member' => '/' . $segment . '/delete/' . $id,
                default => '/' . $segment . '/edit/',
            };
            $before = $this->entitiesFingerprint();
            $response = $this->site()->request('POST', $address, $headers + $this->asViewer($viewer), $body);
            $this->assertSame($before, $this->entitiesFingerprint(), $case . ': nothing is created, changed or deleted');
            $this->recordLabelled($case, $response);

            return;
        }
        $viewer = str_ends_with($action, '-admin') ? 'admin' : 'owner';
        $headers = [];
        $body = [];
        $address = '/' . $segment . '/edit/';
        $stored = null;
        switch ($action) {
            case 'draft':
                [$headers, $body] = $this->filledForm($segment, 'draft');
                break;
            case 'draft-resave':
            case 'draft-publish':
                $stored = $this->posts['status-draft-start']['id'];
                $address .= $stored;
                [$headers, $body] = $this->filledForm($segment, 'edit');
                $body['publish_status'] = $action === 'draft-resave' ? 'draft' : 'published';
                break;
            case 'forward-same-site':
            case 'forward-off-site':
                [$headers, $body] = $this->filledForm($segment, 'create');
                $body['forward-to'] = $action === 'forward-same-site' ? $this->baseUrl() . 'content/all/' : 'https://evil.example/phish';
                break;
            case 'create-xhr':
                [$headers, $body] = $this->filledForm($segment, 'create');
                $headers['X-Requested-With'] = 'XMLHttpRequest';
                break;
            case 'create-json':
                [$headers, $body] = $this->filledForm($segment, 'create');
                $address .= '?_t=json';
                break;
            case 'edit-add-file':
                $stored = $id;
                $address .= $id;
                [$headers, $body] = $this->filledForm($segment, 'edit-add-file');
                break;
            case 'create-several':
                [$headers, $body] = $this->filledForm($segment, 'create-several');
                break;
            case 'edit-admin':
                $stored = $id;
                $address .= $id;
                [$headers, $body] = $this->filledForm($segment, 'edit', 'admin');
                break;
            case 'cross-edit-post':
                $stored = $other;
                $address .= $other;
                [$headers, $body] = $this->filledForm($segment, 'edit');
                break;
            case 'cross-delete-post':
                $address = '/' . $segment . '/delete/' . $other;
                [$headers, $body] = [['Referer' => $this->baseUrl()], $token('owner')];
                break;
            case 'delete-admin':
                $address = '/' . $segment . '/delete/' . $id;
                [$headers, $body] = [$referer, $token('admin')];
                break;
        }
        $owned = $action === 'edit-admin' ? $this->ownerOf($id) : null;
        $response = $this->site()->request('POST', $address, $headers + $this->asViewer($viewer), $body);
        if ($action === 'edit-admin') {
            $this->assertSame($owned, $this->ownerOf($id), $case . ': the post an administrator edits stays its member\'s');
        }
        if ($action === 'delete-admin') {
            $this->assertNull($this->ownerOf($id), $case . ': the administrator deleted the member\'s post');
        }
        if ($action === 'cross-delete-post') {
            // what the site holds afterwards does not depend on whether the post of another type was deleted: no later page lists it either way
            $this->runInSite('return \\Idno\\Core\\Idno::container()->get(\\Idno\\Storage\\RecordStore::class)->delete("entities", ' . $this->literal($other) . ');');
        }
        $labels = $this->settled($case, $stored);
        $this->recordWithNext($case, $response, $next, $segment, $viewer, $labels);
    }

    /**
     * Settles what a request did: a post it made gets its fixed time and its labels (returned, and kept for later answers); a post it changed gets its fixed
     * times back.
     *
     * @return array<string, string>
     */
    private function settled(string $case, ?string $changed): array
    {
        $labels = $this->settleNewPost();
        if ($labels !== []) {
            $this->posts[$case] = $labels;
        }
        if ($changed !== null) {
            $this->settleStoredPost($changed);
            // a file the request added to a stored post has a random id: it is given a label too
            $files = $this->runInSite('$r = \\Idno\\Core\\Idno::container()->get(\\Idno\\Storage\\RecordStore::class)->findById("entities", ' . $this->literal($changed) . ');'
                . ' preg_match_all("/(?<![0-9a-f])[0-9a-f]{24}(?:[0-9a-f]{8})?(?![0-9a-f])/", json_encode($r, JSON_UNESCAPED_SLASHES), $m);'
            . ' return array_values(array_filter(array_unique($m[0]), static fn (string $id): bool => !str_starts_with($id, "0000000000004000")));');
            $known = array_merge(...array_values(array_map('array_values', $this->posts)));
            $n = 0;
            foreach ((array) $files as $file) {
                if (!in_array($file, $known, true)) {
                    $this->posts[$case]['file-' . (++$n)] = $file;
                }
            }
        }

        return $labels;
    }

    /**
     * Records the answer, and the page the browser loads next when the case names one (the page the answer sends it to, else the form).
     *
     * @param array<string, string> $labels the labels of the post the request made, if it made one
     */
    private function recordWithNext(string $case, SiteResponse $response, ?string $next, string $segment, string $viewer, array $labels): void
    {
        $this->recordLabelled($case, $response);
        if ($next === null) {
            return;
        }
        $location = (string) $response->header('Location');
        $target = $location !== '' && str_starts_with($location, $this->baseUrl()) ? '/' . substr($location, strlen($this->baseUrl())) : '/' . $segment . '/edit/';
        if ($labels !== [] && isset($labels['before'])) {
            // the address the answer named was made before the post was given its fixed time: the page is asked at the address it has now
            $target = str_replace($labels['before'], $labels['after'], $this->baseUrl() . ltrim($target, '/'));
            $target = '/' . substr($target, strlen($this->baseUrl()));
        }
        $this->recordLabelled($next, $this->site()->request('GET', $target, $this->asViewer($viewer)));
    }

    /** The owner of a stored post, null when it is not there. */
    private function ownerOf(string $id): ?string
    {
        $owner = $this->runInSite('$r = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->findById("entities", ' . $this->literal($id) . '); return $r === null ? null : (string) ($r["owner"] ?? "");');

        return is_string($owner) ? $owner : null;
    }

    /**
     * Records an answer with the labels of every post the scenario has made in place of its id, uuid, slug, address and files (`{post-id:<case>}`, ...,
     * `{file-1:<case>}`, named after the case that made the post), and checks that none is left.
     */
    private function recordLabelled(string $case, SiteResponse $response): void
    {
        $swaps = [];
        foreach ($this->posts as $maker => $labels) {
            foreach ($labels as $what => $value) {
                if ($value === '') {
                    continue;
                }
                $label = '{' . match ($what) {
                    'before', 'after' => 'post-address',
                    'uuid' => 'post-uuid',
                    'id' => 'post-id',
                    'slug' => 'post-slug',
                    default => $what,
                } . ':' . $maker . '}';
                $swaps[$value] = $label;
                $swaps[str_replace('/', '\\/', $value)] = $label;
                // as a script writes it (`e('js')`): a dash is `\u002D`
                $swaps[str_replace(['-', '/'], ['\\u002D', '\\/'], $value)] = $label;
            }
        }
        // the longer first, so that an address is replaced before the slug or id it holds
        uksort($swaps, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $xhr = str_ends_with($case, '-xhr');
        $swap = static function (string $text) use ($swaps, $xhr): string {
            if ($xhr) {
                // the legacy router dates a script's answer with the time of the request
                $text = (string) preg_replace('/^(last-modified:).*$/mi', '$1 {the time of the request}', $text);
            }

            return strtr($text, $swaps);
        };
        $labelled = new SiteResponse($response->status, array_map($swap, $response->headers), $swap($response->body), array_map($swap, $response->lines));
        foreach ($this->posts as $maker => $labels) {
            $this->assertStringNotContainsString($labels['id'] ?? $labels['file-1'], $labelled->body . implode("\n", $labelled->lines), $case . ': the id of the post of ' . $maker . ' is replaced by its label everywhere');
        }
        if (array_key_exists($case, self::CHANGED)) {
            $this->assertAnsweredNow($case, $labelled);
        }
        $this->assertRecordedAnswer(self::GROUP, $case, $labelled);
    }

    /**
     * What a case listed in CHANGED answers now: its status, and text its answer must hold (and must not), by `EXPECTED`.
     */
    private function assertAnsweredNow(string $case, SiteResponse $response): void
    {
        [$status, $holds, $lacks] = self::EXPECTED[$case];
        $this->assertSame($status, $response->status, $case . ': ' . substr($response->body, 0, 300));
        // (the headers in lower case, as a recording writes them)
        $text = strtolower(implode("\n", $response->lines)) . "\n" . $response->body;
        foreach ($holds as $part) {
            $this->assertStringContainsString($part, $text, $case);
        }
        foreach ($lacks as $part) {
            $this->assertStringNotContainsString($part, $text, $case);
        }
    }

    /**
     * The post a request made, if any (the newest of Bob's posts that has no fixed time yet): given a fixed `created` and `updated`, and described for
     * its labels (empty when the request made none).
     *
     * @return array<string, string>
     */
    private function settleNewPost(): array
    {
        $this->made++;
        $found = $this->runInSite(str_replace('%N%', (string) $this->made, <<<'PHP'
        $store = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class);
        $bob = \Idno\Entities\User::getByHandle('bob');
        $records = $store->find('entities', \Idno\Storage\Criteria::fromLegacyArray(['owner' => $bob->getID()]), 1, 0);
        $record = $records[0] ?? null;
        $fixed = (int) strtotime('2026-04-01 12:00:00 UTC');
        if ($record === null || (int) $record['created'] < (int) strtotime('2026-05-01 00:00:00 UTC')) {
            return [];
        }
        $base = \Idno\Core\Idno::site()->config()->getDisplayURL();
        $slug = (string) ($record['slug'] ?? '');
        $before = $slug === '' ? '' : $base . date('Y', (int) $record['created']) . '/' . $slug;
        $record['created'] = $fixed + 60 * %N%;
        $record['updated'] = $fixed + 60 * %N%;
        $store->save('entities', $record);
        $labels = ['id' => (string) $record['_id'], 'uuid' => (string) ($record['uuid'] ?? '')];
        if ($slug !== '') {
            $labels += ['slug' => $slug, 'before' => $before, 'after' => $base . date('Y', $record['created']) . '/' . $slug];
        }
        // the ids of the files the post holds (a picture, a recording, a thumbnail): random, each given a label in order
        preg_match_all('/(?<![0-9a-f])[0-9a-f]{24}(?:[0-9a-f]{8})?(?![0-9a-f])/', json_encode($record, JSON_UNESCAPED_SLASHES), $ids);
        $n = 0;
        foreach (array_unique($ids[0]) as $fileId) {
            if ($fileId !== $labels['id'] && !str_starts_with($fileId, '0000000000004000')) {
                $labels['file-' . (++$n)] = $fileId;
            }
        }

        return $labels;
        PHP));
        $this->assertIsArray($found);

        return $found;
    }

    /** Puts back the fixed `updated` of one of Bob's seeded posts, which an edit has just stamped with the time. */
    private function settleStoredPost(string $id): void
    {
        $this->runInSite('$store = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class); $r = $store->findById("entities", ' . $this->literal($id) . ');'
            . ' if ($r === null) { return false; } $r["updated"] = (int) strtotime("2026-03-21 12:00:00 UTC");'
            // (a draft that is published is dated when it is published)
            . ' if ((int) ($r["created"] ?? 0) > (int) strtotime("2026-05-01 00:00:00 UTC")) { $r["created"] = (int) strtotime("2026-04-01 11:00:00 UTC"); }'
        . ' $store->save("entities", $r); return true;');
    }

    /**
     * The headers and body of a form of a content type, as the member fills it for an action.
     *
     * @return array{array<string, string>, string|array<string, string>}
     */
    private function filledForm(string $segment, string $action, string $viewer = 'owner'): array
    {
        $word = match ($action) {
            'create' => 'first',
            'edit-add-file' => 'retouched',
            'create-several' => 'second',
            'draft' => 'unfinished',
            'edit' => 'changed',
            'missing' => 'misaddressed',
            'signed' => 'scripted',
            default => '',
        };
        $fields = match (true) {
            in_array($action, ['refused', 'too-large', 'bad-file', 'delete'], true) => [],
            $action === 'at-note' => ['body' => '@carol thank you for the note', 'access' => 'PUBLIC'],
            default => match ($segment) {
                'status' => ['body' => 'Bob writes a ' . $word . ' note.', 'access' => 'PUBLIC'],
                'reply' => ['body' => 'Bob replies with a ' . $word . ' answer.', 'inreplyto' => 'https://example.org/post/9', 'access' => 'PUBLIC'],
                'entry' => ['title' => 'Bob writes a ' . $word . ' article', 'body' => '<p>Bob writes at length.</p>', 'access' => 'PUBLIC'],
                'photo' => ['title' => 'Bob takes a ' . $word . ' photo', 'body' => 'A caption.', 'access' => 'PUBLIC'],
                'media' => ['title' => 'Bob records a ' . $word . ' sound', 'body' => 'Bob talks.', 'access' => 'PUBLIC'],
                'like' => ['body' => 'https://example.org/bob-' . $word . '-find', 'title' => 'Bob finds a ' . $word . ' page', 'description' => 'Worth reading.', 'access' => 'PUBLIC'],
                'checkin' => ['placename' => 'The ' . ucfirst($word) . ' Cafe', 'lat' => '51.5033', 'long' => '-0.1195', 'body' => 'Coffee.', 'access' => 'PUBLIC'],
                'event' => ['title' => 'Bob plans a ' . $word . ' party', 'body' => 'A party.', 'location' => 'Bob\'s house', 'starttime' => '2026-06-01 18:00', 'endtime' => '2026-06-01 20:00', 'timezone' => 'UTC', 'access' => 'PUBLIC'],
                'rsvp' => ['rsvp' => 'yes', 'body' => 'Bob will come to a ' . $word . ' party.', 'inreplyto' => 'https://example.org/event/9', 'access' => 'PUBLIC'],
            },
        };
        if ($action === 'draft') {
            $fields['publish_status'] = 'draft';
        }
        if (!in_array($action, ['signed'], true)) {
            $fields = ['__bTk' => $this->tokenOf($viewer)] + $fields;
        }
        $files = [];
        if ($segment === 'photo' && in_array($action, ['create', 'draft', 'missing', 'signed'], true)) {
            $files[] = ['photo[]', 'pixel.png', 'image/png', (string) base64_decode(self::PIXEL)];
        } elseif ($segment === 'photo' && $action === 'edit-add-file') {
            $files[] = ['photo[]', 'another.png', 'image/png', (string) base64_decode(self::PIXEL)];
        } elseif ($segment === 'photo' && $action === 'create-several') {
            $files[] = ['photo[]', 'one.png', 'image/png', (string) base64_decode(self::PIXEL)];
            $files[] = ['photo[]', 'two.png', 'image/png', (string) base64_decode(self::PIXEL)];
        } elseif ($segment === 'photo' && $action === 'too-large') {
            $files[] = ['photo[]', 'large.png', 'image/png', (string) base64_decode(self::PIXEL) . str_repeat("\0", 40000)];
        } elseif ($segment === 'photo' && $action === 'bad-file') {
            $files[] = ['photo[]', 'pixel.png', 'image/png', (string) base64_decode(self::PIXEL)];
            $files[] = ['photo[]', 'notes.txt', 'text/plain', 'Not a picture.'];
        } elseif ($segment === 'media' && in_array($action, ['create', 'missing', 'signed'], true)) {
            $files[] = ['media', 'sound.mp3', 'audio/mpeg', 'ID3 a sound of a few bytes'];
        }
        if ($segment === 'photo' || $segment === 'media') {
            return self::multipart($fields, $files);
        }

        return [[], $fields];
    }

    /**
     * A multipart body as the photo and media forms post it, and the header that says so.
     *
     * @param array<string, string>                 $fields
     * @param list<array{string, string, string, string}> $files name, file name, type, bytes
     *
     * @return array{array<string, string>, string}
     */
    private static function multipart(array $fields, array $files): array
    {
        $body = '';
        foreach ($fields as $name => $value) {
            $body .= '--' . self::BOUNDARY . "\r\nContent-Disposition: form-data; name=\"" . $name . "\"\r\n\r\n" . $value . "\r\n";
        }
        foreach ($files as [$name, $file, $type, $bytes]) {
            $body .= '--' . self::BOUNDARY . "\r\nContent-Disposition: form-data; name=\"" . $name . '"; filename="' . $file . "\"\r\nContent-Type: " . $type . "\r\n\r\n" . $bytes . "\r\n";
        }
        $body .= '--' . self::BOUNDARY . "--\r\n";

        return [['Content-Type' => 'multipart/form-data; boundary=' . self::BOUNDARY], $body];
    }
}
