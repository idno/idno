<?php

declare(strict_types=1);

namespace IdnoPlugins\Video;

use Idno\Core\Idno;
use Idno\Core\UrlValidator;
use Idno\Storage\Attribute\AsEntity;
use IdnoPlugins\Video\Service\OpenVideo;
use IdnoPlugins\Video\Service\VideoSettings;

/**
 * A video post: a video on a video sharing service, with an optional title and a description.
 *
 * What is stored (the names a 1.9 site's records already have, so an upgraded site's videos are drawn as they were):
 *
 * - video_source: where the video is. Always "link" for now: a video on another service.
 * - video_url: the address the member gave, as typed. Only ever printed as a link.
 * - video_provider, video_id, video_start, video_key, video_portrait: what VideoUrl made of that address. The player is built from these, after
 *   VideoUrl has checked them again (see getVideo()).
 * - video_did, video_cid, video_ratio: for a video in a Bluesky post, whose post it is, the video's content id and its shape. Bluesky was asked
 *   when the post was saved.
 * - video_host: for a video on an open service (PeerTube, Loops), the host it is on. The host was asked when the post was saved; it is not asked again.
 * - title, body (the description, HTML) and tags.
 *
 * None of these refers to a record of this site, so the upgrade has nothing to convert in them.
 */
#[AsEntity('video')]
final class Video extends \Idno\Common\Entity
{
    /** The title the video's own host gave when the address was set, if any */
    private string $titleFromHost = '';

    /** Why the last address given to setVideoAddress() was refused, in words for the member */
    private string $refusal = '';

    // The entity is drawn and saved by legacy code that has no way to hand it the settings, so it asks the container; the service is always registered
    private static function settings(): VideoSettings
    {
        return Idno::container()->get(VideoSettings::class);
    }

    /**
     * Whether videos on open services (PeerTube, Loops), which run on any host, may be posted and played.
     *
     * @return bool True when the administrator allows open services; false when only the fixed list of services is accepted
     */
    public static function openServicesAllowed(): bool
    {
        return self::settings()->openServicesAllowed();
    }

    /**
     * Whether the site's administrator has blocked a host (or the domain it is under).
     *
     * @param string $host The host name to look up, such as the host of a PeerTube server
     *
     * @return bool True when the host or a domain above it is blocked; false otherwise
     */
    public static function isBlockedHost(string $host): bool
    {
        return self::settings()->isBlockedHost($host);
    }

    /**
     * The names of the services a member can post a video from, as the site is set up.
     *
     * @return list<string> The services' names, longer when open services are allowed
     */
    public static function serviceNames(): array
    {
        return VideoUrl::supportedServices(self::openServicesAllowed());
    }

    /**
     * The title the member gave or, without one, the kind of video this is.
     *
     * @return string The title with markup removed, or "Video on <service>" or "Video" when none was given
     */
    function getTitle()
    {
        if (!empty($this->title) && is_string($this->title)) {
            // what the record holds may not have been written by this class: a title is text
            return strip_tags($this->title);
        }
        $video = $this->getVideo();
        if ($video !== null) {
            return Idno::site()->language()->_('Video on %s', [$video->getProviderName()]);
        }

        return Idno::site()->language()->_('Video');
    }

    /**
     * The description of the post as HTML, or an empty string.
     *
     * @return string The post's body, or the empty string when it has none
     */
    function getDescription()
    {
        return is_string($this->body) ? $this->body : '';
    }

    /**
     * Video posts have type 'video', which federates as a Note.
     *
     * @return 'video' The type name of a video post
     */
    function getActivityStreamsObjectType()
    {
        return 'video';
    }

