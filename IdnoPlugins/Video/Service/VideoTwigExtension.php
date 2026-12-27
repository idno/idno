<?php

declare(strict_types=1);

namespace IdnoPlugins\Video\Service;

use IdnoPlugins\Video\VideoUrl;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * What the video templates ask: whether a file of the plugin still has to be loaded for this page, and the names of the services a member can post
 * from. They only read; nothing here changes anything.
 */
final class VideoTwigExtension extends AbstractExtension
{
    /**
     * Takes the player assets that are claimed by a page and the video settings (built only when first used).
     */
    public function __construct(
        private readonly PlayerAssets $assets,
        #[Autowire(lazy: true)] private readonly VideoSettings $settings,
    )
    {
    }

    /**
     * The template functions `video_claim_asset(name)` and `video_service_names()`.
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('video_claim_asset', $this->assets->claim(...)),
            new TwigFunction('video_service_names', $this->serviceNames(...)),
        ];
    }

    /** The services a member can post a video from on this site, as one sentence's list. */
    public function serviceNames(): string
    {
        return implode(', ', VideoUrl::supportedServices($this->settings->openServicesAllowed()));
    }
}
