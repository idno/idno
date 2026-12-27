<?php

declare(strict_types=1);

namespace IdnoPlugins\IndiePub\Service;

use Idno\Common\ContentType;
use Idno\Common\Entity;
use Idno\Core\Config;
use Idno\Core\EventDispatcher;
use Idno\Core\Session;
use Idno\Core\Syndication;
use Idno\Core\UrlValidator;
use Idno\Core\Webservice;
use Idno\Entities\File;
use Idno\Entities\User;
use Idno\Http\Client\BoundedBody;
use Idno\Http\Page\LogText;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\Upload;
use Idno\Identity\RecordResolver;
use Idno\Identity\ResolvedRecord;
use Idno\Security\ApiSignatureVerifier;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * What the Micropub endpoint (`/micropub/endpoint`) does: who a request is (`authenticate()`), what a client may ask about the site (`config()`,
 * `syndicateTo()`), and what it asks the site to do (`create()`, `createAnnotation()`, `delete()`, `media()`). A request the endpoint refuses is a
 * `MicropubError`; the controller answers it.
 *
 * The listeners of `indiepub/post/start`, `indiepub/post/success` and `indiepub/post/failure` are told the page, as the listeners of every page's events are
 * (the legacy page object that reads the request: `getInput()`, `uploads()`), and, for the last two, the post when there is one.
 */
#[Autoconfigure(public: true)]
final class Micropub
{
    /** How many addresses of files one request may ask the site to fetch, over `photo`, `video` and `audio`. */
    public const MAX_ADDRESSES = 10;

    /** The scopes that mean something to the endpoint. "post" is what "create" was called before, and "draft" is asked for by clients that only save drafts. */
    public const MICROPUB_SCOPES = ['create', 'post', 'update', 'delete', 'media', 'draft'];

    /** The scopes of which an access token needs one for each action of a POST ("post" is what "create" was called before). */
    public const ACTION_SCOPES = [
        'create' => ['create', 'post'],
        'update' => ['update'],
        'delete' => ['delete'],
        'undelete' => ['delete'],
    ];

    /** The scopes the member approved for the IndieAuth access token that authenticated the request; null when no such token did, or it was stored with no scope; until `authenticate()` has run, none (a request nothing has authenticated is refused). */
    private ?array $scopes = [];

    /**
     * Keeps the services Micropub requests are handled with: tokens, session, configuration, syndication, events, logging, the remote client and the record resolver.
     */
    public function __construct(
        private readonly Tokens $tokens,
        private readonly Session $session,
        private readonly Config $config,
        private readonly Syndication $syndication,
        private readonly EventDispatcher $events,
        private readonly LoggerInterface $logger,
        private readonly HttpClientInterface $remoteClient,
        private readonly RecordResolver $resolver,
    )
    {
    }

    /**
     * Whether the request carries a credential the endpoint accepts, and makes it the request's user (held in memory, never in the session). A credential
     * counts here and at no other page: a browser's session cookie does not (a browser sends it with requests other sites make), nor does a token a
     * client was given for another site. In this order:
     * 1. a member's IndieAuth access token, from the `Authorization: Bearer` header or else the `access_token` field;
     * 2. that same value as the API key of the first administrator whose account is not closed;
     * 3. a signed API request: the signature in `X-IDNO-Username` and `X-IDNO-Signature` made with the member's API key.
     * A token of a member whose account is closed, or that was revoked, is none.
     *
     * The scope stored with an IndieAuth token is remembered for `requireScope()`.
     */
    public function authenticate(PageContext $page): bool
    {
        $this->scopes = null;
        $token = $this->token($page);
        if ($token !== '') {
            $owner = $this->tokens->ownerOf($token);
            $user = $owner?->user ?? $this->tokens->administratorForApiKey($token);
            if ($user instanceof User) {
                $this->scopes = $owner === null ? null : self::parseScope($owner->stored['scope'] ?? null);
                $this->session->authenticateStatelessly($user);

                return $this->isSignedIn();
            }
        }

        // A request the site already authenticated as a signed one (a page that is not made nobody's first), or one whose signature is checked now
        if (!$this->isSignedIn()) {
            $user = $this->signedBy($page->request());
            if ($user instanceof User) {
                $this->session->authenticateStatelessly($user);
            }
        }

        return $this->isSignedIn();
    }

