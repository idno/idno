<?php


namespace Idno\Core\Templating {

    /**
     * Short plain-text excerpts of longer text, for summaries and descriptions. Used by `DefaultTemplate`.
     */
    trait SampleText
    {

        /**
         * Given HTML text, attempts to return text from the first $paras paragraphs. The paragraphs are joined with no
         * separator. The text must contain at least that many `<p>` elements: asking for more than it has is an error.
         *
         * @param  string $html_text HTML containing `<p>` elements
         * @param  int $paras     Number of paragraphs to return; defaults to 1
         * @return string The text of those paragraphs, without tags
         */
        function sampleParagraph($html_text, $paras = 1)
        {
            $sample = '';
            $dom    = new \DOMDocument;
            $dom->loadHTML($html_text);
            if ($p = $dom->getElementsByTagName('p')) {
                for ($i = 0; $i < $paras; $i++) {
                    $sample .= $p->item($i)->textContent;
                }
            }

            return $sample;
        }

        /**
         * Returns a snippet of plain text: the text with tags removed, cut to the first $words words, with ` ...` added when
         * something was cut.
         *
         * @param  string $text  The text to take a snippet of; may contain tags
         * @param  int $words    Most words to keep
         * @return string The first words of the text without tags, followed by ` ...` when the text was cut
         */
        function sampleText($text, $words = 32)
        {
            $formatted_text = trim(strip_tags($text));
            $formatted_text = explode(' ', $formatted_text);
            $formatted_text = array_slice($formatted_text, 0, $words);
            $formatted_text = implode(' ', $formatted_text);
            if (strlen($formatted_text) < strlen($text)) {
                $formatted_text .= ' ...';
            }
            return $formatted_text;
        }

        /**
         * Return a snippet of plain text based on a number of characters: tags removed, cut at the last space before $chars
         * characters (or at $chars when there is no space), with $dots added when something was cut. Text that is already
         * short enough comes back without tags and without $dots.
         *
         * @param  string $text  The text to take a snippet of; may contain tags
         * @param  int    $chars Most characters to keep
         * @param  string $dots  What to add after a cut
         * @return string The text without tags, cut to the character limit with $dots added; the whole text when it is short enough
         */
        function sampleTextChars($text, $chars = 250, $dots = '...')
        {
            $text = trim(strip_tags($text));
            $length = strlen($text);

            // Short circuit if number of text is less than max chars
            if ($length <= $chars) {
                return $text;
            }

            $formatted_text = substr($text, 0, $chars);
            $space = strrpos($formatted_text, ' ', 0);

            // No space, don't crop
            if ($space === false) {
                $space = $chars;
            }

            $formatted_text = trim(substr($formatted_text, 0, $space));

            if ($length != strlen($formatted_text)) {
                $formatted_text .= $dots;
            }

            return $formatted_text;
        }

    }
}