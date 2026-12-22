<?php

declare(strict_types=1);

namespace IdnoPlugins\Moderation\Service;

use Idno\Common\Entity;
use Idno\Entities\RemoteUser;
use Idno\Entities\User;
use Idno\Http\Page\SiteAddresses;
use Idno\Templating\TemplateTranslation;
use IdnoPlugins\Moderation\Entities\ModerationCase;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * What the plugin's menu entries need to know, for the templates that add them to the More menus, the administration menu and the member search:
 * which links a viewer is offered on a post, a comment or a profile, how many reports wait, and whether this is one of the moderation pages.
 *
 * A link is a list of `label`, `url`, `danger` (a destructive one) and `report` (opens the report dialog). Nothing is offered to a visitor, and the
 * administrators' links are looked up for administrators only: the reports are never read for anyone else.
 */
final class ModerationTwigExtension extends AbstractExtension
{
    public function __construct(
        #[Autowire(lazy: true)] private readonly Members $members,
        #[Autowire(lazy: true)] private readonly Records $records,
        #[Autowire(lazy: true)] private readonly Handling $handling,
        #[Autowire(lazy: true)] private readonly Targets $targets,
        #[Autowire(lazy: true)] private readonly SiteAddresses $addresses,
        private readonly RequestStack $requests,
        private readonly TemplateTranslation $translation,
    )
    {
    }

    /**
     * The template functions `moderation_post_links`, `moderation_comment_links`, `moderation_profile_links`, `moderation_open_count` and `moderation_page`.
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('moderation_post_links', $this->postLinks(...)),
            new TwigFunction('moderation_comment_links', $this->commentLinks(...)),
            new TwigFunction('moderation_profile_links', $this->profileLinks(...)),
            new TwigFunction('moderation_open_count', $this->openCount(...)),
            new TwigFunction('moderation_page', $this->isModerationPage(...)),
        ];
    }

    /**
     * @return list<array{label: string, url: string, danger: bool, report: bool}>
     */
    public function postLinks(mixed $object): array
    {
        $member = $this->members->current();
        if ($member === null || !($object instanceof Entity) || !$this->targets->isPost($object) || $object->isModerated()) {
            return [];
        }
        $links = [];
        $id = (string) $object->getID();
        if ($member->isAdmin()) {
            $case = $this->records->openCaseFor(ModerationCase::keyFor('post', $id));
            if ($case !== null && $this->handling->canHandle($member, $case)) {
                $links[] = $this->link($this->translation->translate('View in moderation queue'), $case->getAdminURL());
            }
        }
        if ((string) $object->getOwnerID() !== (string) $member->getID()) {
            $links[] = $this->link($this->translation->translate('Report post'), $this->reportUrl('post', $id), true, true);
            $owner = $object->getOwner();
            if ($owner instanceof User && !($owner instanceof RemoteUser)) {
                $links[] = $this->link($this->translation->translate('Report %s', [strip_tags((string) $owner->getTitle())]), $this->reportUrl('profile', (string) $owner->getID()), true, true);
            }
        }

        return $links;
    }

    /**
     * @return list<array{label: string, url: string, danger: bool, report: bool}>
     */
    public function commentLinks(mixed $object, mixed $annotation, mixed $key): array
    {
        $member = $this->members->current();
        $local = Entity::annotationIdOf($key);
        if ($member === null || !($object instanceof Entity) || !is_array($annotation) || $local === null || !Text::isId($local) || $object->isModerated()) {
            return [];
        }
        $links = [];
        if ($member->isAdmin()) {
            $case = $this->records->openCaseFor(ModerationCase::keyFor('comment', (string) $object->getID(), $local));
            if ($case !== null && $this->handling->canHandle($member, $case)) {
                $links[] = $this->link($this->translation->translate('View in moderation queue'), $case->getAdminURL());
            }
        }
        // (the report itself is checked again when it is filed)
        if ((string) ($annotation['owner_id'] ?? '') !== (string) $member->getID()) {
            $links[] = $this->link($this->translation->translate('Report comment'), $this->reportUrl('comment', (string) $object->getID(), $local), true, true);
        }

        return $links;
    }

    /**
     * @return list<array{label: string, url: string, danger: bool, report: bool}>
     */
    public function profileLinks(mixed $user): array
    {
        $member = $this->members->current();
        if ($member === null || !($user instanceof User) || $user instanceof RemoteUser || (string) $user->getID() === (string) $member->getID()) {
            return [];
        }
        $links = [];
        if ($member->isAdmin()) {
            $links[] = $this->link($this->translation->translate('Moderation record'), $this->addresses->displayUrl() . 'admin/moderation/member/' . $user->getID());
        }
        $links[] = $this->link($this->translation->translate('Report %s', [strip_tags((string) $user->getTitle())]), $this->reportUrl('profile', (string) $user->getID()), true, true);

        return $links;
    }

    /** How many reports wait for the signed-in administrator (none for anyone else) */
    public function openCount(): int
    {
        $member = $this->members->current();

        return $member !== null && $member->isAdmin() ? $this->records->countOpen($member) : 0;
    }

    /** Is the page being served one of the moderation pages (`/admin/moderation/` and everything under it)? Told by the route, never by the address. */
    public function isModerationPage(): bool
    {
        $route = $this->requests->getCurrentRequest()?->attributes->get('_route');

        return is_string($route) && str_starts_with($route, 'plugin_moderation_') && $route !== 'plugin_moderation_report';
    }

    /** @return array{label: string, url: string, danger: bool, report: bool} */
    private function link(string $label, string $url, bool $danger = false, bool $report = false): array
    {
        return ['label' => $label, 'url' => $url, 'danger' => $danger, 'report' => $report];
    }

    private function reportUrl(string $type, string $id, string $comment = ''): string
    {
        return $this->addresses->displayUrl() . 'moderation/report?' . http_build_query(array_filter(['type' => $type, 'id' => $id, 'comment' => $comment]));
    }
}