    /**
     * Refuses a request whose IndieAuth access token was not approved for any of the given scopes. A request that is not held to a scope passes: one no
     * IndieAuth token authenticated (a signed API request, the administrator's API key), or one whose token was stored with no scope or an empty one, as
     * earlier versions could issue (such a token does what every token did, so clients approved before the check keep working).
     *
     * @param list<string> $anyOf scopes of which one is enough
     *
     * @throws MicropubError `insufficient_scope`, naming the first of them
     */
    public function requireScope(array $anyOf): void
    {
        if ($this->scopes === null || array_intersect($anyOf, $this->scopes) !== []) {
            return;
        }

        throw MicropubError::insufficientScope($anyOf[0]);
    }

    /**
     * The scopes of a stored scope value: names separated by spaces (or commas, as some early clients sent them).
     *
     * @return list<string>|null null for a value that records no scope (missing or empty); an empty list for anything that is no text
     */
    public static function parseScope(mixed $scope): ?array
    {
        if ($scope === null || $scope === false) {
            return null;
        }
        if (is_array($scope)) {
            $scope = implode(' ', array_filter($scope, 'is_string'));
        } elseif (!is_string($scope)) {
            return [];
        } elseif (trim($scope) === '') {
            return null;
        }

        return array_values(array_unique(preg_split('/[\s,]+/', $scope, -1, PREG_SPLIT_NO_EMPTY)));
    }

    /**
     * The debug line of a POST: that it came. What it carried is not logged: a post's text may be a draft or private.
     */
    public function logArrival(PageContext $page): void
    {
        $this->logger->debug('MicroPub endpoint pinged');
    }

    /**
     * Tells plugins that a Micropub post is starting, by triggering the `indiepub/post/start` event.
     */
    public function started(PageContext $page): void
    {
        $this->events->triggerEvent('indiepub/post/start', ['page' => $this->listenerPage($page)]);
    }

    /**
     * What `?q=config` answers: where files are posted, and the accounts a post can be syndicated to.
     *
     * @return array<string, mixed> The answer to `?q=config`: `media-endpoint` (the address files are posted to) and `syndicate-to` (the accounts a post can be syndicated to)
     */
    public function config(): array
    {
        return [
            'media-endpoint' => $this->config->url . 'micropub/endpoint',
            'syndicate-to' => $this->syndication->getServiceAccountData(),
        ];
    }

    /**
     * What `?q=syndicate-to` answers: the accounts a post can be syndicated to, as JSON for a client that asks for it first, else form-encoded.
     */
    public function syndicateTo(PageContext $page): string
    {
        if (self::asksForJson($page->request())) {
            return (string) json_encode(['syndicate-to' => $this->syndication->getServiceAccountData()], JSON_PRETTY_PRINT);
        }

        return http_build_query(['syndicate-to' => $this->syndication->getServiceAccountStrings()]);
    }

    /**
     * Whether the client's first choice of type, by the old rule of the site (the range with the best quality, a tie broken by taking one off the later
     * one's), is JSON.
     */
    public static function asksForJson(Request $request): bool
    {
        $accept = (string) $request->headers->get('Accept', '');
        if ($accept === '') {
            // (a web server that rewrote the request passes the header on under this name)
            $accept = (string) $request->server->get('REDIRECT_HTTP_ACCEPT', '');
        }
        if ($accept === '') {
            return false;
        }
        $types = [];
        foreach (explode(',', $accept) as $range) {
            $quality = 1;
            if (strpos($range, ';q=')) {
                [$range, $quality] = explode(';q=', $range);
            }
            while (in_array($quality, $types)) {
                $quality -= 1;
            }
            $types[$range] = $quality;
        }
        arsort($types);
        foreach ($types as $type => $value) {
            return (string) $type === 'application/json';
        }

        return false;
    }

