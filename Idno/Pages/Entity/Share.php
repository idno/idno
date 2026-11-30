<?php

    /*
     * Idno share page
     */

namespace Idno\Pages\Entity {

    /**
     * Idno share screen
     */
    class Share extends \Idno\Common\Page
    {

        function getContent()
        {
            $this->gatekeeper();

            $url   = $this->getInput('share_url', $this->getInput('url'));
            $title = $this->getInput('share_title', $this->getInput('title'));
            $type  = $this->getInput('share_type');
            $syndicatedto = [];

            // remove cruft added by mobile apps
            if (preg_match('~\b(?:f|ht)tps?://[^\s]+\b~i', $url, $matches)) {
                $url = $matches[0];
            }

            $event = new \Idno\Core\Event();
            $event->setResponse($url);
            \Idno\Core\Idno::site()->events()->dispatch('url/shorten', $event);
            $short_url = $event->response();

            if (!$type || !\Idno\Common\ContentType::getRegisteredForIndieWebPostType($type)) {
                $share_type = 'note';

                // Probe to see if this is something we can MF2 parse, before we do
                $headers = [];
                if ($head = \Idno\Core\Webservice::safeSend('head', $url)) {
                    $headers = http_parse_headers($head['header']);
                }

                // In cases where there's a 30x redirect, it is possible to get multiple content type headers, for now let's assume the final destination is valid. (#1596)
                if (isset($headers['Content-Type']) && is_array($headers['Content-Type'])) {
                    $headers['Content-Type'] = end($headers['Content-Type']);
                }

                // Only MF2 Parse supported types
                if (isset($headers['Content-Type']) && preg_match('/text\/(html|plain)+/', $headers['Content-Type'])) {

                    if ($response = \Idno\Core\Webservice::safeSend('get', $url)) {
                        if ($mf2 = \Idno\Core\Webmention::parseContent($response['content'])) {
                            if (!empty($mf2['items'])) {
                                foreach ($mf2['items'] as $item) {
                                    if (!empty($item['type'])) {
                                        if (in_array('h-entry', $item['type'])) {
                                            $share_type = 'reply';
                                        }
                                        if (in_array('h-event', $item['type'])) {
                                            $share_type = 'rsvp';
                                        }
                                    }
                                }
                            }
                        }

                        $syndicatedto = \Idno\Core\Webmention::addSyndicatedReplyTargets($url, $syndicatedto, $response);
                    }
                }
            } else {
                $share_type = $type;
            }

            $content_type = \Idno\Common\ContentType::getRegisteredForIndieWebPostType($share_type);

            $hide_nav = false;
            if ($this->getInput('via') == 'ff_social') {
                $hide_nav = true;
            }

            if (!empty($content_type)) {

                // What the form is filled with: given to the content type's own edit page, or, for a content type whose form is the site's own (its
                // address registered with addContentEditRoute() and addContentDeleteRoute()), carried in the address of the form the member is sent to
                $inputs = [];
                if ($share_type == 'note' /*&& !substr_count($url, 'twitter.com')*/) {
                    $inputs['body'] = $title . ' ' . $short_url;
                } else {
                    $inputs['short-url'] = $short_url;
                    $inputs['url'] = $url;
                    $inputs['syndicatedto'] = $syndicatedto;

                    // prefill the @-name of the person we're replying to
                    $atusers = [];
                    foreach (array_merge((array) $url, (array) $syndicatedto) as $tweeturl) {
                        if (strstr($tweeturl, 'twitter.com') !== false) {
                            if (preg_match("|https?://([a-z]+\.)?twitter\.com/(#!/)?@?([^/]*)|", $tweeturl, $matches) && !empty($matches[3])) {
                                $atusers[] = '@' . $matches[3];
                            }
                            if (preg_match_all("|@([^\s^\)]+)|", $title, $matches)) {
                                $atusers = array_merge($atusers, $matches[0]);
                            }
                        }
                    }

                    if ($atusers) {
                        // See if one of your registered twitter handles is present, if so remove it.
                        $user = \Idno\Core\Idno::site()->session()->currentUser();
                        if (!empty($user->twitter) && is_array($user->twitter)) {
                            $me = [];
                            foreach ($user->twitter as $k => $v) {
                                $me[] = '@' . $k;
                            }
                            $atusers = array_diff($atusers, $me);
                        }
                    }

                    if ($atusers) {
                        $atusers = array_unique($atusers);
                        $inputs['body'] = implode(' ', $atusers) . ' ';
                    }
                }
                $inputs['hidenav'] = $hide_nav;
                $inputs['sharing'] = true;
                $inputs['share_type'] = $share_type;

                if ($page = \Idno\Core\Idno::site()->getPageHandler($content_type->getEditURL())) {
                    foreach ($inputs as $name => $value) {
                        $page->setInput($name, $value);
                    }
                    $page->get();
                } else if (\Idno\Core\PageHandler::handlerFor(\Idno\Core\Idno::site()->routes(), (string) parse_url($content_type->getEditURL(), PHP_URL_PATH)) === \Idno\Legacy\Placeholder\ContentEdit::class) {
                    // only what the form reads (its words, the address replied to, and the address shared, which puts the cursor in the form)
                    $query = array_intersect_key($inputs, array_flip(['body', 'url']));
                    if ((string) $this->getInput('share_url') !== '') {
                        $query['share_url'] = (string) $this->getInput('share_url');
                    }
                    $query += ['hidenav' => $hide_nav ? 1 : '', 'sharing' => 1, 'share_type' => $share_type];
                    $this->forward($content_type->getEditURL() . '?' . http_build_query($query));
                }
            } else {
                $t    = \Idno\Core\Idno::site()->template();
                $body = $t->__(array('share_type' => $share_type, 'content_type' => $content_type, 'sharing' => true))->draw('entity/share');
                $t->__(array('title' => 'Share', 'body' => $body, 'hidenav' => $hide_nav))->drawPage();
            }
        }

    }
}

