<?php

declare(strict_types=1);

namespace IdnoPlugins\Atmosphere\Service;

use Idno\Core\Config;
use Idno\Http\Page\SiteAddresses;
use IdnoPlugins\Atmosphere\ATProtoClient;

/**
 * The OAuth client metadata document: what a member's server reads, at the address that is the site's client id, to know whom it is asking for
 * approval and where to send the browser back. It holds nothing secret.
 */
final class ClientMetadata
{
    /**
     * @param Config $config the site's configuration, which gives the site's title
     * @param SiteAddresses $addresses the site's own addresses
     */
    public function __construct(private readonly Config $config, private readonly SiteAddresses $addresses)
    {
    }

    /**
     * The document, ready to be encoded as JSON.
     *
     * @return array<string, mixed> the client's id, name, address, redirect addresses, scope, grant and response types and token settings
     */
    public function document(): array
    {
        $title = $this->config->getTitle();

        return [
            'client_id'                  => ATProtoClient::getClientMetadataUrl(),
            'client_name'                => $title !== '' ? $title : 'Idno',
            'client_uri'                 => $this->addresses->displayUrl(),
            'redirect_uris'              => [ATProtoClient::getCallbackUrl()],
            'scope'                      => 'atproto transition:generic',
            'grant_types'                => ['authorization_code', 'refresh_token'],
            'response_types'             => ['code'],
            'token_endpoint_auth_method' => 'none',
            'application_type'           => 'web',
            'dpop_bound_access_tokens'   => true,
        ];
    }
}
