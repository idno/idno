<?php

namespace IdnoPlugins\Like {

    use IdnoPlugins\Like\Service\PageTitles;

    /**
     * A bookmark: a saved link to a page, with its title and a note of your own. The same class holds likes and reposts.
     *
     * The stored fields that matter are `body` (the address of the page, always an http or https one),
     * `pageTitle` (the page's title, fetched when the member leaves it empty), `description` (the
     * member's note, as HTML), `tags`, and one of `bookmarkof`, `likeof` or `repostof` (the same address,
     * which says what kind of link it is; a post with none of them is a bookmark). When the address
     * belongs to a post on this site, `object_context_id` holds that post's record id.
     *
     * Other servers get it as a note with the member's note and a link named by the page title. It is
     * not written to AT Protocol.
     */
    #[\Idno\Storage\Attribute\AsEntity('like')]
    class Like extends \Idno\Common\Entity
    {

        /**
         * The title of the page, or the stored address when the page has no title.
         *
         * @return string The page title, or the body with its tags stripped
         */
        function getTitle()
        {
            if (!empty($this->pageTitle)) {
                return $this->pageTitle;
            }
            return strip_tags($this->body);
        }

        /**
         * The address followed by the member's note, as the post's text.
         *
         * @return string The address, then the note when there is one
         */
        function getDescription()
        {
            $body = $this->body;
            if (!empty($this->description)) {
                $body .= ' ' . $this->description;
            }
            return $body;
        }

        /**
         * The address of the post: an address set on it, its canonical one, or `/bookmark/<id>/<title>` on this site.
         *
         * @return string The address of the post
         */
        function getURL()
        {
            // If we have a URL override, use it
            if (!empty($this->url)) {
                return $this->url;
            }

            if (!empty($this->canonical)) {
                return $this->canonical;
            }
            if (!($this->getSlug()) && ($this->getID())) {
                return \Idno\Core\Idno::site()->config()->url . 'bookmark/' . $this->getID() . '/' . $this->getPrettyURLTitle();
            } else {
                return parent::getURL();
            }
        }

        /**
         * Like objects have type 'bookmark'
         * @return 'bookmark' The object type of a like, repost or bookmark
         */
        function getActivityStreamsObjectType()
        {
            return 'bookmark';
        }

        /**
         * A bookmark is written to the member's AT Protocol account as a bookmark of the shared community lexicon
         * (`community.lexicon.bookmarks.bookmark`): the address and the tags. A like or a repost is not written there: those records point at a
         * record, and a web page is not one.
         *
         * @param  array $source What the site writes for any post (its `tags` and `created_at` are used here)
         * @return array|null The record to write, or null when the post has no address or is a like or a repost
         */
        function asAtProtoSource(array $source): ?array
        {
            $address = \Idno\Core\UrlValidator::httpUrl(is_string($this->body) ? trim($this->body) : '');
            if ($address === '' || !empty($this->likeof) || !empty($this->repostof)) {
                return null;
            }
            $record = ['subject' => $address, 'createdAt' => (string) $source['created_at']];
            if (!empty($source['tags'])) {
                $record['tags'] = array_values((array) $source['tags']);
            }

            return ['kind' => 'record', 'collection' => 'community.lexicon.bookmarks.bookmark', 'record' => $record] + $source;
        }

        /**
         * A bookmark, like or repost goes to other servers as what the member wrote about it and a link to the page, named by the page's title.
         *
         * @param  array $object What the site sends for any post; its `content` is replaced
         * @return array|null The object to send
         */
        function asActivityPubObject(array $object): ?array
        {
            $content = '';
            if (!empty($this->description)) {
                // The description is rich text, stored as HTML (it is not cleaned when saved): it is used as HTML here, and made safe with the rest of the
                // content before it leaves the site (ActivityBuilder::buildObject())
                $content .= preg_replace('/\R+/', '', \Idno\Core\Idno::site()->template()->autop((string) $this->description));
            }
            $address = \Idno\Core\UrlValidator::httpUrl((string) $this->body);
            if ($address !== '') {
                $name = !empty($this->pageTitle) ? (string) $this->pageTitle : $address;
                $content .= '<p><a href="' . htmlspecialchars($address, ENT_QUOTES) . '">' . htmlspecialchars($name, ENT_QUOTES) . '</a></p>';
            }
            $object['content'] = $content;

            return $object;
        }

