<?php

namespace IdnoPlugins\Photo {

    use Idno\Entities\File;

    /**
     * A photo post: one or more pictures with a title and a description.
     *
     * The stored fields that matter are `title`, `body` (the description, as sanitized HTML), `tags`, and
     * `attachments`: one entry for each picture, with its `url`, `mime-type`, `length`, the id of its file
     * record (`_id`) and its `alt` text, which describes the picture to someone who cannot see it. The
     * thumbnails are kept in `thumbs_large`, `thumbs_medium` and `thumbs_small`, each keyed by the picture's
     * file name and holding the thumbnail's file `id` and `name` (use `thumbnailUrl()` to get an address).
     * `exif` holds the camera data of a JPEG, so the picture can be turned the right way up.
     *
     * Other servers get it as its pictures attached to a note, each named by its alt text. It is written to
     * AT Protocol with its pictures.
     */
    #[\Idno\Storage\Attribute\AsEntity('photo')]
    class Photo extends \Idno\Common\Entity
        implements \Idno\Common\JSONLDSerialisable
    {

        /**
         * The title, or "Untitled" when it has none.
         *
         * @return string The post's title, or the translated word "Untitled"
         */
        function getTitle()
        {
            if (empty($this->title)) {
                return \Idno\Core\Idno::site()->language()->_('Untitled');
            } else {
                return $this->title;
            }
        }

        /**
         * The description of the post, as HTML.
         *
         * @return string|null The post's body, or null when it has none
         */
        function getDescription()
        {
            return $this->body;
        }

        /**
         * A photo post is an `image` in the activity stream.
         *
         * @return string Always `image`
         */
        function getActivityStreamsObjectType()
        {
            return 'image';
        }

        /** The longest alt text a picture keeps, in characters (what a fediverse server takes for a picture's description). */
        const MAX_ALT = 1500;

        /**
         * A photo goes to other servers as its title and description with its pictures attached, each with the alt text its author gave it
         * as its name; a picture with no alt text has no name.
         *
         * @param array $object What the site sends for any post (id, type, url, content and the rest)
         *
         * @return array|null The object with the title put before the content and the pictures as `attachment`; never null for a photo
         */
        function asActivityPubObject(array $object): ?array
        {
            $content = '';
            if (!empty($this->title)) {
                $content = '<p>' . htmlspecialchars((string) $this->title, ENT_QUOTES) . '</p>';
            }
            $object['content'] = $content . (string) ($object['content'] ?? '');

            $images = [];
            foreach ($this->getAttachments(false) as $attachment) {
                if (!is_array($attachment) || empty($attachment['url'])) {
                    continue;
                }
                $mediaType = (string) ($attachment['mime-type'] ?? 'image/jpeg');
                $image = ['type' => 'Image', 'mediaType' => $mediaType, 'url' => $attachment['url']];
                $alt = $this->altFor($attachment);
                if ($alt !== '') {
                    $image['name'] = $alt;
                }
                $images[] = $image;
            }
            if (!empty($images)) {
                $object['attachment'] = $images;
            }

            return $object;
        }

        /**
         * The alt text of one picture of this post (an entry of getAttachments()): what its author wrote to describe it to someone who cannot
         * see it, as plain text. An empty string when none was given; the description of the post is not a stand-in for it.
         *
         * @param mixed $attachment One entry of getAttachments(); anything that is not an array has no alt text
         *
         * @return string The cleaned alt text, or the empty string when none was given
         */
        public function altFor(mixed $attachment): string
        {
            return is_array($attachment) ? self::cleanAlt($attachment['alt'] ?? null) : '';
        }

        /**
         * An alt text as it is kept: plain text on one line, with no control characters, at most MAX_ALT characters. Anything but text is none.
         *
         * @param mixed $text The alt text as given; anything that is not a string is treated as none
         *
         * @return string The text on one line without control characters, cut to MAX_ALT characters; the empty string for none
         */
        public static function cleanAlt(mixed $text): string
        {
            if (!is_string($text)) {
                return '';
            }
            $text = mb_scrub($text, 'UTF-8');
            $text = (string) preg_replace('/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', ' ', $text);

            return trim(mb_substr(trim((string) preg_replace('/\s+/u', ' ', $text)), 0, self::MAX_ALT, 'UTF-8'));
        }

        /**
         * Keeps the alt text of the pictures this post already has: `$alts` is the text for each, keyed by the stored file's id. A picture
         * that is not named keeps what it had; an empty text removes it.
         *
         * @param mixed $alts The alt text for each picture, keyed by the stored file's id; anything that is not an array changes nothing
         */
        private function setAltTexts(mixed $alts): void
        {
            if (!is_array($alts) || !is_array($this->attachments)) {
                return;
            }
            $attachments = $this->attachments;
            foreach ($attachments as $key => $attachment) {
                $id = is_array($attachment) && is_scalar($attachment['_id'] ?? null) ? (string) $attachment['_id'] : '';
                if ($id === '' || !array_key_exists($id, $alts)) {
                    continue;
                }
                $alt = self::cleanAlt($alts[$id]);
                if ($alt === '') {
                    unset($attachments[$key]['alt']);
                } else {
                    $attachments[$key]['alt'] = $alt;
                }
            }
            $this->attachments = $attachments;
        }

        /**
         * A photo is written to the member's AT Protocol account with its pictures: for each, its address on this site, its type, the alt text its author gave it,
         * the stored file's id, and the ids of its smaller thumbnails (largest first) for a place that takes only small pictures.
         *
         * @param array $source What the site writes for any post
         *
         * @return array|null The values to write: `kind` set to `photo` and `images`, the list of the pictures; never null for a photo
         */
        function asAtProtoSource(array $source): ?array
        {
            $sizes = \Idno\Core\Idno::site()->events()->dispatch('photo/thumbnail/getsizes', new \Idno\Core\Event([
                'sizes' => ['large' => 800, 'medium' => 400, 'small' => 200],
            ]))->data()['sizes'];
            arsort($sizes);
            $attachments = array_values(array_filter($this->getAttachments(false), static fn ($attachment): bool => is_array($attachment) && !empty($attachment['url'])));

            $images = [];
            foreach ($attachments as $attachment) {
                $renditions = [];
                foreach (array_keys($sizes) as $label) {
                    $thumbs = $this->{'thumbs_' . $label};
                    if (!is_array($thumbs)) {
                        continue;
                    }
                    // A thumbnail is kept under the name of the file it was made from; a post with one picture has the only one there is
                    $thumb = $thumbs[(string) ($attachment['filename'] ?? '')] ?? (count($attachments) === 1 && count($thumbs) === 1 ? reset($thumbs) : null);
                    if (is_array($thumb) && !empty($thumb['id']) && is_scalar($thumb['id'])) {
                        $renditions[] = (string) $thumb['id'];
                    }
                }
                $images[] = [
                    'url'        => $attachment['url'],
                    'type'       => (string) ($attachment['mime-type'] ?? ''),
                    'alt'        => $this->altFor($attachment),
                    'file'       => (string) ($attachment['_id'] ?? ''),
                    'renditions' => $renditions,
                ];
            }
            $source['kind']   = 'photo';
            $source['images'] = $images;

            return $source;
        }

        /**
         * Tells feed readers this item is a photo.
         *
         * @return array The feed metadata: `type` set to `photo`
         */
        function getMetadataForFeed()
        {
            return array('type' => 'photo');
        }

        /**
         * The picture that stands for this post where an icon is wanted: its first large thumbnail, or the default icon.
         *
         * @return string The address of the picture, or the default icon's address when the post has no large thumbnail
         */
        function getIcon()
        {
            $urls = [];
            if (!empty($this->thumbs_large)) {
                foreach ($this->thumbs_large as $filename => $data) {
                    $urls[] = preg_replace('/^(https?:\/\/\/)/', \Idno\Core\Idno::site()->config()->getDisplayURL(), $this->thumbnailUrl('large', (string) $filename));
                }
            }
            if (!empty($urls)) {
                return $urls[0];
            }
            return parent::getIcon();
        }

        /**
         * The address of a thumbnail of a picture of this post, at the size (`large`, `medium`, `small`) and under the name of the picture. It is made from the
         * thumbnail's file id under the address the site has now, so it follows the site when it moves; a thumbnail kept with an address of its own (a post
         * made before the address was left out) keeps the name that address ends in. An empty string when there is no such thumbnail.
         *
         * @param string $label    The size of the thumbnail: `large`, `medium` or `small`
         * @param string $filename The name of the picture the thumbnail was made from
         *
         * @return string The thumbnail's address, or the empty string when there is none
         */
        public function thumbnailUrl(string $label, string $filename): string
        {
            $varname = 'thumbs_' . $label;
            $thumbs = $this->$varname;
            $thumb = is_array($thumbs) && is_array($thumbs[$filename] ?? null) ? $thumbs[$filename] : null;
            if ($thumb === null) {
                return '';
            }
            if (!empty($thumb['id']) && is_scalar($thumb['id'])) {
                return self::storedFileAddress((string) $thumb['id'], $thumb['url'] ?? null, isset($thumb['name']) && is_string($thumb['name']) ? $thumb['name'] : null);
            }

            return is_string($thumb['url'] ?? null) ? $thumb['url'] : '';
        }

        /**
         * The post as JSON, with the addresses of its thumbnails added under `thumbnails`, by size and file name.
         *
         * @return mixed The post's fields as an array, with `thumbnails` added (size, then file name, then `url`)
         */
        public function jsonSerialize(): mixed
        {
            $object = parent::jsonSerialize();

            // Add some thumbs
            $object['thumbnails'] = array();
            $sizes = \Idno\Core\Idno::site()->events()->dispatch('photo/thumbnail/getsizes', new \Idno\Core\Event([
                'sizes' => [
                    'large' => 800,
                    'medium' => 400,
                    'small' => 200,
                ]
            ]));
            $eventdata = $sizes->data();
            foreach ($eventdata['sizes'] as $label => $size) {
                $varname                      = "thumbs_{$label}";
                if (!empty($this->$varname) && is_array($this->$varname)) {
                    foreach ($this->$varname as $filename => $data) {
                        $object['thumbnails'][$label][$filename] = [
                            'url' => preg_replace('/^(https?:\/\/\/)/', \Idno\Core\Idno::site()->config()->url, $this->thumbnailUrl($label, (string) $filename))
                        ];
                    }
                }
            }

            return $object;
        }


        /**
         * The ids of every stored file that belongs to this post: its pictures and its thumbnails, so that they get the same access control as the post itself.
         *
         * @return array The ids, each once
         */
        public function getAttachedFileIDs()
        {
            $ids = parent::getAttachedFileIDs();
            foreach ((array) $this->getAttributes() as $key => $value) {
                if (strpos((string) $key, 'thumbs_') === 0 && is_array($value)) {
                    foreach ($value as $thumb) {
                        if (is_array($thumb) && !empty($thumb['id'])) {
                            $ids[] = (string) $thumb['id'];
                        }
                    }
                } else if (preg_match('/^thumbnail(_[a-z]+)?_id$/', (string) $key) && !empty($value) && is_scalar($value)) {
                    $ids[] = (string) $value;
                }
            }

            return array_values(array_unique($ids));
        }

        /**
         * Reads the post from the request, stores the uploaded pictures and their thumbnails, and saves it.
         *
         * Every upload is checked before any is stored, so a post never ends up with only some of its photos. It
         * returns false, with an error message for the member, when a file was not received in full, is not an
         * image the site can show, seems to contain a script, or cannot be stored, and when a post has no picture at
         * all. Pictures stored by a save that then fails are removed again. A public post is announced by webmention.
         *
         * @return bool True when the post was saved; false when it was not (the member is told why)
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

            // The alt text of the pictures the post already has (the edit form sends one for each, under the file's id), and of those chosen
            // now, in the order they were chosen
            $this->setAltTexts(\Idno\Core\Idno::site()->currentPage()->getInput('attachment_alt'));
            $newAlts = \Idno\Core\Idno::site()->currentPage()->getInput('photo_alt');
            $newAlts = is_array($newAlts) ? array_values($newAlts) : [];

            // Look at every file before storing any, so that a post is never left with some of its photos, and never saved without the
            // photo its author chose
            $uploads  = \Idno\Core\Idno::site()->currentPage()->uploads('photo');
            $language = \Idno\Core\Idno::site()->language();
            $session  = \Idno\Core\Idno::site()->session();
            $chosen   = [];

            foreach ($uploads as $_file) {

                if (!$_file->received()) {
                    // PHP refused the file (too large, cut short, nowhere to put it)
                    $session->addErrorMessage(\Idno\Core\Upload::messageFor($_file->state, $_file->name, $_file->error));

                    return false;
                }

                if (!\Idno\Core\Upload::isShowableImage($_file->path, $_file->name)) {
                    $session->addErrorMessage($language->esc_('"%s" is not an image this site can show, so nothing was saved. A photo can be %s.', [$_file->name, implode(', ', \Idno\Core\Upload::IMAGE_TYPES)]));

                    return false;
                }

                if (!\Idno\Entities\File::isFileFreeFromScriptTags($_file->path, $_file->name)) {
                    $session->addErrorMessage($language->_('This image seems to contain malicious code, so it can\'t be uploaded.'));

                    return false;
                }

                $chosen[] = $_file;
            }

            // A photo post is a photo: without one (newly chosen, or already attached) there is nothing to save
            if (empty($chosen) && empty($this->getAttachments())) {
                $session->addErrorMessage($language->_('A photo post needs a photo, and none arrived, so nothing was saved. Choose a photo and try again.'));

                return false;
            }

            // The files this save stores: removed again if a later one cannot be stored, as the post is then not saved
            $stored = [];

            foreach ($chosen as $position => $_file) {

                // Extract exif data so we can rotate
                if (is_callable('exif_read_data') && $_file->type == 'image/jpeg') {
                    try {
                        if ($exif = @exif_read_data($_file->path)) {
                            $this->exif = base64_encode(serialize($exif)); // Yes, this is rough, but exif contains binary data that cannot be saved as JSON
                        }
                    } catch (\Throwable $e) {
                        $exif = false;
                    }
                } else if (!is_callable('exif_read_data') && $session->isAdmin()) {
                    \Idno\Core\Idno::site()->logging()->info("Because your server doesn't provide EXIF support, Idno can't preserve any rotation information in this image.");
                }

                // The picture is stored under a name of the site's own: the name it had on the member's device says things the member
                // did not choose to publish, and two pictures of one post may share it
                $filename = \Idno\Core\Upload::randomImageName($_file->path, $_file->name);

                if ($photo = \Idno\Entities\File::createFromFile($_file->path, $filename, $_file->type, true, true)) {
                    $stored[] = (string) $photo->file['_id'];
                    $this->attachFile($photo, true);
                    $alt = self::cleanAlt($newAlts[$position] ?? null);
                    if ($alt !== '') {
                        $attachments = $this->attachments;
                        $attachments[array_key_last($attachments)]['alt'] = $alt;
                        $this->attachments = $attachments;
                    }

                    // Now get some smaller thumbnails, with the option to override sizes
                    $sizes = \Idno\Core\Idno::site()->events()->dispatch('photo/thumbnail/getsizes', new \Idno\Core\Event(array('sizes' => array('large' => 800, 'medium' => 400, 'small' => 200))));
                    $eventdata = $sizes->data();
                    foreach ($eventdata['sizes'] as $label => $size) {

                        if ($_file->type != 'image/gif') {
                            if ($thumbnail = \Idno\Entities\File::createThumbnailFromFile($_file->path, "{$filename}_{$label}", $size, false)) {
                                $stored[] = substr($thumbnail, 0, strpos($thumbnail, '/'));
                                // New style thumbnails
                                $varname = "thumbs_{$label}";
                                if (empty($this->$varname)) {
                                    $this->$varname = [];
                                }

                                // (the address is made from the id when it is drawn: thumbnailUrl())
                                $this->$varname[$filename] = [
                                    'id'   => substr($thumbnail, 0, strpos($thumbnail, '/')),
                                    'name' => substr($thumbnail, strpos($thumbnail, '/') + 1),
                                ];
                            }
                        }
                    }

                } else {
                    foreach ($stored as $id) {
                        try {
                            if ($file = \Idno\Entities\File::getByID($id)) {
                                $file->delete();
                            }
                        } catch (\Throwable $e) {
                            \Idno\Core\Idno::site()->logging()->warning('Could not remove a photo of a post that was not saved: ' . get_class($e));
                        }
                    }
                    $session->addErrorMessage($language->esc_('This site could not store "%s", so nothing was saved. Please try again.', [$_file->name]));

                    return false;
                }
            }

            $publish_status = \Idno\Core\Idno::site()->currentPage()->getTextInput('publish_status', 'published');

            if ($publish_status === 'draft') {
                $saved = $this->saveAsDraft();
            } else {
                $this->setPublishStatus('published');
                $saved = $this->publish($new);
            }

            if (!$saved) {
                // The files this save stored belong to no post: remove them (the thumbnails are among them)
                foreach ($stored as $id) {
                    try {
                        if ($file = \Idno\Entities\File::getByID($id)) {
                            $file->delete();
                        }
                    } catch (\Throwable $e) {
                        \Idno\Core\Idno::site()->logging()->warning('Could not remove a photo of a post that was not saved: ' . get_class($e));
                    }
                }

                return false;
            }

            if ($publish_status !== 'draft' && $this->getAccess() == 'PUBLIC') {
                \Idno\Core\Webmention::queueMentions($this->getURL(), \Idno\Core\Idno::site()->template()->parseURLs($this->getTitle() . ' ' . $this->getDescription()));
            }

            return true;
        }

        /**
         * The post as a schema.org `Photograph`, with its pictures.
         *
         * @param array $params Options the caller passes along; this type does not use them
         *
         * @return array The JSON-LD description of the post; `image` is set only when the post has a picture with an address
         */
        public function jsonLDSerialise(array $params = array())
        {
            $json = [
                "@context" => "http://schema.org",
                "@type" => 'Photograph',
                'dateCreated' => date('c', $this->getCreatedTime()),
                'datePublished' => date('c', $this->getCreatedTime()),
                'author' => [
                    "@type" => "Person",
                    "name" => $this->getOwner()->getName()
                ],
                'name' => $this->getTitle(),
                'description' => $this->body,
                'url' => $this->getUrl(),
                'mainEntityOfPage' => $this->getUrl(),
            ];

            // A photo post can be without its file (the file was removed, for example)
            // (or with an attachment that names no file: a post an old release emptied, see idno:photos:repair-attachments)
            $attachments = $this->getAttachments();
            $attachment = is_array($attachments) ? reset($attachments) : false;
            if (is_array($attachment) && !empty($attachment['url'])) {
                $mainsrc = (string) $attachment['url'];
                $mainsrc = preg_replace('/^(https?:\/\/\/)/', \Idno\Core\Idno::site()->config()->getDisplayURL(), $mainsrc);
                $mainsrc = \Idno\Core\Idno::site()->config()->sanitizeAttachmentURL($mainsrc);

                $json['image'] = $mainsrc;
            }

            return $json;
        }

    }

}