    /**
     * A video post is written to the member's AT Protocol account with its title, its description and the address of the video. A video in a
     * Bluesky post is written as a quote of that post, and one on YouTube with the video's own picture.
     *
     * @param array $source What the site writes for any post
     *
     * @return array|null The values to write: `kind` set to `video`, `video_url`, and where known `provider`, `quote_of` and `thumb_url`; never null for a video
     */
    public function asAtProtoSource(array $source): ?array
    {
        $source['kind']      = 'video';
        $source['video_url'] = $this->getVideoAddress();
        if (($video = $this->getVideo()) !== null) {
            $source['provider'] = $video->getProvider();
            if ($video->getProvider() === 'bluesky' && $video->getDid() !== '') {
                $source['quote_of'] = 'at://' . $video->getDid() . '/app.bsky.feed.post/' . $video->getId();
            }
            if ($video->getProvider() === 'youtube') {
                // The id has been checked against the pattern of a YouTube id
                $source['thumb_url'] = 'https://i.ytimg.com/vi/' . $video->getId() . '/hqdefault.jpg';
            }
        }

        return $source;
    }

    /**
     * The video, from the stored provider and id. They are checked again here, because what is stored may not have been written by this class.
     *
     * @return VideoUrl|null null when there is no video that can be played
     */
    public function getVideo(): ?VideoUrl
    {
        if ($this->video_source !== 'link') {
            return null;
        }

        $video = VideoUrl::fromStored(
            $this->video_provider,
            $this->video_id,
            $this->video_start,
            $this->video_key,
            $this->video_portrait,
            $this->video_host,
            ['did' => $this->video_did, 'cid' => $this->video_cid, 'ratio' => $this->video_ratio]
        );

        // A host that anybody can run is framed only while the site's administrator allows it
        if ($video !== null && $video->isOpen() && (!self::openServicesAllowed() || self::isBlockedHost($video->getHost()))) {
            return null;
        }

        return $video;
    }

    /**
     * The address of the video as the member gave it, if it can be printed as a link.
     *
     * @return string An http or https address, or an empty string
     */
    public function getVideoAddress(): string
    {
        return is_string($this->video_url) ? UrlValidator::httpUrl($this->video_url) : '';
    }

    /**
     * Why the last address given to setVideoAddress() was refused, or an empty string.
     *
     * @return string The reason in words for the member; the empty string when the address was accepted or no reason was given
     */
    public function getRefusal(): string
    {
        return $this->refusal;
    }

    /**
     * Set the video from its address on a supported service. Nothing is changed when the address is not recognised. For an address that has the
     * form of one on an open service (PeerTube, Loops) or of a Bluesky post, the host is asked whether it has the video, through the remote client;
     * that is the only case in which a request is made.
     *
     * @param mixed $address The address the member gave; anything that is not text is not recognised
     *
     * @return bool Whether the address was recognised
     */
    public function setVideoAddress(mixed $address): bool
    {
        $this->refusal = '';
        $this->titleFromHost = '';

        // The address this post already has: nothing to work out, and nothing to ask
        if (is_string($address) && trim($address) !== '' && trim($address) === $this->video_url && $this->getVideo() !== null) {
            return true;
        }

        $language = Idno::site()->language();
        $video = VideoUrl::parse($address);

        $candidate = $video !== null ? null : VideoUrl::candidate($address);
        if ($candidate !== null && $candidate['provider'] === 'bluesky') {
            // A Bluesky post: ask Bluesky for its video
            $found = Idno::container()->get(OpenVideo::class)->resolve($candidate);
            if ($found !== null) {
                $video = $found['video'];
            } else {
                $this->refusal = $language->_('We couldn\'t find a video in that Bluesky post. Check the address, or try again in a moment.');
            }
        } elseif ($candidate !== null && self::openServicesAllowed()) {
            // The address has the form of one on PeerTube or Loops: ask the host
            $found = self::isBlockedHost($candidate['host']) ? null : Idno::container()->get(OpenVideo::class)->resolve($candidate);
            if ($found !== null) {
                $video = $found['video'];
                $this->titleFromHost = $found['title'];
            } else {
                $this->refusal = $language->_('We couldn\'t find that video on %s. Check the address, or try again in a moment.', [$candidate['host']]);
            }
        }
        if ($video === null) {
            return false;
        }

        $this->video_source = 'link';
        $this->video_url = trim((string) $address);
        $this->video_provider = $video->getProvider();
        $this->video_id = $video->getId();
        $this->video_start = $video->getStart();
        $this->video_key = $video->getKey();
        $this->video_portrait = $video->isPortrait();
        $this->video_host = $video->getHost();
        $this->video_did = $video->getDid();
        $this->video_cid = $video->getCid();
        $this->video_ratio = $video->getRatio();

        return true;
    }

