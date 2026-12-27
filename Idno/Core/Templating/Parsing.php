<?php

namespace Idno\Core\Templating {

    use Idno\Entities\User;

    /**
     * Turns plain text into linked text for display: web addresses, hashtags and @mentions become links. The links are made
     * in the text of the HTML only, never inside a tag, a comment, an existing link, or a script, style or textarea.
     * Used by `DefaultTemplate`.
     */
    trait Parsing
    {


        /**
         * Automatically links URLs embedded in a piece of text. Trailing punctuation (a full stop, a comma, an unmatched
         * closing bracket) is left outside the link. Links to other sites open in a new tab. The link text is the address,
         * shortened to 100 characters.
         *
         * @param  string $text The text, with or without HTML, to link web addresses in
         * @param  string $code Optionally, code to inject into the anchor tag (eg to add classes). '%URL%' is replaced with the URL. Default: blank.
         * @param  bool $wbr Optionally, inject <wbr /> tag. Default: true.
         * @return string The text with each web address made a link
         */
        function parseURLs($text, $code = '', $wbr = true)
        {
            $r = static::mapText(
                $text, function ($text) use ($code, $wbr) {
                    return preg_replace_callback(
                        '/(?<!=)(?<!["\'])((ht|f)tps?:\/\/[^\s<>"\']+)/i', function ($matches) use ($code, $wbr) {
                            $url  = $matches[1];
                            $punc = '';

                            while ($url) {
                                $last = substr($url, -1, 1);
                                if (strstr('.!?,;:(', $last)
                                // strip ) if there isn't a matching ( earlier in the url
                                || ($last === ')' && !strstr($url, '('))
                                ) {
                                    $punc = $last . $punc;
                                    $url  = substr($url, 0, -1);
                                } else {
                                    break; // found a non-punctuation character
                                }
                            }

                            $result = "<a href=\"" . $url ."\"";
                            if (!\Idno\Common\Entity::isLocalAddress($url)) {
                                $result .= " target=\"_blank\" ";
                            }
                            if ($code) {
                                $result .= ' ' . str_replace("%URL%", $url, $code);
                            }
                            $result .= ">";
                            if ($wbr) {
                                $result .= preg_replace('/([\/=]+)/', '${1}<wbr />', static::sampleTextChars($url, 100));
                            } else {
                                $result .= preg_replace('/([\/=]+)/', '${1}', static::sampleTextChars($url, 100));
                            }
                            $result .= "</a>$punc";

                            return $result;

                        }, $text
                    );
                }
            );

            return $r;
        }

        /**
         * Link any hashtags in the text to this site's tag page (`tag/example`). A tag that is only one to three digits, or
         * six hexadecimal characters (a colour code), is left as it is. Character entities such as `&auml;` are decoded, except
         * those for `< > & " ' and a backtick`, which stay as they were.
         *
         * @param  string $text The text, with or without HTML, to link hashtags in
         * @return string The text with each hashtag made a link
         */
        function parseHashtags($text)
        {
            $r = static::mapText(
                $text, function ($text) {
                    // decode &auml; to ä, but keep every entity of < > & " ' and ` (in any spelling) as it is
                    $text = preg_replace_callback(
                        '/&(?:#[0-9]+|#[xX][0-9a-fA-F]+|[a-zA-Z][a-zA-Z0-9]*);/', function ($entity) {
                            $decoded = html_entity_decode($entity[0], ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401, 'UTF-8');

                            return strpbrk($decoded, '<>&"\'`') === false ? $decoded : $entity[0];
                        }, $text
                    );

                    return preg_replace_callback(
                        '/(?<=^|[\>\s\n])(\#[\p{L}0-9\_]+)/u', function ($matches) {
                            $url = $matches[1];
                            $tag = str_replace('#', '', $matches[1]);

                            if (preg_match('/\#[0-9]{1,3}$/', $matches[1])) {
                                return $matches[1];
                            }

                            if (preg_match('/\#[A-Fa-f0-9]{6}$/', $matches[1])) {
                                return $matches[1];
                            }

                            return '<a href="' . \Idno\Core\Idno::site()->config()->getDisplayURL() . 'tag/' . urlencode($tag) . '" class="p-category" rel="tag">' . $url . '</a>';
                        }, $text
                    );
                }
            );

            return $r;
        }

