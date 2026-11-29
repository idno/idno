<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Portability;

use Idno\Http\Controller\File\FileStream;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SessionMessages;
use Idno\Http\Page\SiteAddresses;
use Idno\Portability\ArchiveExporter;
use Idno\Portability\FeedExporter;
use Idno\Portability\PortabilityJobs;
use Idno\Templating\TemplateTranslation;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The pages for taking a site's content out: a member's export page and its two feeds, and the administrator's export page, the start of a full archive
 * and its two feeds. The one implementation `PortabilityController` calls; each page asks for the member or the administrator, and a POST for the form
 * token, before it runs, so nothing here checks who is asking.
 *
 * A feed is the RSS or the WordPress (WXR) document of the requester's own posts (a member's pages) or of every member's (the administrator's), with the
 * private posts and drafts left out unless the box was ticked (`allposts`, read as text as PHP read it: a value PHP takes for false is no). The document is
 * made first, into a stored copy, so that its length is known and a failure is told to the person with a message and a redirect back to the page; the answer
 * is then that copy sent a piece at a time, never held in memory, as a download.
 *
 * Starting a full archive asks, in order: whether the server can make a zip, whether another export is running (one at a time), and then, with the
 * asynchronous queue, hands the job to the worker, or, without it, makes the archive after the answer has been sent. Either way the administrator is
 * sent to the export page, which shows the archive when it is made.
 */
final class PortabilityPages
{
    /**
     * @param \Closure(): PortabilityJobs  $jobs
     * @param \Closure(): ArchiveExporter  $archives
     * @param \Closure(): FeedExporter     $feeds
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
    )
    {
    }

    /** A member's export page: the forms for the two feeds. */
    public function accountExport(PageContext $page): Response
    {
        return $this->renderer->page($page, [
            'title' => $this->translation->translate('Export Data'),
            'body' => $this->renderer->template('account/export', []),
        ]);
    }

    /** The administrator's export page: the forms for the two feeds and the full archive, with the one that has been made or the notice that one is being made. */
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
    public function generateRedirect(PageContext $page): Response
    {
        return $this->renderer->redirect($page, $this->addresses->configuredUrl() . 'admin/export/');
    }

    /**
     * Starts the full archive. In order: the server must be able to make a zip, no other export may be running, and then the job is handed to the worker
     * (the asynchronous queue) or run after the answer has been sent. The answer is the redirect to the export page whatever happens, with the message
     * that says what did.
     */
    public function startExport(PageContext $page): Response
    {
        $back = $this->addresses->displayUrl() . 'admin/export/';
        $jobs = ($this->jobs)();

        if (!($this->archives)()->zipAvailable()) {
            $this->messages->addError($this->translation->translate('The full archive needs the PHP zip extension, which this server does not have.'));

            return $this->renderer->redirect($page, $back);
        }

        // One export at a time
        if (!$jobs->beginExport()) {
            $this->messages->addError($this->translation->translate('An export is already being made. Please wait for it to finish: we will email you.'));

            return $this->renderer->redirect($page, $back);
        }

        $user = (string) $this->security->getUser()?->getUserIdentifier();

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
     * The RSS or WXR download of the requester's posts (`$ofTheRequester`: a member's) or of every member's (the administrator's).
     */
    public function feed(PageContext $page, bool $ofTheRequester, bool $wxr): Response
    {
        // (the document is made here, not in the answer: it can take a long time)
        set_time_limit(0);

        $everything = $page->text('allposts');
        $hidePrivate = $everything === '' || $everything === '0';
        $uuid = $ofTheRequester ? (string) $this->security->getUser()?->getUserIdentifier() : null;
        $stream = ($this->feeds)()->stream($hidePrivate, $uuid, $wxr);

        if (!is_resource($stream)) {
            $this->messages->add($this->translation->translate(match (true) {
                $ofTheRequester && $wxr => 'There was a problem generating your WXR export. Please try again later.',
                $ofTheRequester => 'There was a problem generating your export. Please try again later.',
                $wxr => 'There was a problem generating the WXR export. Please try again later.',
                default => 'There was a problem generating the export. Please try again later.',
            }), 'alert-danger');

            return $this->renderer->redirect($page, $this->addresses->displayUrl() . ($ofTheRequester ? 'account/export/' : 'admin/export/'));
        }

        $size = (int) (fstat($stream)['size'] ?? 0);
        $response = new StreamedResponse(static function () use ($stream): void {
            FileStream::endOutputBuffers(); // so that the document is sent as it is read, not held
            fpassthru($stream);
            fclose($stream);
        }, 200);
        $response->headers->set('Content-Type', $wxr ? 'application/xml' : 'text/rss;charset=UTF-8');
        $response->headers->set('Content-Disposition', 'attachment; filename=' . ($ofTheRequester ? 'user_export' : 'export') . ($wxr ? '.xml' : '.rss'));
        $response->headers->set('Content-Length', (string) $size);
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
