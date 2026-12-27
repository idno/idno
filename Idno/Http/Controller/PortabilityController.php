<?php

declare(strict_types=1);

namespace Idno\Http\Controller;

use Idno\Http\Controller\File\FileStream;
use Idno\Http\Controller\Portability\JobQueue;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SessionMessages;
use Idno\Http\Page\SiteAddresses;
use Idno\Http\Page\SitePage;
use Idno\Http\Page\UploadState;
use Idno\Portability\ArchiveExporter;
use Idno\Portability\FeedExporter;
use Idno\Portability\PortabilityJobs;
use Idno\Portability\WordPressImporter;
use Idno\Templating\TemplateTranslation;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The pages for taking a site's content out: a member's export page and its two feeds, and the administrator's export page, the start of a full archive,
 * its two feeds and the import page. A member's export page and its two feeds are account pages (a signed API request is refused) that ask for a member;
 * the administrator's pages are settings pages that ask for an administrator (a browser session: a signed API request is never one). Each gate is the
 * action's, because the two kinds share the class, and each asks for its gate, and a POST for the form token, before it runs, so nothing here checks who is
 * asking. Each feed and the start are POSTs, with the session's form token the lifecycle checks; the start's address answers a GET with a redirect to the
 * export page.
 *
 * A feed is the RSS or the WordPress (WXR) document of the requester's own posts (a member's pages) or of every member's (the administrator's), with the
 * private posts and drafts left out unless the box was ticked (`allposts`, read as text as PHP read it: a value PHP takes for false is no). The document is
 * made first, into a stored copy, so that its length is known and a failure is told to the person with a message and a redirect back to the page; the answer
 * is then that copy sent a piece at a time, never held in memory, as a download.
 *
 * Starting a full archive asks, in order: whether the server can make a zip, whether another export is running (one at a time), and then, with the
 * asynchronous queue, hands the job to the worker, or, without it, makes the archive after the answer has been sent. Either way the administrator is
 * sent to the export page, which shows the archive when it is made.
 *
 * The import page takes a WordPress or Blogger export as an upload. Nothing starts unless there is a source to read the file as and a file PHP received,
 * that can be opened, is not empty and is not more than an import reads: each refusal is a message and a redirect back to the page, with nothing stored. The
 * upload waits in the file store, where only administrators can fetch it, until the import has run, which is the worker's (the asynchronous queue) or is done
 * after the answer has been sent.
 */
#[AsController]
final class PortabilityController
{
    /**
     * Takes the services the export and import pages use; the four that are closures are built only when a request needs them.
     *
     * @param \Closure(): PortabilityJobs $jobs     Gives the service that runs and tracks the archive and import jobs.
     * @param \Closure(): ArchiveExporter $archives Gives the service that writes the full archive.
     * @param \Closure(): FeedExporter    $feeds    Gives the service that writes a member's feed exports.
     * @param \Closure(): LoggerInterface $logger   Gives the site's logger.
     */
    public function __construct(
        private readonly PageRenderer $renderer,
        private readonly JobQueue $queue,
        private readonly SessionMessages $messages,
        private readonly SiteAddresses $addresses,
        private readonly TemplateTranslation $translation,
        private readonly Security $security,
        #[AutowireServiceClosure(PortabilityJobs::class)]
        private readonly \Closure $jobs,
        #[AutowireServiceClosure(ArchiveExporter::class)]
        private readonly \Closure $archives,
        #[AutowireServiceClosure(FeedExporter::class)]
        private readonly \Closure $feeds,
        #[AutowireServiceClosure(LoggerInterface::class)]
        private readonly \Closure $logger,
    )
    {
    }

    /** A member's export page: the forms for the two feeds. */
    #[Route('/{lead}account/export{slash}', name: 'idno_account_export', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Account\Export', accountPage: true)]
    #[IsGranted('ROLE_USER')]
    public function accountExport(PageContext $page): Response
    {
        return $this->renderer->page($page, [
            'title' => $this->translation->translate('Export Data'),
            'body' => $this->renderer->template('account/export', []),
        ]);
    }

    /** The administrator's export page: the forms for the two feeds and the full archive, with the one that has been made or the notice that one is being made. */
    #[Route('/{lead}admin/export{slash}', name: 'idno_admin_export', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Export', settingsPage: true)]
    #[IsGranted('ROLE_ADMIN')]
    public function adminExport(PageContext $page): Response
    {
        // (an archive that is a week old is removed here: nothing else would)
        $state = ($this->jobs)()->exportState();

        return $this->renderer->page($page, [
            'title' => $this->translation->translate('Export data'),
            'body' => $this->renderer->template('admin/export', [
                'export_last_requested' => $state['created'],
                'export_in_progress' => $state['inProgress'],
                'export_filename' => $state['filename'],
                'export_file_id' => $state['fileId'],
                'zip_available' => ($this->archives)()->zipAvailable(),
            ]),
        ]);
    }

