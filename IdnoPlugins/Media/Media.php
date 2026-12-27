<?php

namespace IdnoPlugins\Media {

    /**
     * An audio or video post: one uploaded file with a title and a description.
     *
     * The stored fields that matter are `title`, `body` (the description, as sanitized HTML), `tags`,
     * `media_type` (the file's MIME type, such as `audio/mpeg` or `video/mp4`, which decides whether the
     * post is audio or video), and `attachments` (the one stored file: its `url`, `length` in bytes
     * and the id of its file record).
     *
     * Other servers get it as an ActivityPub `Audio` or `Video` attachment. It is written to AT Protocol
     * as a media post with its file.
     */
    #[\Idno\Storage\Attribute\AsEntity('media')]
    class Media extends \Idno\Common\Entity implements \Idno\Common\JSONLDSerialisable
    {

        /**
         * The title, or "Untitled" when it has none.
         *
         * @return string The post's title, or the translated word "Untitled"
         */
        function getTitle()
        {
            if (empty($this->title)) {
                return  \Idno\Core\Idno::site()->language()->_('Untitled');
            } else {
                return $this->title;
            }
        }

        /**
         * The description of the post, as HTML.
         *
         * @return string|null The post's body, as HTML
         */
        function getDescription()
        {
            return $this->body;
        }

        /**
         * An audio or video post is a `media` in the activity stream.
         *
         * @return string The object type, always `media`
         */
        function getActivityStreamsObjectType()
        {
            return 'media';
        }

        /**
         * An audio or video post is written to the member's AT Protocol account with its title, its description and its file.
         *
         * @param array $source What the site writes for any post
         * @return array The values to write, with the kind `media` and the post's first file when it has one
         */
        function asAtProtoSource(array $source): ?array
        {
            $source['kind'] = 'media';
            $attachment     = $this->getAttachments()[0] ?? null;
            if (is_array($attachment) && is_string($attachment['url'] ?? null)) {
                $source['file'] = [
                    'url'    => $attachment['url'],
                    'type'   => is_string($this->media_type) ? $this->media_type : '',
                    'length' => (int) ($attachment['length'] ?? 0),
                ];
            }

            return $source;
        }

        /**
         * An audio or video post goes to other servers as its title and description with its file attached, as Audio or as Video.
         *
         * @param array $object What the site sends for any post
         * @return array The object with the title put before its content and the first file attached
         */
        function asActivityPubObject(array $object): ?array
        {
            $content = '';
            if (!empty($this->title)) {
                $content = '<p><strong>' . htmlspecialchars((string) $this->title, ENT_QUOTES) . '</strong></p>';
            }
            $object['content'] = $content . (string) ($object['content'] ?? '');

            $files = [];
            foreach ($this->getAttachments(false) as $attachment) {
                if (empty($attachment['url'])) {
                    continue;
                }
                $mediaType = (string) ($attachment['mime-type'] ?? $this->media_type);
                $file = [
                    'type'      => str_starts_with(strtolower($mediaType !== '' ? $mediaType : (string) $this->media_type), 'video') ? 'Video' : 'Audio',
                    'mediaType' => $mediaType,
                    'url'       => $attachment['url'],
                ];
                if (!empty($this->title)) {
                    $file['name'] = (string) $this->title;
                }
                $files[] = $file;
                break;
            }
            if (!empty($files)) {
                $object['attachment'] = $files;
            }

            return $object;
        }