    /**
     * Makes a post of what the client sent and returns its address.
     *
     * @throws MicropubError when the post cannot be made
     */
    public function create(PageContext $page, MicropubRequest $request): string
    {
        $type = $request->type;
        $name = $request->name;
        $content = $request->content;
        $categories = $request->categories;

        if (count($request->photo) + count($request->video) + count($request->audio) > self::MAX_ADDRESSES) {
            $this->failed($page);
            throw new MicropubError(400, 'invalid_request', 'At most ' . self::MAX_ADDRESSES . ' files can be given by address in one request');
        }

        // A JSON document's photo is attached at once, by its own address (a post of another type than a photo still holds it)
        $photoTried = false;
        if ($request->json && !empty($request->photo)) {
            $photoTried = true;
            $this->attachFromAddresses($page, 'photo', $request->photo);
        }

        $mediaFrom = null;
        if ($type === 'entry') {
            $type = 'note';

            if ($page->files('photo') !== []) {
                $type = 'photo';
            } elseif ($request->photo) {
                $type = 'photo';
                $fetched = $photoTried ? false : $this->attachFromAddresses($page, 'photo', $request->photo);
                if (!$fetched) {
                    $this->failed($page);
                    throw new MicropubError(400, 'invalid_request', 'Failed uploading photo from ' . self::shown($request->photo));
                }
            }

            foreach (['video', 'audio'] as $kind) {
                $addresses = $kind === 'video' ? $request->video : $request->audio;
                if ($page->files($kind) !== []) {
                    $type = $kind;
                    $mediaFrom = $kind;
                } elseif ($addresses) {
                    $type = $kind;
                    $fetched = $this->attachFromAddresses($page, $kind, $addresses);
                    $mediaFrom = $kind;
                    if (!$fetched) {
                        $this->failed($page);
                        throw new MicropubError(500, 'internal_error', 'Failed uploading ' . $kind . ' from ' . self::shown($addresses));
                    }
                }
            }
            // The Media plugin reads the file of a video or audio post as "media"; the last of the two the client sent is the one
            if ($mediaFrom !== null) {
                foreach ($page->files($mediaFrom) as $upload) {
                    $page->attachUpload('media', $upload);
                }
            }

            if ($type === 'note' && !empty($name)) {
                $type = 'article';
            }
        }

        $placeName = '';
        $userAddress = '';
        $latitude = null;
        $longitude = null;
        if ($request->json && is_array($request->checkin)) {
            $properties = is_array($request->checkin['properties'] ?? null) ? $request->checkin['properties'] : [];
            $placeName = $properties['name'][0] ?? '';
            $parts = [];
            foreach (['street-address', 'locality', 'region', 'country-name', 'postal-code'] as $field) {
                if (!empty($properties[$field])) {
                    $parts[] = $properties[$field][0];
                }
            }
            $userAddress = implode(', ', $parts);
            $latitude = !empty($properties['latitude']) ? $properties['latitude'][0] : null;
            $longitude = !empty($properties['longitude']) ? $properties['longitude'][0] : null;
        } elseif ($type === 'checkin' && !$request->json) {
            // A form-encoded check-in (OwnYourCheckin, OwnYourSwarm): the position is a `geo:` URI in `location` ("geo:51.5,-0.12;u=35"), or the
            // `latitude` and `longitude` properties. A check-in may have a place and no position, but a position that is given must be one.
            $placeName = $request->field('place_name', $request->field('name'));
            $location = $request->field('location');
            if (is_string($location) && preg_match('~^\s*https?://~i', $location) === 1) {
                // The address of the place's h-card, not a position
                $latitude = $request->field('latitude');
                $longitude = $request->field('longitude');
            } elseif (is_string($location) && preg_match('~^\s*(?:geo:)?([^,;]+),([^,;]+)~i', $location, $position) === 1) {
                $latitude = trim($position[1]);
                $longitude = trim($position[2]);
            } elseif ($location !== null && $location !== '' && $location !== []) {
                $latitude = $longitude = 'invalid';
            } else {
                $latitude = $request->field('latitude');
                $longitude = $request->field('longitude');
            }
            if (($latitude !== null || $longitude !== null) && !(is_string($latitude) && is_string($longitude) && \IdnoPlugins\Checkin\Checkin::isPosition($latitude, $longitude))) {
                $this->failed($page);
                throw new MicropubError(400, 'invalid_request', 'The position of a check-in must be a latitude and a longitude, as a geo: URI in "location" or as "latitude" and "longitude"');
            }
        }

        if (($type === 'photo' || $type === 'video' || $type === 'audio') && empty($name) && !empty($content)) {
            $name = is_string($content) ? $content : '';
            $content = '';
        }
        if (!empty($request->bookmarkOf)) {
            $type = 'bookmark';
        }
        if (!empty($request->likeOf)) {
            $type = 'like';
        }
        if (!empty($request->repostOf)) {
            $type = 'repost';
        }
        if (!empty($request->rsvp)) {
            $type = 'rsvp';
        }

        // The tags are hashtags of the post: one of several words is joined into one, and the title loses the hashtags it had
        if (is_array($categories)) {
            foreach ($categories as $key => $category) {
                // (in a JSON document a category may be an h-card, a tagged person)
                if (is_string($category)) {
                    $category = trim($category);
                    if ($category) {
                        if (str_word_count($category) > 1) {
                            $category = ucwords(str_replace("'", ' ', $category));
                            $category = str_replace(' ', '', $category);
                        }
                        $categories[$key] = " #$category";
                    }
                }
            }
            $title = '';
            foreach (explode(' ', is_string($name) ? $name : '') as $word) {
                if (substr($word, 0, 1) !== '#') {
                    $title .= "$word ";
                }
            }
            $name = $title;
        }

        $contentType = ContentType::getRegisteredForIndieWebPostType($type);
        if (!$contentType) {
            $this->failed($page);
            throw new MicropubError(400, 'invalid_request', "Couldn't find content type {$type}");
        }
        $entity = $contentType->createEntity();
        if (!$entity) {
            throw new MicropubError(500, 'internal_error', "Couldn't create {$type}");
        }

        if (is_array($content)) {
            $body = '';
            if (!empty($content['html']) && is_string($content['html'])) {
                $body = $content['html'];
            } elseif (!empty($content['value']) && is_string($content['value'])) {
                $body = htmlspecialchars($content['value']);
            }
        } else {
            $body = htmlspecialchars(is_scalar($content) ? (string) $content : '');
        }
        if (is_array($request->syndication)) {
            foreach ($request->syndication as $link) {
                if (!empty($link) && is_string($link)) {
                    $service = preg_replace('/^(www\.|m\.)?(.+?)(\.com|\.org|\.net)?$/', '$2', (string) parse_url($link, PHP_URL_HOST));
                    $entity->setPosseLink($service, $link, '', '');
                }
            }
        }

        $page->setInput('title', $name);
        $page->setInput('body', $body);
        $page->setInput('inreplyto', $request->inReplyTo);
        $page->setInput('bookmark-of', $request->bookmarkOf);
        $page->setInput('like-of', $request->likeOf);
        $page->setInput('repost-of', $request->repostOf);
        $page->setInput('rsvp', $request->rsvp);
        // (a private post is kept for its member, named by record id as every access value is)
        $page->setInput('access', $request->visibility === 'private' ? (string) ($this->session->currentUser() ? $this->session->currentUser()->getID() : '') : 'PUBLIC');
        $page->setInput('tags', $categories);
        if ($type === 'checkin') {
            $page->setInput('lat', $latitude);
            $page->setInput('long', $longitude);
            $page->setInput('user_address', $userAddress);
            $page->setInput('placename', $placeName);
        }
        if ($type === 'bookmark') {
            $page->setInput('description', $body);
        }
        if (!empty($request->created)) {
            $page->setInput('created', $request->created);
        }
        if (!empty($request->syndicateTo)) {
            $syndication = is_array($request->syndicateTo) ? $request->syndicateTo : [trim(str_replace('.com', '', is_string($request->syndicateTo) ? $request->syndicateTo : ''))];
            $this->logger->info('Setting syndication: ' . LogText::clean((string) json_encode($syndication, JSON_PARTIAL_OUTPUT_ON_ERROR)));
            $page->setInput('syndication', $syndication);
        }

        if (!$entity->saveDataFromInput()) {
            $this->failed($page);
            throw new MicropubError(400, 'invalid_request', "Couldn't create {$type}");
        }
        $this->events->triggerEvent('indiepub/post/success', ['page' => $this->listenerPage($page), 'object' => $entity]);

        return (string) $entity->getURL();
    }

