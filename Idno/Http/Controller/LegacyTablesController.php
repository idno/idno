<?php

declare(strict_types=1);

namespace Idno\Http\Controller;

use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SessionMessages;
use Idno\Http\Page\SiteAddresses;
use Idno\Http\Page\SitePage;
use Idno\Templating\TemplateTranslation;
use Idno\Upgrade\LegacyDataCopier;
use Idno\Upgrade\LegacyTableReferenced;
use Idno\Upgrade\LegacyTables;
use Idno\Upgrade\PublicMessage;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The administrator's page of what a completed upgrade from Idno 1.x left behind (the renamed `legacy_` tables, the rows that could not be carried over, the
 * 1.x tables an old process created again) and the deletion of those tables. The class asks for an administrator, and the delete for the form token, before
 * an action runs; reading and deleting are two actions on one address, the one that reads declared first.
 *
 * Reading changes nothing. Deleting needs the field `confirm` to be exactly `delete`, and then the first rule that applies decides: the 1.x tables are back
 * beside the upgrade (nothing is deleted), there are none, the upgrade is not complete, or they are dropped. Every outcome is a message on the next page,
 * and the answer is always a redirect back to the page. The work is `Idno\Upgrade\LegacyTables`, which fetches nothing on a site whose database is not
 * SQL, so the page shows an empty state there.
 */
#[AsController]
#[IsGranted('ROLE_ADMIN')]
final class LegacyTablesController
{
    /** Rejects listed on a page. */
    public const PAGE_SIZE = 100;

    /**
     * Takes what the page draws with and the services it works through.
     *
     * @param \Closure(): LegacyTables $tables Gives the legacy tables service, built only when the page needs it
     * @param \Closure(): LoggerInterface $logger Gives the site's logger, built only when something is logged
     */
    public function __construct(
        private readonly PageRenderer $renderer,
        #[AutowireServiceClosure(LegacyTables::class)]
        private readonly \Closure $tables,
        private readonly SessionMessages $messages,
        private readonly SiteAddresses $addresses,
        private readonly TemplateTranslation $translation,
        #[AutowireServiceClosure(LoggerInterface::class)]
        private readonly \Closure $logger,
    )
    {
    }

    /** The tables, the rejects a page at a time (`offset`, read as text: anything but a whole number past the last reject is the first page) and what a person may do. */
    #[Route('/{lead}admin/legacytables{slash}', name: 'idno_admin_legacytables', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\LegacyTables', settingsPage: true)]
    public function show(PageContext $page): Response
    {
        $tables = ($this->tables)();
        $count = $tables->rejectCount();
        $requested = $page->text('offset');
        $offset = ctype_digit($requested) ? (int) $requested : 0;
        if ($offset >= $count) {
            $offset = 0;
        }
        $restored = $tables->oneXBesideCompletedUpgrade();
        $unresolvedCount = $tables->unresolvedCount();

        return $this->renderer->page($page, [
            'title' => $this->translation->translate('Legacy tables'),
            'body' => $this->renderer->template('admin/legacytables', [
                'available' => $tables->available(),
                'tables' => $tables->present(),
                'deletable' => $tables->deletable(),
                'restored' => $restored,
                'reappeared' => $tables->reappeared(),
                'rejects' => $count > 0 ? $tables->rejects(self::PAGE_SIZE, $offset) : [],
                'reject_count' => $count,
                'offset' => $offset,
                'page_size' => self::PAGE_SIZE,
                // The references the upgrade left as they were: the count and the first of them (each value safe to print)
                'unresolved_count' => $unresolvedCount,
                'unresolved' => $unresolvedCount > 0 ? $tables->unresolved(LegacyTables::UNRESOLVED_LIMIT) : [],
                // The text the template shows beside "these tables cannot be deleted now" (a template does not call a class)
                'restored_message' => $restored ? PublicMessage::oneXBesideCompletedUpgrade()->text : '',
            ]),
        ]);
    }

    /** Deletes the legacy tables when the administrator confirmed and the upgrade allows it; either way says what happened and goes back to the page. */
    #[Route('/{lead}admin/legacytables{slash}', name: 'idno_admin_legacytables_delete', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\LegacyTables', settingsPage: true, methods: ['POST'])]
    public function delete(PageContext $page): Response
    {
        $tables = ($this->tables)();

        if ($page->text('confirm') !== 'delete') {
            $this->messages->addError($this->translation->translate('Nothing was deleted: type delete in the box to confirm.'));
        } elseif ($tables->oneXBesideCompletedUpgrade()) {
            $this->messages->addError($this->translation->translate('Nothing was deleted.') . ' ' . PublicMessage::oneXBesideCompletedUpgrade()->text);
        } elseif ($tables->names() === []) {
            $this->messages->add($this->translation->translate('There were no legacy tables to delete.'));
        } elseif (!$tables->isComplete()) {
            $this->messages->addError($this->translation->translate('Nothing was deleted: the upgrade from Idno 1.x is not complete.'));
        } else {
            $this->drop($tables);
        }

        return $this->renderer->redirect($page, $this->addresses->displayUrl() . 'admin/legacytables/');
    }

    /**
     * Drops the legacy tables and puts the result, or the reason it failed, in a message for the next page; a failure is also logged.
     *
     * @param LegacyTables $tables The legacy tables service to drop them through
     */
    private function drop(LegacyTables $tables): void
    {
        try {
            $dropped = $tables->drop();
            $this->messages->add($this->translation->plural('Deleted %d legacy table: %s.', 'Deleted %d legacy tables: %s.', $dropped, [$dropped, implode(', ', $tables->lastDropped())]));
        } catch (\Throwable $e) {
            ($this->logger)()->error('Could not delete the legacy tables: ' . LegacyDataCopier::clean(get_class($e) . ': ' . $e->getMessage()));
            $done = $tables->lastDropped() === [] ? '' : ' ' . $this->translation->translate('Deleted before the error: %s.', [implode(', ', $tables->lastDropped())]);
            if ($e instanceof LegacyTableReferenced) {
                $this->messages->addError($this->translation->translate('A table outside the Idno 1.x tables refers to the legacy table %s (it has a foreign key into it), so that table cannot be deleted. Deal with the table that refers to it first (the server\'s error log names it), then delete the legacy tables again.', [htmlspecialchars((string) $e->table, ENT_QUOTES)]) . $done);
            } else {
                $this->messages->addError($this->translation->translate('Not every legacy table could be deleted. The error was logged; try again, or see the server\'s error log.') . $done);
            }
        }
    }
}