        /**
         * Given a URL, returns the page title.
         * @param string $Url the address of the page to read
         * @return string The title of the page, or an empty string when it could not be fetched or has none
         */
        function getTitleFromURL($Url)
        {
            $str = \Idno\Core\Webservice::safeFileGetContents($Url);
            return is_string($str) ? PageTitles::fromHtml($str) : '';
        }

        /**
         * Return metadata for feeds.
         *
         * @return array The kind of post (`type`: repost, like or bookmark) and the address it is of, under `repost-of`, `like-of` or `bookmark-of`
         */
        function getMetadataForFeed()
        {
            $meta = array();
            if (!empty($this->repostof)) {
                $meta['repost-of'] = $this->repostof;
                $meta['type'] = 'repost';
            } else if (!empty($this->likeof)) {
                $meta['like-of'] = $this->likeof;
                $meta['type'] = 'like';
            } else if (!empty($this->bookmarkof)) {
                $meta['bookmark-of'] = $this->bookmarkof;
                $meta['type'] = 'bookmark';
            } else {
                $meta['bookmark-of'] = $this->getBody();
                $meta['type'] = 'bookmark';
            }
            return $meta;
        }

        /**
         * Attempt to find an object, if any, associated with a URL.
         * When bookmarking a local url, this method will attempt to find an object context
         * to attach to the 'like' entry.
         * @param string $url the address to look up
         * @return false|\Idno\Common\Entity The post of this site the address names, or false when it names none the reader may see
         */
        protected function findObjectByUrl($url)
        {

            // (the permalink, the /view/ address, the short link or the published id of a post of this site)
            return \Idno\Common\Entity::getByURL($url);
        }