    /**
     * Adds a like, a reply or an RSVP to a post of this site (a form with `h=annotation`).
     *
     * @throws MicropubError when it cannot be added
     */
    public function createAnnotation(MicropubRequest $request): void
    {
        $url = $request->field('url');
        $content = $request->field('content');
        $type = $request->field('type');
        $rsvp = $request->field('rsvp');
        $person = [];
        foreach (['url' => $url, 'type' => $type, 'username' => $request->field('username'), 'userurl' => $request->field('userurl'), 'userphoto' => $request->field('userphoto')] as $field => $value) {
            if ($value === null || $value === '') {
                throw new MicropubError(400, 'invalid_request', '"' . $field . '" must not be empty');
            }
            $person[$field] = $value;
        }
        if (!is_string($url) || !filter_var($url, FILTER_VALIDATE_URL)) {
            throw new MicropubError(400, 'invalid_request', 'URL is invalid');
        }

        $bits = explode('/', $url);
        $entity = Entity::getBySlug(end($bits));
        if ($entity === false) {
            throw new MicropubError(400, 'not_found', 'Post not found');
        }

        $verbs = ['like', 'reply', 'rsvp'];
        if (!in_array($type, $verbs, true)) {
            throw new MicropubError(400, 'invalid_request', 'Annotation type must be one of: ' . implode(', ', $verbs));
        }
        if ($type === 'reply' && ($content === null || $content === '')) {
            throw new MicropubError(400, 'invalid_request', '"content" must not be empty');
        }
        if (!filter_var($person['userurl'], FILTER_VALIDATE_URL)) {
            throw new MicropubError(400, 'invalid_request', '"userurl" is invalid');
        }
        if (!filter_var($person['userphoto'], FILTER_VALIDATE_URL)) {
            throw new MicropubError(400, 'invalid_request', '"userphoto" is invalid');
        }

        // The annotation is the token holder's, whoever the person it names says they are. The person's address may not be another member's profile: that
        // would put the holder's words under another member's name (and give the other member the right to edit and delete them)
        $holder = $this->session->currentUser();
        if (!$holder instanceof User) {
            throw new MicropubError(403, 'forbidden', 'Only a member can add an annotation');
        }
        $named = Entity::memberOfProfileAddress($person['userurl']);
        if ($named !== null && (string) $named->getID() !== (string) $holder->getID()) {
            throw new MicropubError(400, 'invalid_request', '"userurl" is invalid');
        }

        $fields = ['owner_id' => (string) $holder->getID()];
        if ($type === 'rsvp' && !empty($rsvp)) {
            $fields['rsvp'] = $rsvp;
        }
        // (addAnnotation() saves it, as an annotation-only change: a second save would be an unmarked update of the post)
        if (!$entity->addAnnotation($type, $person['username'], $person['userurl'], $person['userphoto'], $content, null, null, '', $fields, true, true)) {
            throw new MicropubError(500, 'internal_error', 'Saving annotation failed');
        }
    }