    /** A GET of the address the archive is started from: the export page. */
    #[Route('/{lead}admin/export/generate{slash}', name: 'idno_admin_export_generate', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Export\Generate', settingsPage: true)]
    #[IsGranted('ROLE_ADMIN')]
    public function generateRedirect(PageContext $page): Response
    {
        return $this->renderer->redirect($page, $this->addresses->configuredUrl() . 'admin/export/');
    }

    /**
     * Starts the full archive. In order: the server must be able to make a zip, no other export may be running, and then the job is handed to the worker
     * (the asynchronous queue) or run after the answer has been sent. The answer is the redirect to the export page whatever happens, with the message
     * that says what did.
     */
    #[Route('/{lead}admin/export/generate{slash}', name: 'idno_admin_export_start', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Export\Generate', settingsPage: true, methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function startExport(PageContext $page): Response
    {
        $back = $this->addresses->displayUrl() . 'admin/export/';
        $jobs = ($this->jobs)();

        if (!($this->archives)()->zipAvailable()) {
            $this->messages->addError($this->translation->translate('The full archive needs the PHP zip extension, which this server does not have.'));

            return $this->renderer->redirect($page, $back);
        }

        // (asked first: nothing is begun for nobody)
        $user = $this->requester();

        // One export at a time
        if (!$jobs->beginExport()) {
            $this->messages->addError($this->translation->translate('An export is already being made. Please wait for it to finish: we will email you.'));

            return $this->renderer->redirect($page, $back);
        }

        if ($this->queue->isAsynchronous()) {
            if (!$this->queue->enqueue(PortabilityJobs::EXPORT_EVENT, ['user' => $user], $user)) {
                $jobs->cancelExport();
                $this->messages->addError($this->translation->translate("We couldn't start your export. Please try again."));
            }

            return $this->renderer->redirect($page, $back);
        }

        // (made after the answer has been sent, with no time limit)
        $page->afterResponse(static function () use ($jobs, $user): void {
            $jobs->runExport($user);
        });

        return $this->renderer->redirect($page, $back);
    }

    /**
     * Sends a member's own posts as an RSS download. A POST with the form token, for a signed-in member.
     */
    #[Route('/{lead}account/export/rss{slash}', name: 'idno_account_export_rss', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Account\Export\RSS', accountPage: true, methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function accountRss(PageContext $page): Response
    {
        return $this->feed($page, true, false);
    }

    /**
     * Sends a member's own posts as a WordPress (WXR) download. A POST with the form token, for a signed-in member.
     */
    #[Route('/{lead}account/export/wxr{slash}', name: 'idno_account_export_wxr', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Account\Export\WXR', accountPage: true, methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function accountWxr(PageContext $page): Response
    {
        return $this->feed($page, true, true);
    }

    /**
     * Sends every member's posts as an RSS download. A POST with the form token, for an administrator.
     */
    #[Route('/{lead}admin/export/rss{slash}', name: 'idno_admin_export_rss', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Export\RSS', settingsPage: true, methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function adminRss(PageContext $page): Response
    {
        return $this->feed($page, false, false);
    }

    /**
     * Sends every member's posts as a WordPress (WXR) download. A POST with the form token, for an administrator.
     */
    #[Route('/{lead}admin/export/wxr{slash}', name: 'idno_admin_export_wxr', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Export\WXR', settingsPage: true, methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function adminWxr(PageContext $page): Response
    {
        return $this->feed($page, false, true);
    }

