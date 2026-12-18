<?php

declare(strict_types=1);

namespace Idno\Translation;

/**
 * Brings a locale's catalogue in step with the template: every string of the code is there (new ones empty), what the code no
 * longer has is gone, and what a translator wrote stays: the translation, their comments, their flags, the header's own lines and the
 * review mark. The header's language, encoding and plural rule are the ones the site reads.
 */
final class CatalogueMerge
{
    /** The review state a new catalogue starts in: nobody who reads the language has checked it. */
    public const REVIEW_MACHINE = 'machine';

    /** The review state of a catalogue that someone who reads the language has checked. */
    public const REVIEW_REVIEWED = 'reviewed';

    /**
     * The strings of the catalogue that carry a translation the merge would drop, because the template no longer has them (the English
     * changed or went away).
     *
     * @return list<string> their msgids
     */
    public function dropped(PoFile $template, ?PoFile $existing): array
    {
        $wanted = [];
        foreach ($template->entries as $entry) {
            $wanted[$entry->msgid . "\0" . ($entry->msgidPlural ?? '')] = true;
        }
        $dropped = [];
        foreach ($existing?->entries ?? [] as $entry) {
            if ($entry->msgid !== '' && array_filter($entry->translations, static fn (string $text): bool => $text !== '') !== [] && !isset($wanted[$entry->msgid . "\0" . ($entry->msgidPlural ?? '')])) {
                $dropped[] = $entry->msgid;
            }
        }

        return $dropped;
    }

    /**
     * Builds the catalogue for $locale: the template's strings in the template's order, each with the translation,
     * translator comments and flags $existing already had for it, and an empty translation for a string it did not have.
     * Only the `php-format` flag follows the template. Entries with a context are not carried over.
     * The result's review state is `reviewed` only when $existing said so, otherwise `machine`.
     *
     * @param PoFile|null $existing the catalogue on disk, or null when the locale has none yet
     */
    public function merge(PoFile $template, ?PoFile $existing, string $locale): PoFile
    {
        $known = [];
        foreach ($existing?->entries ?? [] as $entry) {
            if ($entry->context === null && $entry->msgid !== '') {
                $known[$entry->msgid . "\0" . ($entry->msgidPlural ?? '')] ??= $entry;
            }
        }
        $forms = PluralRules::count($locale);

        $entries = [];
        foreach ($template->entries as $source) {
            if ($source->context !== null || $source->msgid === '') {
                continue;
            }
            $before = $known[$source->msgid . "\0" . ($source->msgidPlural ?? '')] ?? null;
            $translations = $before?->translations ?? ($source->msgidPlural === null ? [''] : array_fill(0, $forms, ''));
            $flags = array_values(array_unique(array_merge(
                array_values(array_filter($before?->flags ?? [], static fn (string $flag): bool => $flag !== 'php-format')),
                array_values(array_filter($source->flags, static fn (string $flag): bool => $flag === 'php-format')),
            )));
            $entries[] = new PoEntry($source->msgid, $source->msgidPlural, $translations, null, $flags, $source->references, $source->extractedComments, $before?->translatorComments ?? []);
        }

        $review = $existing?->headers['X-Idno-Review'] ?? '';
        $headers = $existing?->headers ?? [
            'Project-Id-Version' => $template->headers['Project-Id-Version'] ?? '',
            'PO-Revision-Date' => '',
            'Last-Translator' => '',
            'Language-Team' => '',
            'MIME-Version' => '1.0',
            'Content-Transfer-Encoding' => '8bit',
        ];
        if (isset($template->headers['POT-Creation-Date'])) {
            $headers['POT-Creation-Date'] = $template->headers['POT-Creation-Date'];
        }
        $headers['Language'] = $locale;
        $headers['Content-Type'] = 'text/plain; charset=UTF-8';
        $headers['Plural-Forms'] = PluralRules::header($locale);
        $headers['X-Idno-Review'] = $review === self::REVIEW_REVIEWED ? self::REVIEW_REVIEWED : self::REVIEW_MACHINE;

        return new PoFile($headers, $entries, $existing?->headerComments ?? []);
    }
}