    /**
     * Deletes the post at an address, for the member who owns it.
     *
     * @throws MicropubError when it is not an address, no post the member may read, or a post of somebody else
     */
    public function delete(PageContext $page, MicropubRequest $request): void
    {
        $url = $request->url;
        if (!is_string($url) || !filter_var($url, FILTER_VALIDATE_URL)) {
            $this->failed($page);
            throw new MicropubError(400, 'invalid_request', 'URL is invalid');
        }

        // The address a client was given for the post (its Location, its permalink, its /view/ address or the id it was published with), on any address the site has had
        $named = $this->resolver->resolve($url);
        $entity = $named !== null && $named->kind === ResolvedRecord::ENTITY ? Entity::getByID($named->id) : false;
        // A post that is not there and one the token's member may not read are the same answer
        if (empty($entity) || !$entity->canRead()) {
            $this->failed($page);
            throw new MicropubError(400, 'not_found', 'Post not found');
        }

        $owner = $entity->getOwnerID();
        // (an account is no post: it has no owner, which is no accident to rely on, so it is refused by what it is; and the member must be allowed to edit it)
        $member = $this->session->currentUser();
        if ($entity instanceof User || !($member && $member->refersTo($owner)) || !$entity->canEdit()) {
            $this->failed($page, $entity);
            throw new MicropubError(403, 'forbidden', 'Only the owner of a post can delete it');
        }

        $entity->delete();
        $this->events->triggerEvent('indiepub/post/success', ['page' => $this->listenerPage($page), 'object' => $entity]);
    }

