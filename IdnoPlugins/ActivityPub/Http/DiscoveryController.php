<?php

declare(strict_types=1);

namespace IdnoPlugins\ActivityPub\Http;

use Idno\Common\Entity;
use Idno\Config\SiteSettings;
use Idno\Core\Version;
use Idno\Entities\User;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\SiteAddresses;
use Idno\Http\Page\SitePage;
use Idno\Identity\RecordResolver;
use Idno\Identity\ResolvedRecord;
use IdnoPlugins\ActivityPub\ActivityBuilder;
use IdnoPlugins\ActivityPub\Service\Federation;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * How other servers learn what the site is: NodeInfo (the document that links to it, and the document) and the quote stamps that prove a post
 * was quoted with its author's leave (FEP-044f). Each asks `Federation::refusal()` first, as the actor's addresses do.
 */
#[AsController]
final class DiscoveryController
{
    private const READS_ONLY = 'nothing: the address only reads, and answers a POST, PUT or DELETE as an address that is not there';

    private const ROUTE = ['lead' => '/?', 'slash' => '/?'];

    private const DEFAULTS = ['lead' => '', 'slash' => ''];

    private const METHODS = ['GET', 'HEAD', 'OPTIONS', 'POST', 'PUT', 'DELETE'];

    private const STAMP_PART = '[A-Za-z0-9_-]+';

    /**
     * @param Federation $federation decides whether the site federates at all, and answers for its actors and posts
     * @param SiteSettings $settings the site's settings
     * @param SiteAddresses $addresses the site's own addresses, which the documents point to
     * @param RecordResolver $resolver finds the post or member an address names
     */
    public function __construct(
        private readonly Federation $federation,
        private readonly SiteSettings $settings,
        private readonly SiteAddresses $addresses,
        private readonly RecordResolver $resolver,
    )
    {
    }

    /**
     * The `/.well-known/nodeinfo` document, which points to the NodeInfo 2.0 document.
     */
    #[Route('/{lead}.well-known/nodeinfo{slash}', name: 'nodeinfo_index', requirements: self::ROUTE, defaults: self::DEFAULTS, methods: self::METHODS)]
    #[SitePage(name: 'IdnoPlugins\ActivityPub\Pages\NodeInfoIndex', publicOnPrivateSite: true, methods: ['GET', 'POST', 'PUT', 'DELETE'], formTokenReplacedBy: self::READS_ONLY)]
    public function nodeInfoIndex(PageContext $page): Response
    {
        return $this->federation->refusal($page) ?? $this->federation->document($page, [
            'links' => [
                [
                    'rel' => 'http://nodeinfo.diaspora.software/ns/schema/2.0',
                    'href' => $this->addresses->displayUrl() . 'nodeinfo/2.0',
                ],
            ],
        ], 'application/json');
    }

    /**
     * The NodeInfo 2.0 document: the software name and version, and counts of members and public posts.
     */
    #[Route('/{lead}nodeinfo/2.0{slash}', name: 'nodeinfo', requirements: self::ROUTE, defaults: self::DEFAULTS, methods: self::METHODS)]
    #[SitePage(name: 'IdnoPlugins\ActivityPub\Pages\NodeInfo', publicOnPrivateSite: true, methods: ['GET', 'POST', 'PUT', 'DELETE'], formTokenReplacedBy: self::READS_ONLY)]
    public function nodeInfo(PageContext $page): Response
    {
        $refusal = $this->federation->refusal($page);
        if ($refusal !== null) {
            return $refusal;
        }

        // Members whose account is not being deleted and who are not banned, and the public posts that are published
        $users = User::get([], [], PHP_INT_MAX);
        $members = is_array($users) ? count(array_filter($users, static fn ($user): bool => !$user->isClosed() && !$user->isBanned())) : 0;
        $posts = Entity::countFromAll(['publish_status' => 'published', 'access' => 'PUBLIC']);

        return $this->federation->document($page, [
            'version' => '2.0',
            'software' => [
                'name' => 'idno',
                'version' => Version::version(),
            ],
            'services' => ['inbound' => [], 'outbound' => []],
            'protocols' => ['activitypub'],
            'usage' => [
                'users' => ['total' => $members],
                'localPosts' => (int) $posts,
            ],
            'openRegistrations' => !empty($this->settings->get('open_registration')) && empty($this->settings->get('walled_garden')),
            'metadata' => new \stdClass(),
        ], 'application/json; profile="http://nodeinfo.diaspora.software/ns/schema/2.0#"');
    }

    /**
     * A stamp is served only while the quoted post is one that other servers may have: when the post is deleted, unpublished or made private, its
     * stamps are gone (404). The address holds the quoted post, the quoting post (both as unpadded base64url) and an HMAC of the two, so that only this
     * site can have made it; nothing is stored. The address stamps had before names them in the query (`?target=...&object=...&sig=...`): they are
     * still served, with that address as their id.
     */
    #[Route('/{lead}activitypub/quote-stamp/{target}/{object}/{sig}{slash}', name: 'quote_stamp', requirements: self::ROUTE + ['target' => self::STAMP_PART, 'object' => self::STAMP_PART, 'sig' => '[0-9a-f]+'], defaults: self::DEFAULTS, methods: self::METHODS)]
    #[Route('/{lead}activitypub/quote-stamp{slash}', name: 'quote_stamp_query', requirements: self::ROUTE, defaults: self::DEFAULTS, methods: self::METHODS)]
    #[SitePage(name: 'IdnoPlugins\ActivityPub\Pages\QuoteStamp', publicOnPrivateSite: true, methods: ['GET', 'POST', 'PUT', 'DELETE'], formTokenReplacedBy: self::READS_ONLY)]
    public function quoteStamp(PageContext $page): Response
    {
        $refusal = $this->federation->refusal($page);
        if ($refusal !== null) {
            return $refusal;
        }

        // The address holds the three parts (no default arguments in this method: the router would take them for optional parts of the first route)
        $parts = $page->arguments();
        $legacy = count($parts) < 3;
        if ($legacy) {
            [$target, $object, $sig] = [$page->text('target'), $page->text('object'), $page->text('sig')];
        } else {
            $target = (string) ActivityBuilder::base64UrlDecode($parts[0]);
            $object = (string) ActivityBuilder::base64UrlDecode($parts[1]);
            $sig = $parts[2];
        }
        if ($target === '' || $object === '' || $sig === '') {
            return $this->federation->document($page, ['error' => $legacy ? 'Missing parameters' : 'Not found'], 'application/json', $legacy ? 400 : 404);
        }
        $notFound = fn (): Response => $this->federation->document($page, ['error' => 'Not found'], 'application/json', 404);

        // Only this site can have made the address
        if (!hash_equals(ActivityBuilder::quoteStampSignature($target, $object), $sig)) {
            return $notFound();
        }
        $named = $this->resolver->resolve($target);
        $entity = $named !== null && $named->kind === ResolvedRecord::ENTITY ? Entity::getByID($named->id) : false;
        if (!ActivityBuilder::isFederated($entity) || $entity->publicId() !== $target) {
            return $notFound();
        }

        $id = $legacy ? ActivityBuilder::buildLegacyQuoteStampUrl($target, $object) : ActivityBuilder::buildQuoteStampUrl($target, $object);
        $page->setCaching(['Cache-Control' => 'max-age=3600, public']);
        $response = $this->federation->document($page, ActivityBuilder::buildQuoteAuthorization($entity, $object, $id));
        $response->headers->set('Access-Control-Allow-Origin', '*');

        return $response;
    }
}
