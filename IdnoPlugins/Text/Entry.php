<?php

namespace IdnoPlugins\Text {


    #[\Idno\Storage\Attribute\AsEntity('article')]
    class Entry extends \Idno\Common\Entity implements \Idno\Common\JSONLDSerialisable
    {

        function getTitle()
        {
            if (empty($this->title)) return '';

            return $this->title;
        }

        function getDescription()
        {
            $body = $this->body;
            if (!empty($this->inreplyto)) {
                $anchor = '<a href="';
                $anchor_class = '" class="u-in-reply-to"></a>';
                if (is_array($this->inreplyto)) {
                    foreach ($this->inreplyto as $inreplyto) {
                        $body = $anchor . $inreplyto . $anchor_class . $body;
                    }
                } else {
                    $body = $anchor . $this->inreplyto . $anchor_class . $body;
                }
            }
            return $body;

            if (!empty($this->body)) return $this->body;

            return '';
        }

        function getURL()
        {

            // If we have a URL override, use it
            if (!empty($this->url)) {
                return $this->url;
            }

            if (!empty($this->canonical)) {
                return $this->canonical;
            }

            if (!$this->getSlug() && ($this->getID())) {
                return \Idno\Core\Idno::site()->config()->url . 'entry/' . $this->getID() . '/' . $this->getPrettyURLTitle();
            } else {
                return parent::getURL();
            }

        }

        /**
         * Entry objects have type 'article'
         * @return 'article'
         */
        function getActivityStreamsObjectType()
        {
            return 'article';
        }

        function getMetadataForFeed()
        {
            $meta = array('type' => 'entry');
            if ($this->inreplyto) {
                $meta['in-reply-to'] = $this->inreplyto;
            }
            return $meta;
        }

        /**
         * Retrieve icon
         * @return mixed|string
         */
        function getIcon()
        {
            $doc = new \DOMDocument();
            if (!empty($this->getDescription())) {
                // The description is text a member typed: markup that does not parse is no icon, never a warning
                $previous = libxml_use_internal_errors(true);
                $doc->loadHTML($this->getDescription());
                libxml_clear_errors();
                libxml_use_internal_errors($previous);
                if ($doc) {
                    $xpath = new \DOMXPath($doc);
                    $src   = $xpath->evaluate("string(//img/@src)");
                    if (!empty($src)) {
                        return $src;
                    }
                }
            }
            return parent::getIcon();
        }

        function saveDataFromInput()
        {

            if (empty($this->_id)) {
                $new = true;
            } else {
                $new = false;
            }
            $body = \Idno\Core\Idno::site()->currentPage()->getTextInput('body');
            // The words typed are in the post even when it cannot be saved (an article with no body), so the form drawn again shows them
            $this->title = \Idno\Core\Idno::site()->currentPage()->getTextInput('title');
            $this->short_description = \Idno\Core\Idno::site()->currentPage()->getTextInput('subtitle');
            $inreplyto = \Idno\Core\Idno::site()->currentPage()->getInput('inreplyto');
            // One address, or the list the form posts: only text is kept, so a field sent as something else is empty
            if (is_array($inreplyto)) {
                $inreplyto = array_values(array_filter($inreplyto, function ($v) {
                    return is_string($v) && trim($v) !== '';
                }));
            } elseif (!is_string($inreplyto)) {
                $inreplyto = '';
            }
            $this->inreplyto = $inreplyto;
            $this->tags  = \Idno\Core\Tags::clean(\Idno\Core\Idno::site()->currentPage()->getInput('tags'));
            $access      = \Idno\Core\Idno::site()->currentPage()->getTextInput('access');
            $this->setAccess($access);
            if ($time = \Idno\Core\Idno::site()->currentPage()->getTextInput('created')) {
                if ($time = strtotime($time)) {
                    $this->created = $time;
                }
            }
            if (!empty($body)) {

                $this->body  = $body;

                // TODO fetch syndicated reply targets asynchronously (or maybe on-demand, when syndicating?)
                if (!empty($inreplyto)) {
                    if (is_array($inreplyto)) {
                        foreach ($inreplyto as $inreplytourl) {
                            $this->syndicatedto = \Idno\Core\Webmention::addSyndicatedReplyTargets($inreplytourl, $this->syndicatedto);
                        }
                    } else {
                        $this->syndicatedto = \Idno\Core\Webmention::addSyndicatedReplyTargets($inreplyto);
                    }
                }

                $publish_status = \Idno\Core\Idno::site()->currentPage()->getTextInput('publish_status', 'published');

                if ($publish_status === 'draft') {
                    if ($this->saveAsDraft()) {
                        return true;
                    }
                } else {
                    $this->setPublishStatus('published');
                    if ($this->publish($new)) {

                        if ($this->getAccess() == 'PUBLIC') {
                            \Idno\Core\Webmention::queueMentions($this->getURL(), \Idno\Core\Idno::site()->template()->parseURLs($this->getTitle() . ' ' . $this->getDescription()));
                        }

                        return true;
                    }
                }
            } else {
                \Idno\Core\Idno::site()->session()->addErrorMessage(\Idno\Core\Idno::site()->language()->_('You can\'t save an empty entry.'));
            }

            return false;

        }

        function deleteData()
        {
            if ($this->announcesMentions()) {
                \Idno\Core\Webmention::queueMentions($this->getURL(), \Idno\Core\Idno::site()->template()->parseURLs($this->getTitle() . ' ' . $this->getDescription()));
            }
        }

        public function jsonLDSerialise(array $params = array())
        {
            $json = [
                "@context" => "http://schema.org",
                "@type" => 'BlogPosting',
                'dateCreated' => date('c', $this->getCreatedTime()),
                'datePublished' => date('c', $this->getCreatedTime()),
                'author' => [
                    "@type" => "Person",
                    "name" => $this->getOwner()->getName()
                ],
                'headline' => $this->getTitle(),
                'description' => $this->getShortDescription(),
                'text' => $this->body,
                'url' => $this->getUrl(),
                'image' => $this->getIcon()
            ];

            return $json;
        }

    }

}
