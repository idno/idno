<?php

declare(strict_types=1);

namespace IdnoPlugins\Portfolios\Service;

use Idno\Common\Entity;
use Idno\Entities\User;
use IdnoPlugins\Portfolios\Portfolio;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * What the plugin's menu entries need to know: the address of the viewer's own portfolios, whether a post may be added to one, whether the viewer is on one of
 * their own portfolio pages, and the "Portfolios" button of a profile. They only read; nothing here changes anything.
 */
final class PortfoliosTwigExtension extends AbstractExtension
{
    /** The routes whose pages are the profile and the portfolio pages: the button of a profile is worked out for these only, so a list of members costs no query each. */
    private const BUTTON_ROUTES = ['idno_profile', 'plugin_portfolios_index', 'plugin_portfolios_view'];

    /**
     * Builds the extension from the services the functions read.
     *
     * @param Members $members tells who the viewer is
     * @param Portfolios $portfolios the portfolios and what may be added to them
     * @param RequestStack $requests gives the request being answered, to tell which page the viewer is on
     */
    public function __construct(
        #[Autowire(lazy: true)] private readonly Members $members,
        #[Autowire(lazy: true)] private readonly Portfolios $portfolios,
        private readonly RequestStack $requests,
    )
    {
    }

    /**
     * The template functions `portfolios_own_url`, `portfolios_list_url`, `portfolios_pick_url`, `portfolios_profile_url`, `portfolios_page_is_mine` and `portfolios_needs_assets`.
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('portfolios_own_url', $this->ownUrl(...)),
            new TwigFunction('portfolios_list_url', $this->listUrl(...)),
            new TwigFunction('portfolios_pick_url', $this->pickUrl(...)),
            new TwigFunction('portfolios_profile_url', $this->profileUrl(...)),
            new TwigFunction('portfolios_page_is_mine', $this->pageIsMine(...)),
            new TwigFunction('portfolios_needs_assets', $this->needsAssets(...)),
        ];
    }

    /** The address of the signed-in member's list of portfolios, or an empty string for a visitor. */
    public function ownUrl(): string
    {
        $member = $this->members->current();

        return $member === null ? '' : Portfolio::listURL($member);
    }

    /** The address of a member's list of portfolios. */
    public function listUrl(mixed $user): string
    {
        return $user instanceof User ? Portfolio::listURL($user) : '';
    }

    /** The address of the picker for a post, or an empty string when it is not the signed-in member's own post, or cannot go into a portfolio. */
    public function pickUrl(mixed $object): string
    {
        $member = $this->members->current();
        if ($member === null || !($object instanceof Entity) || (string) $object->getID() === '' || (string) $object->getOwnerID() !== (string) $member->getID()) {
            return '';
        }
        $probe = new Portfolio();
        $probe->setOwner($member);

        return $probe->accepts($object) ? 'portfolio/pick?object=' . rawurlencode((string) $object->getID()) : '';
    }

    /**
     * The address of a member's portfolios for the button of their profile: always for the member themself, and for anyone else when they have a published
     * portfolio. An empty string where no button is wanted. Only worked out on the profile and the portfolio pages.
     */
    public function profileUrl(mixed $user): string
    {
        $route = (string) $this->requests->getCurrentRequest()?->attributes->get('_route', '');
        if (!($user instanceof User) || !in_array($route, self::BUTTON_ROUTES, true)) {
            return '';
        }
        $own = (string) $user->getID() === (string) $this->members->current()?->getID();

        return $own || $this->portfolios->hasPublished($user) ? Portfolio::listURL($user) : '';
    }

    /**
     * Whether the plugin's style sheet and script belong on this page: the portfolio pages and the profile (which has the "Portfolios" button), and any page
     * for a signed-in member (the "Add to portfolio" item of the menu of their own posts opens the picker in a dialog). A visitor's other pages do not load them.
     */
    public function needsAssets(): bool
    {
        $route = (string) $this->requests->getCurrentRequest()?->attributes->get('_route', '');

        return in_array($route, self::BUTTON_ROUTES, true) || $this->members->current() !== null;
    }

    /** Whether the page is the signed-in member's own list of portfolios, or one of them: the item of the navigation is then the current one. */
    public function pageIsMine(): bool
    {
        $request = $this->requests->getCurrentRequest();
        $member = $this->members->current();
        if ($request === null || $member === null || !in_array($request->attributes->get('_route'), ['plugin_portfolios_index', 'plugin_portfolios_view'], true)) {
            return false;
        }

        return strcasecmp(rawurldecode((string) $request->attributes->get('handle', '')), (string) $member->getHandle()) === 0;
    }
}