        /**
         * Change @user links into active users. With no $in_reply_to a name that belongs to a member of this site links to the
         * member's profile, and any other is left as text. With one address (or a list of exactly one) the mention links to that
         * person on Twitter or GitHub if the address is on those sites, and otherwise to whatever a listener of the
         * `template/parseusers` event returns (the mention as text when none does). With a list of several addresses the text is
         * returned unchanged, because the mention could belong to any of them.
         *
         * @param  string       $text        The text to parse
         * @param  string|array $in_reply_to If specified, the function will make a (hopefully) sensible guess as to where the user is located
         * @return string The text with the mentions linked where they could be
         */
        function parseUsers($text, $in_reply_to = null)
        {

            $usermatch_regex = '/(?<=^|[\>\s\n\.])(\@[\w0-9\_]+)/i';
            $r = $text;

            if (!empty($in_reply_to)) {

                // TODO: do this in a more pluggable way

                // It is only safe to make assumptions on @users if only one reply to is given
                if (!is_array($in_reply_to) || (is_array($in_reply_to) && count($in_reply_to) == 1)) {

                    if (is_array($in_reply_to)) {
                        $in_reply_to = $in_reply_to[0];
                    }

                    $r = static::mapText(
                        $text, function ($text) use ($usermatch_regex, $in_reply_to) {
                            return preg_replace_callback(
                                $usermatch_regex, function ($matches) use ($in_reply_to) {
                                    $url = $matches[1];

                                    // Find and replace twitter
                                    if (strpos($in_reply_to, 'twitter.com') !== false) {
                                        return '<a href="https://twitter.com/' . urlencode(ltrim($matches[1], '@')) . '" target="_blank">' . $url . '</a>';
                                        // Activate github
                                    } else if (strpos($in_reply_to, 'github.com') !== false) {
                                        return '<a href="https://github.com/' . urlencode(ltrim($matches[1], '@')) . '" target="_blank">' . $url . '</a>';
                                    } else {
                                        return \Idno\Core\Idno::site()->events()->triggerEvent(
                                            "template/parseusers", [
                                            'in_reply_to' => $in_reply_to,
                                            'in_reply_to_domain' => parse_url($in_reply_to, PHP_URL_HOST),
                                            'username' => ltrim($matches[1], '@'),
                                            'match' => $url
                                            ], $url
                                        );
                                    }
                                }, $text
                            );
                        }
                    );

                }

            } else {
                // No in-reply, so we assume a local user
                $r = static::mapText(
                    $text, function ($text) use ($usermatch_regex) {
                        return preg_replace_callback(
                            $usermatch_regex, function ($matches) {
                                $url = $matches[1];

                                $username = ltrim($matches[1], '@');

                                if ($user = User::getByHandle($username)) {
                                    return '<a href="' . \Idno\Core\Idno::site()->config()->url . 'profile/' . urlencode($username) . '" >' . $url . '</a>';
                                } else {
                                    return $url;
                                }

                            }, $text
                        );
                    }
                );
            }

            return $r;
        }

        /**
         * Applies a function to the TEXT of a piece of HTML and leaves the rest as it is: the inside of a tag (an attribute value
         * can hold an address, a hashtag or a mention that is not to be linked, and a link made there would end the attribute), a
         * comment, an element that already is a link (<a>), and the contents of <script>, <style> and <textarea>. A quote starts a
         * quoted attribute value only straight after an equals sign (and white space), as in HTML. Plain text
         * (no tags) is all text. Markup that is cut short (a tag that is never closed) is left from there on.
         *
         * @param  string   $html     The HTML or plain text to work on
         * @param  callable $function Gets a piece of text, returns it changed
         * @return string The HTML with the function's results in place of its text
         */
        private static function mapText($html, callable $function)
        {
            $html   = (string)$html;
            $result = '';
            $length = strlen($html);
            $start  = 0;    // where the text that is not yet handled begins
            $pos    = 0;
            $links  = 0;
            $flush  = function ($end) use (&$html, &$result, &$start, &$links, $function) {
                $text    = substr($html, $start, $end - $start);
                $result .= $links > 0 || $text === '' ? $text : (string)$function($text);
            };
            while (($pos = strpos($html, '<', $pos)) !== false) {
                if (substr($html, $pos, 4) == '<!--') {
                    $flush($pos);
                    $end     = strpos($html, '-->', $pos + 4);
                    $end     = $end === false ? $length : $end + 3;
                    $result .= substr($html, $pos, $end - $pos);
                    $start   = $pos = $end;
                } else if (preg_match('/\G<(\/?)([a-zA-Z][a-zA-Z0-9:-]*)((?:=\s*"[^"]*"|=\s*\'[^\']*\'|=(?!\s*["\'])|[^>=])*+)>/', $html, $tag, 0, $pos)) {
                    $flush($pos);
                    $name    = strtolower($tag[2]);
                    $result .= $tag[0];
                    $start   = $pos = $pos + strlen($tag[0]);
                    if ($name == 'a') {
                        $links = $tag[1] == '/' ? max(0, $links - 1) : $links + 1;
                    } else if ($tag[1] == '' && in_array($name, ['script', 'style', 'textarea'])) {
                        // Its contents are not text: leave everything up to its end tag
                        // (an end tag is the element's name followed by white space, a slash or a greater-than sign)
                        $end     = preg_match('/<\/' . $name . '(?=[\s\/>])/i', $html, $close, PREG_OFFSET_CAPTURE, $pos) ? $close[0][1] : $length;
                        $result .= substr($html, $pos, $end - $pos);
                        $start   = $pos = $end;
                    }
                } else if (preg_match('/\G<[a-zA-Z\/!?]/', $html, $unfinished, 0, $pos)) {
                    // A tag that does not end: what is left is inside it
                    $flush($pos);
                    $result .= substr($html, $pos);
                    $start   = $pos = $length;
                } else {
                    // A less-than sign that starts no tag is text
                    $pos++;
                }
            }
            $flush($length);

            return $result;
        }


    }
}