    /**
     * Stores the file a client posted to the media endpoint (a multipart form with a `file`) and returns its address.
     *
     * @throws MicropubError when it cannot be stored
     */
    public function media(PageContext $page): string
    {
        $upload = $page->files('file')[0] ?? null;
        $id = $upload instanceof Upload ? File::createFromFile($upload->path, $upload->name, $upload->type) : null;
        if (empty($id)) {
            throw new MicropubError(400, 'cannot_save_media', 'Problem saving media');
        }

        return $this->config->url . 'file/' . $id;
    }

    /**
     * What the client is told of a refusal: its code, and its description with the errors the site added to the session while it tried.
     *
     * @return array{error: string, error_description: string, scope?: string} The error's code, its description, and `scope` when the refusal names a missing scope
     */
    public function describe(MicropubError $error): array
    {
        $description = $error->getMessage();
        foreach ($this->session->getMessages() as $message) {
            if (($message['message_type'] ?? null) === 'alert-danger') {
                $description .= is_string($message['message'] ?? null) ? ': ' . $message['message'] : '';
            }
        }

        return ['error' => $error->error, 'error_description' => $description] + ($error->scope === null ? [] : ['scope' => $error->scope]);
    }

    /**
     * Fetches the files at the addresses a client gave and attaches each to the request's files under the field name, where the entities read them.
     * An address is fetched only when it is a public one, through the remote client. The files are left for the entities to store.
     *
     * @param string $field     `photo`, `video` or `audio`
     * @param mixed  $addresses the addresses, as the request reads them: a list (anything else is none)
     *
     * @return bool whether the last address gave a file
     *
     * Each file made is removed once the response is sent: the entities copy what they keep into the file store while the post is made.
     */
    public function attachFromAddresses(PageContext $page, string $field, mixed $addresses): bool
    {
        $success = false;
        if (!is_array($addresses)) {
            return false;
        }
        foreach ($addresses as $url) {
            // Only an address of a public machine is fetched
            if (!is_string($url) || !UrlValidator::isSafeUrl($url)) {
                $this->logger->warning('Micropub: Blocked unsafe URL in file upload: ' . LogText::clean(is_string($url) ? $url : ''));
                continue;
            }
            $pathinfo = pathinfo((string) parse_url($url, PHP_URL_PATH));
            $mimetype = match ($pathinfo['extension'] ?? '') {
                'jpg', 'jpeg' => 'image/jpeg',
                'png' => 'image/png',
                'gif' => 'image/gif',
                'mp4' => 'video/mp4',
                'ogv' => 'video/ogg',
                'mp3' => 'audio/mpeg',
                'oga', 'ogg' => 'audio/ogg',
                'wav' => 'audio/x-wav',
                default => '',
            };

            // The file is made only once there are bytes to put in it, and removed again when they cannot be written, so that a failed download leaves nothing behind.
            $success = false;
            $bytes = $this->fetchMedia($url);
            if ($bytes !== false) {
                $path = tempnam(sys_get_temp_dir(), 'indiepub_');
                $success = $path !== false && (int) file_put_contents($path, $bytes) > 0;
                if (!$success && $path !== false) {
                    @unlink($path);
                }
            }
            if ($success) {
                // With no known type, the bytes say what the file is
                if ($mimetype === '') {
                    $finfo = finfo_open(FILEINFO_MIME_TYPE);
                    $mimetype = (string) finfo_file($finfo, $path);
                    finfo_close($finfo);
                }
                $page->attachUpload($field, Upload::serverFile($path, $pathinfo['basename'] ?? '', $mimetype));
                $page->afterResponse(static function () use ($path): void {
                    @unlink($path);
                });
            }
        }

        return $success;
    }

