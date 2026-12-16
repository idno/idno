<?php

namespace IdnoPlugins\Event {

    #[\Idno\Storage\Attribute\AsEntity('event')]
    class Event extends \Idno\Common\Entity
    {

        function getTitle()
        {
            if (empty($this->title)) return \Idno\Core\Idno::site()->language()->_('Untitled');
            return $this->title;
        }

        function getDescription()
        {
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
            if (!($this->getSlug()) && ($this->getID())) {
                return \Idno\Core\Idno::site()->config()->url . 'event/' . $this->getID() . '/' . $this->getPrettyURLTitle();
            } else {
                return parent::getURL();
            }
        }

        /**
         * Event objects have type 'article'
         * @return 'article'
         */
        function getActivityStreamsObjectType()
        {
            return 'event';
        }

        /**
         * Event objects show up as h-event in a Microformats stream
         * @return string
         */
        function getMicroformats2ObjectType()
        {
            return 'h-event';
        }

        function saveDataFromInput()
        {

            if (empty($this->_id)) {
                $new = true;
            } else {
                $new = false;
            }
            $body = \Idno\Core\Idno::site()->currentPage()->getTextInput('body');
            // What the member chose and typed is in the post even when it cannot be saved (no description), so the form drawn again shows it
            $this->body = \Idno\Core\Idno::site()->template()->sanitize_html((string) $body);
            $this->title = \Idno\Core\Idno::site()->currentPage()->getTextInput('title');
            $this->summary = \Idno\Core\Idno::site()->currentPage()->getTextInput('summary');
            $this->location = \Idno\Core\Idno::site()->currentPage()->getTextInput('location');
            $this->starttime = \Idno\Core\Idno::site()->currentPage()->getTextInput('starttime');
            $this->endtime = \Idno\Core\Idno::site()->currentPage()->getTextInput('endtime');
            $timezone = \Idno\Core\Idno::site()->currentPage()->getTextInput('timezone');
            // Only a time zone that exists is kept
            $this->timezone = in_array($timezone, timezone_identifiers_list(\DateTimeZone::ALL_WITH_BC), true) ? $timezone : '';
            $access = \Idno\Core\Idno::site()->currentPage()->getInput('access');
            $this->setAccessFromRequest($access);

            if ($time = \Idno\Core\Idno::site()->currentPage()->getTextInput('created')) {
                if ($time = strtotime($time)) {
                    $this->created = $time;
                }
            }

            if (!empty($body)) {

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
                \Idno\Core\Idno::site()->session()->addErrorMessage(\Idno\Core\Idno::site()->language()->_('You can\'t save an event with no description.'));
            }
            return false;

        }

        function deleteData()
        {
            if ($this->announcesMentions()) {
                \Idno\Core\Webmention::queueMentions($this->getURL(), \Idno\Core\Idno::site()->template()->parseURLs($this->getDescription()));
            }
        }

    }

}

