<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Admin;

use Idno\Http\Page\PageContext;

/**
 * What the site settings form posts: the thirteen fields it has, each read as text (a field sent as an array is an empty one). A box that is not ticked
 * sends nothing, so it reads as off. Nothing else is read from a request: the site's address, path and host are never a setting a form changes.
 */
final class SiteSettingsForm
{
    public function __construct(
        public readonly string $title,
        public readonly string $homepageTitle,
        public readonly string $description,
        public readonly string $hub,
        public readonly string $shareBackupUrl,
        public readonly bool $openRegistration,
        public readonly bool $walledGarden,
        public readonly bool $showPrivacy,
        public readonly bool $indiewebCitation,
        public readonly bool $indiewebReference,
        public readonly bool $userAvatarFavicons,
        public readonly bool $singleUser,
        public readonly string $itemsPerPage,
    )
    {
    }

    public static function fromContext(PageContext $page): self
    {
        $ticked = static fn (string $name): bool => $page->text($name) === 'true';

        return new self(
            title: $page->text('title'),
            homepageTitle: $page->text('homepagetitle'),
            description: $page->text('description'),
            hub: $page->text('hub'),
            shareBackupUrl: $page->text('share_backup_url'),
            openRegistration: $ticked('open_registration'),
            walledGarden: $ticked('walled_garden'),
            showPrivacy: $ticked('show_privacy'),
            indiewebCitation: $ticked('indieweb_citation'),
            indiewebReference: $ticked('indieweb_reference'),
            userAvatarFavicons: $ticked('user_avatar_favicons'),
            singleUser: $ticked('single_user'),
            itemsPerPage: trim($page->text('items_per_page')),
        );
    }
}