    /**
     * The RSS or WXR download of the requester's posts (`$ofTheRequester`: a member's) or of every member's (the administrator's).
     */
    private function feed(PageContext $page, bool $ofTheRequester, bool $wxr): Response
    {
        // (the document is made here, not in the answer: it can take a long time)
        set_time_limit(0);

        $everything = $page->text('allposts');
        $hidePrivate = $everything === '' || $everything === '0';
        $member = $ofTheRequester ? $this->requester() : null;
        $stream = ($this->feeds)()->stream($hidePrivate, $member, $wxr);

        if (!is_resource($stream)) {
            $this->messages->add(match (true) {
                $ofTheRequester && $wxr => $this->translation->translate('There was a problem generating your WXR export. Please try again later.'),
                $ofTheRequester => $this->translation->translate('There was a problem generating your export. Please try again later.'),
                $wxr => $this->translation->translate('There was a problem generating the WXR export. Please try again later.'),
                default => $this->translation->translate('There was a problem generating the export. Please try again later.'),
            }, 'alert-danger');

            return $this->renderer->redirect($page, $this->addresses->displayUrl() . ($ofTheRequester ? 'account/export/' : 'admin/export/'));
        }

        $size = (int) (fstat($stream)['size'] ?? 0);
        $response = new StreamedResponse(static function () use ($stream): void {
            FileStream::endOutputBuffers(); // so that the document is sent as it is read, not held
            fpassthru($stream);
            fclose($stream);
        }, 200);
        $response->headers->set('Content-Type', $wxr ? 'application/xml' : 'application/rss+xml;charset=UTF-8');
        $response->headers->set('Content-Disposition', 'attachment; filename=' . ($ofTheRequester ? 'user_export' : 'export') . ($wxr ? '.xml' : '.rss'));
        $response->headers->set('Content-Length', (string) $size);
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    /** The import page: the forms for a WordPress and a Blogger file. Leftovers of an import that was killed are removed when it is loaded. */
    #[Route('/{lead}admin/import{slash}', name: 'idno_admin_import', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Import', settingsPage: true)]
    #[IsGranted('ROLE_ADMIN')]
    public function adminImport(PageContext $page): Response
    {
        ($this->jobs)()->sweep();

        return $this->renderer->page($page, [
            'title' => $this->translation->translate('Import data'),
            'body' => $this->renderer->template('admin/import', []),
        ]);
    }

    /** Takes an uploaded export and starts its import; the answer is the redirect to the import page, with the message that says what happened. */
    #[Route('/{lead}admin/import{slash}', name: 'idno_admin_import_upload', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Import', settingsPage: true, methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function adminImportUpload(PageContext $page): Response
    {
        $back = $this->addresses->displayUrl() . 'admin/import/';
        $refuse = fn (string $message): Response => $this->refused($page, $back, $message);

        // Nothing starts unless there is a file to import and a source to read it as: the importers are never called without one.
        $type = strtolower(trim($page->text('import_type')));
        if (!in_array($type, PortabilityJobs::IMPORT_TYPES, true)) {
            return $refuse($this->translation->translate('Choose where your file comes from: WordPress or Blogger.'));
        }

        $upload = $page->file('import');
        if ($upload->state === UploadState::Missing) {
            return $refuse($this->translation->translate('You need to upload an import file to continue.'));
        }
        if ($upload->state === UploadState::TooLarge) {
            return $refuse($this->translation->translate('That file is larger than this server accepts for uploads. Export a shorter period, and import the files one after another.'));
        }
        if (!$upload->received() || $upload->size === 0 || !is_readable($upload->path)) {
            return $refuse($this->translation->translate("We couldn't open the file you uploaded. Please try again."));
        }
        if ($upload->size > WordPressImporter::MAX_BYTES) {
            return $refuse($this->translation->translate('That file is larger than %d MB, which is the most an import reads. Export a shorter period, and import the files one after another.', [WordPressImporter::MAX_BYTES / 1048576]));
        }

        // (asked before anything is kept: nothing is staged for nobody)
        $user = $this->requester();

        // The upload waits in the file store (where only administrators can fetch it) until the import has run.
        $jobs = ($this->jobs)();
        try {
            $staged = $jobs->stageUpload($upload->path, $upload->name);
        } catch (\Throwable $e) {
            ($this->logger)()->error('An import upload could not be kept: ' . get_class($e));

            return $refuse($this->translation->translate("We couldn't keep the file you uploaded. Please try again."));
        }

        // With the asynchronous queue the worker does the import; without it, it is done after this answer.
        if ($this->queue->isAsynchronous()) {
            if (!$this->queue->enqueue(PortabilityJobs::IMPORT_EVENT, ['user' => $user, 'file' => $staged, 'type' => $type], $user)) {
                $jobs->discardUpload($staged);

                return $refuse($this->translation->translate("We couldn't start your import. Please try again."));
            }
        } else {
            $page->afterResponse(static function () use ($jobs, $user, $staged, $type): void {
                $jobs->runImport($user, $staged, $type);
            });
        }
        $this->messages->add($this->translation->translate("Your import has started. We'll email you when it's done."));

        return $this->renderer->redirect($page, $back);
    }

    /** Adds an error message and redirects back to the page the form came from. */
    private function refused(PageContext $page, string $back, string $message): Response
    {
        $this->messages->addError($message);

        return $this->renderer->redirect($page, $back);
    }

    /**
     * The record id of the member whose request this is. The controller's gate makes a request with nobody unreachable; the check keeps a future mistake in the gate
     * from exporting "everyone" or queuing a job for nobody.
     */
    private function requester(): string
    {
        $id = (string) $this->security->getUser()?->getUserIdentifier();
        if ($id === '') {
            throw new \LogicException('An export or an import is only made for a signed-in member.');
        }

        return $id;
    }
}