        /**
         * Reads the bookmark from the request and saves it.
         *
         * Returns true when it was saved or published. It returns false, with an error message for the
         * member, when there is no address, when the address is not an http or https one, or when no title
         * was given and none could be fetched from the page. A public bookmark is announced to the page's
         * site by webmention.
         *
         * @return bool True when the bookmark was saved or published, false when it was refused
         */
        function saveDataFromInput()
        {

            if (empty($this->_id)) {
                $new = true;
            } else {
                $new = false;
            }
            $body = \Idno\Core\Idno::site()->currentPage()->getTextInput('body');
            $description = \Idno\Core\Idno::site()->currentPage()->getTextInput('description');
            $tags = \Idno\Core\Tags::clean(\Idno\Core\Idno::site()->currentPage()->getInput('tags'));
            $title = \Idno\Core\Idno::site()->currentPage()->getTextInput('title');
            $access = \Idno\Core\Idno::site()->currentPage()->getInput('access');
            $bookmarkof = \Idno\Core\Idno::site()->currentPage()->getTextInput('bookmark-of');
            $likeof = \Idno\Core\Idno::site()->currentPage()->getTextInput('like-of');
            $repostof = \Idno\Core\Idno::site()->currentPage()->getTextInput('repost-of');

            if ($time = \Idno\Core\Idno::site()->currentPage()->getTextInput('created')) {
                if ($time = strtotime($time)) {
                    $this->created = $time;
                }
            }

            // What the member typed is in the post even when it cannot be saved (not an address), so the form drawn again shows it
            $this->description = $description;
            $this->tags = $tags;
            $this->setAccessFromRequest($access);
            if (!empty($title)) {
                $this->pageTitle = $title;
            }
            // (the address is kept only when it is an http or https one: a refused post never holds anything else)
            $this->body = \Idno\Core\UrlValidator::httpUrl($body);

            // The address is printed as a link, so only an http or https one is accepted
            // (FILTER_VALIDATE_URL, below, also accepts "javascript://...")
            $body = \Idno\Core\UrlValidator::httpUrl($body);
            $bookmarkof = \Idno\Core\UrlValidator::httpUrl($bookmarkof);
            $likeof = \Idno\Core\UrlValidator::httpUrl($likeof);
            $repostof = \Idno\Core\UrlValidator::httpUrl($repostof);
            if (filter_var($body, FILTER_VALIDATE_URL) || filter_var($bookmarkof, FILTER_VALIDATE_URL) || filter_var($likeof, FILTER_VALIDATE_URL) || filter_var($repostof, FILTER_VALIDATE_URL)) {
                if (!empty($body) || !empty($bookmarkof) || !empty($likeof) || !empty($repostof)) {
                    $this->body = $body;
                    if (!empty($bookmarkof)) {
                        $this->body = $bookmarkof;
                        $this->bookmarkof = $bookmarkof;
                    }
                    if (!empty($likeof)) {
                        $this->body = $likeof;
                        $this->likeof = $likeof;
                    }
                    if (!empty($repostof)) {
                        $this->body = $repostof;
                        $this->repostof = $repostof;
                    }
                    $this->description = $description;
                    $this->tags = $tags;
                    if (empty($title)) {
                        if ($title = $this->getTitleFromURL($this->body)) {
                            $this->pageTitle = $title;
                        } else {
                            $this->pageTitle = '';
                        }
                    } else {
                            $this->pageTitle = $title;
                    }
                    if (empty($title)) {
                        error_log("No title");
                        \Idno\Core\Idno::site()->session()->addErrorMessage(\Idno\Core\Idno::site()->language()->_('Add a title before saving your bookmark.'));
                        return false;
                    }

                    // Attempt to find if this is a local object
                    if ($context = $this->findObjectByUrl($this->body)) {
                        $this->object_context_id = $context->getID();
                        \Idno\Core\Idno::site()->logging()->debug("Object context for {$this->body} found as {$this->object_context_id}");
                    }

                    $this->setAccessFromRequest($access);

                    $publish_status = \Idno\Core\Idno::site()->currentPage()->getTextInput('publish_status', 'published');

                    if ($publish_status === 'draft') {
                        if ($this->saveAsDraft()) {
                            return true;
                        }
                    } else {
                        $this->setPublishStatus('published');
                        if ($this->publish($new)) {
                            if ($this->getAccess() == 'PUBLIC') {
                                \Idno\Core\Webmention::queueMentions($this->getURL(), \Idno\Core\Idno::site()->template()->parseURLs($this->getDescription()));
                            }
                            return true;
                        }
                    }
                } else {
                    \Idno\Core\Idno::site()->logging()->error("No URL");
                    \Idno\Core\Idno::site()->session()->addErrorMessage(\Idno\Core\Idno::site()->language()->_('Add a link to bookmark.'));
                }
            } else {
                \Idno\Core\Idno::site()->logging()->error("Invalid URL");
                \Idno\Core\Idno::site()->session()->addErrorMessage(\Idno\Core\Idno::site()->language()->_('That doesn\'t look like a valid link address.'));
            }
            return false;

        }

        /**
         * A like, a repost or a bookmark of the page whose address it holds.
         *
         * @return array<string, list<string>> The property (`like-of`, `repost-of` or `bookmark-of`) with the page's address, empty when the body is no address
         */
        function responseProperties(): array
        {
            $address = \Idno\Core\UrlValidator::httpUrl($this->body);
            if ($address === '') {
                return [];
            }

            return [!empty($this->likeof) ? 'like-of' : (!empty($this->repostof) ? 'repost-of' : 'bookmark-of') => [$address]];
        }

        /**
         * Tells the page this bookmark linked to that it is gone, when it announced mentions.
         */
        function deleteData()
        {
            if ($this->announcesMentions()) {
                \Idno\Core\Webmention::queueMentions($this->getURL(), \Idno\Core\Idno::site()->template()->parseURLs($this->getDescription()));
            }
        }

    }

}