    /**
     * Downloads a media file from an address a Micropub client gave, through the remote client: it refuses private networks on every redirect.
     * A file larger than the site's download limit (`webservice_max_download`, 10 MB unless set) is not kept: a cut-off file would be stored broken.
     *
     * @return string|false the file's bytes, or false when the request failed, was not answered with a success or was too large
     */
    public function fetchMedia(string $url): string|false
    {
        $limit = (int) ($this->config->webservice_max_download ?? 0);
        $limit = $limit > 0 ? $limit : Webservice::DEFAULT_MAX_DOWNLOAD;
        try {
            $response = $this->remoteClient->request('GET', $url);
            $status = $response->getStatusCode();
            if ($status < 200 || $status >= 300) {
                $response->cancel();

                return false;
            }
            $bytes = BoundedBody::read($this->remoteClient, $response, $limit + 1);
        } catch (\Throwable $e) {
            $this->logger->info('Micropub: a file could not be fetched from ' . LogText::clean($url) . ': ' . get_class($e));

            return false;
        }
        if (strlen($bytes) > $limit) {
            $this->logger->info('Micropub: a file at ' . LogText::clean($url) . ' is larger than the download limit of ' . $limit . ' bytes.');

            return false;
        }

        return $bytes;
    }

    /**
     * Tells the listeners of `indiepub/post/failure` that a post failed, with the post when there is one.
     */
    private function failed(PageContext $page, ?Entity $post = null): void
    {
        $this->events->triggerEvent('indiepub/post/failure', ['page' => $this->listenerPage($page)] + ($post !== null ? ['object' => $post] : []));
    }

    /**
     * The page a listener is told of: the page object the lifecycle made for this request (what listeners of every page's events are given, and which has
     * `getInput()` and `uploads()`), or the context itself when the page has not begun.
     */
    private function listenerPage(PageContext $page): object
    {
        return $page->legacyPage() ?? $page;
    }

    /**
     * The addresses a client gave, for a message to it.
     */
    private static function shown(mixed $addresses): string
    {
        return is_array($addresses) ? implode(', ', array_filter($addresses, 'is_string')) : (is_string($addresses) ? $addresses : '');
    }

    /**
     * Whether the request is a signed API request made by a signed-in member.
     */
    private function isSignedIn(): bool
    {
        return $this->session->isAPIRequest() && $this->session->isLoggedIn();
    }

    /**
     * The access token the request carries: the `Authorization` header's (when there is one, whatever it holds), else the `access_token` field.
     */
    private function token(PageContext $page): string
    {
        $header = $page->request()->headers->get('Authorization');
        if (!empty($header)) {
            return trim(str_replace('Bearer', '', (string) $header));
        }
        $field = $page->requestField('access_token');

        return is_scalar($field) ? trim((string) $field) : '';
    }

    /**
     * The member whose API key signed the request, when the signature is right and the account is open.
     */
    private function signedBy(Request $request): ?User
    {
        $headers = $request->headers;
        $login = $headers->get('X-IDNO-Username') ?? $headers->get('X-KNOWN-Username');
        $signature = $headers->get('X-IDNO-Signature') ?? $headers->get('X-KNOWN-Signature');
        if (empty($login) || empty($signature)) {
            return null;
        }
        $user = User::getByHandle($login) ?: User::getByEmail($login);
        // An account that is being deleted has no key: it is as if nobody has the name
        if (!$user instanceof User || $user->isClosed() || $user->isBanned()) {
            return null;
        }

        return (new ApiSignatureVerifier())->verify($request->getRequestUri(), (string) $user->getAPIkey(), $signature) ? $user : null;
    }
}