        /**
         * Reads the post from the request, stores the uploaded file and saves it.
         *
         * A new post needs a file. When a file is replaced, the old one is kept until the new post is
         * saved, then deleted, so a failed save leaves the post as it was. Returns false, with an error
         * message for the member, when there is no file, the file is refused (it is not one of the
         * accepted audio or video types, or PHP did not receive all of it), or the save fails. A public
         * post is announced by webmention.
         *
         * @return bool True when the post was saved and published; false when there is no file, the file is refused, or the save fails
         */
        function saveDataFromInput()
        {

            if (empty($this->_id)) {
                $new = true;
            } else {
                $new = false;
            }

            if ($new) {
                if (!\Idno\Core\Idno::site()->events()->triggerEvent("file/upload", [], true)) {
                    return false;
                }
            }

            $this->title = \Idno\Core\Idno::site()->currentPage()->getTextInput('title');
            $this->body  = \Idno\Core\Idno::site()->template()->sanitize_html(\Idno\Core\Idno::site()->currentPage()->getTextInput('body'));
            $this->tags  = \Idno\Core\Tags::clean(\Idno\Core\Idno::site()->currentPage()->getInput('tags'));
            $access = \Idno\Core\Idno::site()->currentPage()->getInput('access');
            $this->setAccessFromRequest($access);

            if ($time = \Idno\Core\Idno::site()->currentPage()->getTextInput('created')) {
                if ($time = strtotime($time)) {
                    $this->created = $time;
                }
            }

            // This flag will tell us if it's safe to save the object later on
            if ($new) {
                $ok = false;
            } else {
                $ok = true;
            }

            // Get media
            //if ($new) {
            $uploads = \Idno\Core\Idno::site()->currentPage()->uploads('media');
            $upload  = $uploads[0] ?? null;
            $newFile = null;
            $oldAttachments = [];
            $oldType = $this->media_type;
            if ($upload !== null && $upload->received()) {
                // This is awful, but unfortunately, browsers can't be trusted to send the right mimetype.
                $ext = pathinfo($upload->name, PATHINFO_EXTENSION);
                if (!empty($ext)) {
                    $ext = strtolower($ext);
                    if (in_array($ext,
                        [
                            'mp4',
                            'mov',
                            'webm',
                            'ogg',
                            'mpeg',
                            'mp3',
                            'm4a',
                            'wav',
                            'vorbis'
                        ]
                    )
                    ) {
                        $media_file = ['tmp_name' => $upload->path, 'name' => $upload->name, 'type' => $upload->type];
                        if ($media_file['type'] == 'application/octet-stream') {
                            switch ($ext) {
                                case 'mp4':
                                    $media_file['type'] = 'video/mp4';
                                    break;
                                case 'mov':
                                    $media_file['type'] = 'video/mov';
                                    break;
                                case 'webm':
                                    $media_file['type'] = 'video/webm';
                                    break;
                                case 'wav':
                                    $media_file['type'] = 'audio/wav';
                                    break;
                                case 'ogg':
                                    $media_file['type'] = 'audio/ogg';
                                    break;
                                case 'mp3':
                                    $media_file['type'] = 'audio/mpeg';
                                    break;
                                case 'm4a':
                                    $media_file['type'] = 'audio/x-m4a';
                                    break;
                                case 'mpeg':
                                    $media_file['type'] = 'video/mpeg';
                                    break;
                                case 'ogv':
                                    $media_file['type'] = 'audio/ogv';
                                    break;
                            }
                        }

                        // Store the new file first. The existing one is replaced only once there is another to replace it with, and removed only once
                        // the post is saved
                        if ($media = \Idno\Entities\File::createFromFile($media_file['tmp_name'], $media_file['name'], $media_file['type'], true)) {
                            $newFile = $media;
                            $oldAttachments = is_array($this->attachments) ? $this->attachments : [];
                            $this->attachments = [];
                            $this->attachFile($media);
                            $this->media_type = $media_file['type'];
                            $ok = true;
                        } else {
                            \Idno\Core\Idno::site()->session()->addErrorMessage(\Idno\Core\Idno::site()->language()->_('No file was attached.'));

                            // The file was not stored: so is nothing else saved
                            return false;
                        }
                    } else {
                        \Idno\Core\Idno::site()->session()->addErrorMessage(\Idno\Core\Idno::site()->language()->esc_('This doesn\'t seem to be a media file: %s', [$upload->type]));

                        // The file was refused: so is the whole save
                        return false;
                    }
                } else {
                    \Idno\Core\Idno::site()->session()->addErrorMessage(\Idno\Core\Idno::site()->language()->_('We couldn\'t access your media. Please try again.'));

                    return false;
                }
            } else {

                // No file arrived. PHP may have refused one (too large, cut short): say so, whether the post is new or an existing one whose
                // file was to be replaced
                if ($upload !== null) {
                    \Idno\Core\Idno::site()->session()->addErrorMessage(\Idno\Core\Upload::messageFor($upload->state, $upload->name, $upload->error));

                    return false;
                }
                if ($new) {
                    \Idno\Core\Idno::site()->session()->addErrorMessage(\Idno\Core\Idno::site()->language()->_('An audio or video post needs a file, and none arrived, so nothing was saved. Choose a file and try again.'));

                    return false;
                }
            }

            // If a media file wasn't attached, don't save the file.
            if (!$ok) {
                return false;
            }

            $this->setPublishStatus('published');
            $published = $this->publish($new);
            $saved = $published;
            if (!$published && $newFile !== null && !$new) {
                // publish() answers false when the post was saved but is not published: what counts here is whether the save itself failed
                $stored = static::getByID((string) $this->getID());
                $saved = $stored && !empty($stored->getAttachments()[0]['_id']) && $stored->getAttachments()[0]['_id'] == $newFile->file['_id'];
            }

            if ($saved) {

                if ($this->getAccess() == 'PUBLIC') {
                    \Idno\Core\Webmention::queueMentions($this->getURL(), \Idno\Core\Idno::site()->template()->parseURLs($this->getTitle() . ' ' . $this->getDescription()));
                }

                // The post is saved, so the file it had can go
                foreach ($oldAttachments as $attachment) {
                    if (!empty($attachment['_id']) && ($file = \Idno\Entities\File::getByID($attachment['_id']))) {
                        $file->delete();
                    }
                }

                return $published;
            }

            // The post was not saved: it keeps the file it had, and the new one is not left behind
            if ($newFile !== null) {
                $newFile->delete();
                $this->attachments = $oldAttachments;
                $this->media_type = $oldType;
            }

            return false;
        }

        /**
         * The post as a schema.org `AudioObject` or `VideoObject`, with the file's address as `contentUrl`.
         *
         * @param array $params Unused
         * @return array The schema.org description of the post
         */
        public function jsonLDSerialise(array $params = array())
        {

            $json = [
                "@context" => "http://schema.org/",

                "name" => $this->getTitle(),
                "@id" => $this->publicId(),
                "datePublished" => date('c', $this->getCreatedTime()),
                "description" => $this->body,

            //                "thumbnailURL" => "http://placehold.it/350x150",
            //                "thumbnail" => "http://placehold.it/350x150",

                "uploadDate" => date('c', $this->getCreatedTime()),
                'author' => [
                    "@type" => "Person",
                    "name" => $this->getOwner()->getName()
                ],
                'encodingFormat' => $this->media_type,

            ];

            if ($attachments = $this->getAttachments()) {
                $attachment = $attachments[0];

                $mainsrc = $attachment['url'];
                $mainsrc = preg_replace('/^(https?:\/\/\/)/', \Idno\Core\Idno::site()->config()->getDisplayURL(), $mainsrc);
                $mainsrc = \Idno\Core\Idno::site()->config()->sanitizeAttachmentURL($mainsrc);

                $json['contentUrl'] = $mainsrc;
            }

            if (substr((string) $this->media_type, 0, 5) == 'video') {
                $json['@type'] = 'VideoObject';
            } else {
                $json['@type'] = 'AudioObject';
            }

            return $json;
        }

    }

}
