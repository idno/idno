<?php

declare(strict_types=1);

namespace IdnoPlugins\Moderation\Entities {

    /**
     * One line of the moderation log: who did what, to which case and member, and when ('created'). Administrators only.
     *
     * actor_uuid, actor_name   The administrator (or the reporter, for 'report'): the record id (the field's name is 1.9's) and the name then
     * action                   'report', 'dismiss', 'remove', 'ban', 'reopen', 'restore', 'delete', 'unban', 'note'
     * case_id, subject_uuid, subject_name, detail   The case, the member (record id) it is about and their name, and a word of detail
     * at                       When, with fractions of a second, to keep the order within one second
     */
    #[\Idno\Storage\Attribute\AsEntity('moderation_log_entry')]
    #[\Idno\Storage\Attribute\IndexedField('case_id')]
    final class LogEntry extends Record
    {
    }

}
