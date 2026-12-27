<?php

declare(strict_types=1);

namespace IdnoPlugins\Moderation\Entities {

    /**
     * One reported thing (a post, a comment or a member) and what was done about it. A case collects every report made about the thing while it is open;
     * once resolved it is the record, and a later report opens a new case.
     *
     * The field names are the ones Idno 1.9 stored (a 1.9 site's cases are these records, converted by `idno:upgrade`); where a name says `uuid` or
     * `url` the value is now a record id or a comment's id.
     *
     * target_type      'post', 'comment' or 'profile'
     * target_uuid      Record id of the post, of the comment's post, or of the member
     * target_local     For a comment: its id (the key it is stored under on the post)
     * target_key       sha1 of the three above, for lookups (keyFor())
     * subject_uuid     Record id of the member the case is about ('' for a commenter from another site)
     * subject_name, subject_url   Their name and address when the case was opened
     * snapshot         What was reported, as it was: title, text, url, author_name, author_url, time, hash
     * status           'open' or 'resolved'
     * outcome          '' while open; 'dismissed', 'removed', 'banned', 'restored', 'ban_lifted'
     * reasons          slug => number of reports that gave it
     * urgent           Whether any report gave an urgent reason
     * report_count, first_reported, last_reported
     * resolved_at, resolved_by    When, and the record id of the administrator (resolved_by_name: their name then)
     * notes            List of ['time', 'by', 'by_name', 'text']: private to administrators; `by` is the administrator's record id
     * revision         Goes up with every change; an action must name the revision it saw
     * content_removed, content_deleted, banned_here, hid_all   What the actions did
     * kept_comment     A removed comment: ['subtype', 'local' (the key it was stored under: its id, or the address an upgraded comment keeps), 'annotation' (with 'owner_id', its author, when a member of this site)]
     * reviewed_mailed  The reporters who have been told the outcome: sha1(the reporter's record id) => 'action' or 'none'
     */
    #[\Idno\Storage\Attribute\AsEntity('moderation_case')]
    #[\Idno\Storage\Attribute\IndexedField('target_key')]
    final class ModerationCase extends Record
    {
        const OPEN = 'open';
        const RESOLVED = 'resolved';

        /**
         * The key that says two reports are about one thing. The upgrade makes the same key again from a converted case
         * (`Idno\Upgrade\References\ModerationCases`): a test holds the two together.
         *
         * @param  string $type  What was reported: `post`, `comment` or `profile`
         * @param  string $id    The record id of the post, of the comment's post, or of the member
         * @param  string $local For a comment, its id (the key it is stored under on the post); empty for anything else
         * @return string The sha1 hash of the three, the case's `target_key`
         */
        public static function keyFor($type, $id, $local = '')
        {
            return sha1($type . "\n" . $id . "\n" . $local);
        }

        /**
         * Whether the case is still open, so a new report about the same thing joins it.
         *
         * @return bool True while the case's status is `open`
         */
        public function isOpen()
        {
            return $this->status === self::OPEN;
        }

        /**
         * The address of the case's page in the moderation admin.
         *
         * @return string The full address
         */
        public function getAdminURL()
        {
            return \Idno\Core\Idno::site()->config()->getDisplayURL() . 'admin/moderation/case/' . ((string) $this->getID());
        }
    }

}
