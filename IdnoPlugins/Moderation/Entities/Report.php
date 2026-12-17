<?php

declare(strict_types=1);

namespace IdnoPlugins\Moderation\Entities {

    /**
     * One member's report on a case.
     *
     * case_id        The id of the case
     * reporter_uuid  The record id of the member who reported (the field's name is 1.9's); reporter_name is their name at the time
     * reason         Slug of the reason given (the latest, if they reported again)
     * description    Their context: plain text, at most Service\Text::DESCRIPTION_LENGTH characters
     * entries        Every time they reported this while the case was open: ['time', 'reason', 'description']
     */
    #[\Idno\Storage\Attribute\AsEntity('moderation_report')]
    #[\Idno\Storage\Attribute\IndexedField('case_id')]
    final class Report extends Record
    {
        /** A report is about whoever its case is about. */
        public function isHiddenFromExportBy(string $administratorId): bool
        {
            $db = \Idno\Core\Idno::site()->db();
            $before = $db->setIgnoreAccess(true);
            try {
                $case = ModerationCase::getByID((string) $this->case_id);
            } finally {
                $db->setIgnoreAccess($before);
            }

            return $case instanceof ModerationCase && $case->isHiddenFromExportBy($administratorId);
        }
    }

}