    /**
     * What other servers are sent as the content of the post (ActivityPub): the title, the description and a link to the video. No player.
     *
     * @return string HTML
     */
    function getFormattedContent()
    {
        $t = Idno::site()->template();
        $content = '';

        if (!empty($this->title) && is_string($this->title)) {
            $content .= '<p><strong>' . htmlspecialchars(strip_tags($this->title)) . '</strong></p>';
        }
        if ($this->getDescription() !== '') {
            $content .= $t->autop($t->parseHashtags($t->parseURLs($t->sanitize_html($this->getDescription()), '', false)));
        }
        $address = $this->getVideoAddress();
        if ($address !== '') {
            $content .= '<p><a href="' . htmlspecialchars($address) . '">' . htmlspecialchars($address) . '</a></p>';
        }

        return (string) preg_replace('/\R+/', '', $content);
    }

    /**
     * The post as JSON, with the address of the video.
     *
     * @return mixed The post's fields as an array, with `formattedContent` (the cleaned description) and, when there is one, `video`
     */
    public function jsonSerialize(): mixed
    {
        $object = parent::jsonSerialize();
        // the description is cleaned as for other servers, not printed as the record holds it
        $template = Idno::site()->template();
        $object['formattedContent'] = $template->autop($template->sanitize_html($this->getDescription()));
        $address = $this->getVideoAddress();
        if ($address !== '') {
            $object['video'] = $address;
        }

        return $object;
    }

    /**
     * Return metadata for feeds.
     *
     * @return array The feed metadata: `type` set to `video`, and `video` with the address when the post has one
     */
    function getMetadataForFeed()
    {
        $meta = ['type' => 'video'];
        $address = $this->getVideoAddress();
        if ($address !== '') {
            $meta['video'] = $address;
        }

        return $meta;
    }

    /**
     * Saves changes to this object based on user input.
     *
     * @return bool True when the post was saved or published. False when the address is not a video that can be shown (with an error
     *              message for the member) or the post could not be saved
     */
    function saveDataFromInput()
    {
        $page = Idno::site()->currentPage();
        $t = Idno::site()->template();
        $new = empty($this->_id);

        // What the member typed is in the post even when it cannot be saved, so the form drawn again shows it
        $typed = $page->getTextInput('video');
        $this->title = trim(strip_tags((string) $page->getTextInput('title')));
        $this->body = $t->sanitize_html((string) $page->getTextInput('body'));
        $this->tags = \Idno\Core\Tags::clean($page->getInput('tags'));
        $this->setAccessFromRequest($page->getInput('access'));

        if (!$this->setVideoAddress($typed)) {
            if (is_string($typed)) {
                $this->video_url = trim($typed);
            }
            Idno::site()->session()->addErrorMessage(
                $this->refusal !== '' ? $this->refusal : Idno::site()->language()->_(
                    'That doesn\'t look like the address of a video we can show. Paste the address of a video on one of: %s.',
                    [implode(', ', self::serviceNames())]
                )
            );

            return false;
        }

        if ($this->title === '' && $new) {
            // A new post with no title takes the one its host has for the video
            $this->title = trim(strip_tags($this->titleFromHost));
        }

        if ($time = $page->getTextInput('created')) {
            if ($time = strtotime($time)) {
                $this->created = $time;
            }
        }

        if ($page->getTextInput('publish_status', 'published') === 'draft') {
            return (bool) $this->saveAsDraft();
        }

        $this->setPublishStatus('published');
        if ($this->publish()) {
            if ($this->getAccess() == 'PUBLIC') {
                \Idno\Core\Webmention::queueMentions($this->getURL(), $t->parseURLs($this->getDescription()));
            }

            return true;
        }

        return false;
    }

    /**
     * Tells the sites this post linked to that it is gone, when it announced mentions.
     */
    function deleteData()
    {
        if ($this->announcesMentions()) {
            \Idno\Core\Webmention::queueMentions($this->getURL(), Idno::site()->template()->parseURLs($this->getDescription()));
        }
    }
}
