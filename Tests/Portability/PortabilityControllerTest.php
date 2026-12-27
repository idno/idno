<?php

declare(strict_types=1);

namespace Tests\Portability;

use Idno\Core\Idno;
use Idno\Http\Controller\Portability\JobQueue;
use Idno\Http\Controller\PortabilityController;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\SitePage;
use Idno\Legacy\LegacySiteFacts;
use Idno\Portability\ArchiveExporter;
use Idno\Portability\BloggerImporter;
use Idno\Portability\FeedExporter;
use Idno\Portability\FeedShell;
use Idno\Portability\PortabilityJobs;
use Idno\Portability\WordPressImporter;
use Idno\Security\SessionUser;
use Idno\Storage\CollectionDump;
use Idno\Storage\EntityRepository;
use Idno\Storage\Files\FileStore;
use Idno\Storage\RecordStore;
use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Unit\Http\Controller\Discovery\DiscoveryDoubles;
use Tests\Unit\Http\Page\FixedAddresses;
use Tests\Unit\Http\Page\RecordingMessages;

require_once dirname(__DIR__) . '/Unit/Http/Controller/Discovery/DiscoveryDoubles.php';

/**
 * What the export and import pages tell the administrator or member when the work cannot be done: the server cannot make a zip, the queue refuses a job,
 * a feed cannot be built, an upload cannot be kept. The jobs, the state and the file store are the real classes on doubles of their storage, so what
 * is left behind (a running flag, a stored upload) is read from them.
 */
final class PortabilityControllerTest extends PortabilityTestCase
{
    private RecordingMessages $messages;

    private InMemoryExportState $state;

    private Filesystem $filesystem;

    private FileStore $store;

    private object $queue;

    private object $logger;

    /** Who is making the request: the administrator, unless a test makes it nobody. */
    private ?SessionUser $requester;

    /** @var list<string> */
    private array $temporary = [];

    /**
     * Signs in as the administrator and makes fresh doubles.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->logOn($this->admin());
        $this->freshDoubles();
    }

    /** New doubles for the messages, the state, the store, the queue and the log: a case that runs after another starts from nothing. */
    private function freshDoubles(): void
    {
        $this->requester = new SessionUser('uuid-of-the-admin', 'ada', true);
        $this->messages = new RecordingMessages();
        $this->state = new InMemoryExportState();
        $this->filesystem = new Filesystem(new InMemoryFilesystemAdapter());
        $this->store = new FileStore($this->filesystem, 'uploads');
        $this->queue = new class implements JobQueue {
            public bool $async = false;

            public bool $accepts = true;

            /** @var list<array{string, array<string, mixed>, string}> */
            public array $enqueued = [];

            /**
             * Says whether the queue works in the background, as set by the test.
             */
            public function isAsynchronous(): bool
            {
                return $this->async;
            }

            /**
             * Records the event offered to the queue and answers as the test set.
             *
             * @return bool True when the test has the queue accept jobs.
             */
            public function enqueue(string $event, array $data, string $runAs): bool
            {
                $this->enqueued[] = [$event, $data, $runAs];

                return $this->accepts;
            }
        };
        $this->logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $lines = [];

            /**
             * Keeps the message of each log call.
             *
             * @param mixed $level The severity the caller logged at; not kept.
             */
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = (string) $message;
            }
        };
    }

    /**
     * Deletes the temporary upload files.
     */
    protected function tearDown(): void
    {
        foreach ($this->temporary as $path) {
            @unlink($path);
        }
        parent::tearDown();
    }

    /**
     * Makes an archive exporter over the in-memory file store, whose zip support the test decides.
     *
     * @param bool $zip Whether the server can make a zip.
     */
    private function exporter(bool $zip): ArchiveExporter
    {
        $container = Idno::container();

        return new ArchiveExporter(
            $container->get(EntityRepository::class),
            $this->store,
            $container->get(RecordStore::class),
            $container->get(CollectionDump::class),
            new LegacySiteFacts(Idno::site()->config()),
            $container->get('idno.http_client'),
            static fn () => Idno::container()->get('idno.http_client.remote'),
            $container->get(\Idno\Config\BootConfig::class),
            Idno::site()->logging(),
            static fn (): bool => $zip,
        );
    }

    /**
     * Makes the portability jobs over the doubles of the state, store and log.
     *
     * @param bool $zip Whether the server can make a zip.
     */
    private function jobs(bool $zip = true): PortabilityJobs
    {
        $container = Idno::container();

        return new PortabilityJobs(
            $this->exporter($zip),
            $container->get(WordPressImporter::class),
            $container->get(BloggerImporter::class),
            $this->store,
            $this->state,
            new RecordingNotifier(),
            new LegacySiteFacts(Idno::site()->config()),
            $this->logger,
        );
    }

    /**
     * Makes the portability pages' controller over the doubles, signed in as the requester.
     *
     * @param bool $zip Whether the server can make a zip.
     * @param PortabilityJobs|null $jobs The jobs to use; ones over the doubles when null.
     * @param FeedExporter|null $feeds The feed exporter to use; one over a fixed feed when null.
     */
    private function pages(bool $zip = true, ?PortabilityJobs $jobs = null, ?FeedExporter $feeds = null): PortabilityController
    {
        $security = $this->createMock(\Symfony\Bundle\SecurityBundle\Security::class);
        $security->method('getUser')->willReturn($this->requester);
        $jobs ??= $this->jobs($zip);
        $archives = $this->exporter($zip);
        $feeds ??= new FeedExporter(Idno::container()->get(EntityRepository::class), new LegacySiteFacts(Idno::site()->config()), new class implements FeedShell {
            /**
             * Draws a fixed empty feed.
             */
            public function render(string $title, string $description, string $baseUrl, bool $wxr): string
            {
                return '<rss><channel></channel></rss>';
            }
        }, new \Psr\Log\NullLogger());

        return new PortabilityController(
            DiscoveryDoubles::renderer(DiscoveryDoubles::drawer()),
            $this->queue,
            $this->messages,
            new FixedAddresses(),
            new class implements \Idno\Templating\TemplateTranslation {
                /** The English rule, the count alone when no values are given. */
                public function plural(string $singular, string $plural, int $count, array $subs = []): string
                {
                    return vsprintf($count === 1 || $count === -1 ? $singular : $plural, $subs === [] ? [$count] : $subs);
                }

                /**
                 * Always English.
                 */
                public function locale(): string
                {
                    return 'en_US';
                }

                /**
                 * Fills in the substitutions, if there are any.
                 */
                public function translate(string $text, array $subs = []): string
                {
                    return $subs === [] ? $text : vsprintf($text, $subs);
                }
            },
            $security,
            static fn (): PortabilityJobs => $jobs,
            static fn (): ArchiveExporter => $archives,
            static fn (): FeedExporter => $feeds,
            fn (): object => $this->logger,
        );
    }

    /**
     * Makes the context of a form post to the import page.
     *
     * @param array $fields The posted fields.
     * @param UploadedFile|null $file A file uploaded with the post.
     * @param string $name The form field the file comes in.
     */
    private function page(array $fields = [], ?UploadedFile $file = null, string $name = 'import'): PageContext
    {
        $request = Request::create('/admin/import/', 'POST', $fields, [], $file === null ? [] : [$name => $file]);

        return new PageContext($request, new SitePage('Idno\Pages\Admin\Import', settingsPage: true, methods: ['POST']));
    }

    /**
     * Makes an uploaded file with the given content, kept in a temporary file the test deletes.
     *
     * @param string $content The file's bytes.
     * @param string $name The file name the browser sent.
     */
    private function upload(string $content, string $name = 'export.xml'): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'idno-pages-test-');
        file_put_contents($path, $content);
        $this->temporary[] = $path;

        return new UploadedFile($path, $name, null, null, true);
    }

    /** The kind of each message left for the next page, in order: what was said matters less than whether it was an error. @return list<string> */
    private function kinds(): array
    {
        return array_column($this->messages->messages, 1);
    }

    /** @return list<string> the paths the file store holds */
    private function stored(): array
    {
        return array_map(static fn ($item): string => $item->path(), iterator_to_array($this->filesystem->listContents('/', true), false));
    }

    // ------------------------------------------------------------------ the export

    /** A server with no zip extension is told so and no export is begun: the administrator is not left with "an export is being made" and nothing running. */
    public function testAnArchiveThatTheServerCannotMakeStartsNothing(): void
    {
        $answer = $this->pages(false)->startExport($this->page());

        $this->assertSame('https://example.com/admin/export/', $answer->headers->get('Location'));
        $this->assertSame(['alert-danger'], $this->kinds());
        $this->assertSame([], $this->state->calls, 'no export was begun');
        $this->assertSame([], $this->queue->enqueued);
    }

    /** A queue that refuses the export clears the running flag, so the next click is not told an export is already being made. */
    public function testAQueueThatRefusesTheExportLeavesNothingRunning(): void
    {
        $this->queue->async = true;
        $this->queue->accepts = false;

        $answer = $this->pages()->startExport($this->page());

        $this->assertSame('https://example.com/admin/export/', $answer->headers->get('Location'));
        $this->assertFalse($this->state->inProgress, 'the export is not left running');
        $this->assertSame(['alert-danger'], $this->kinds());
    }

    /** A feed that cannot be built is a message and a redirect back to the page it was asked from, never an empty or half-sent download. */
    public function testAFeedThatCannotBeBuiltIsAMessageAndARedirectNotADownload(): void
    {
        $failing = new FeedExporter(Idno::container()->get(EntityRepository::class), new LegacySiteFacts(Idno::site()->config()), new class implements FeedShell {
            /**
             * Fails as a feed shell that cannot build the feed does.
             */
            public function render(string $title, string $description, string $baseUrl, bool $wxr): string
            {
                throw new \RuntimeException('no shell');
            }
        }, new \Psr\Log\NullLogger());
        $pages = $this->pages(true, null, $failing);

        $member = $pages->accountRss($this->page());
        $administrator = $pages->adminWxr($this->page());

        $this->assertNotInstanceOf(StreamedResponse::class, $member);
        $this->assertSame('https://example.com/account/export/', $member->headers->get('Location'));
        $this->assertSame('https://example.com/admin/export/', $administrator->headers->get('Location'));
        $this->assertSame(['alert-danger', 'alert-danger'], $this->kinds());
        $this->assertNotSame($this->messages->messages[0][0], $this->messages->messages[1][0], 'each page says which export failed');
    }

    /**
     * Catches: a gate that is one day wrong lets a request with nobody behind it start an export or an import: nothing is begun, staged or queued, and the
     * page fails instead of exporting "everyone" or queuing a job for nobody.
     */
    public function testARequestWithNobodyBehindItBeginsNothing(): void
    {
        $this->requester = null;
        $this->queue->async = true;

        foreach ([
            fn () => $this->pages()->startExport($this->page()),
            fn () => $this->pages()->accountRss($this->page()),
            fn () => $this->pages()->adminImportUpload($this->page(['import_type' => 'WordPress'], $this->upload('<rss/>'))),
        ] as $request) {
            try {
                $request();
                $this->fail('a request for nobody was served');
            } catch (\LogicException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame([], $this->state->calls, 'no export was begun');
        $this->assertSame([], $this->queue->enqueued);
        $this->assertSame([], $this->stored(), 'no upload was kept');
    }

    // ------------------------------------------------------------------ the import

    /** A queue that refuses the import takes the upload back out of the store (an administrator-only file nobody will use) and says the import did not start. */
    public function testAQueueThatRefusesTheImportDiscardsTheUploadAndSaysItDidNotStart(): void
    {
        $this->queue->async = true;
        $this->queue->accepts = false;

        $answer = $this->pages()->adminImportUpload($this->page(['import_type' => 'WordPress'], $this->upload('<rss/>')));

        $this->assertSame('https://example.com/admin/import/', $answer->headers->get('Location'));
        $this->assertSame(['alert-danger'], $this->kinds());
        $this->assertCount(1, $this->queue->enqueued, 'it was offered to the queue');
        $this->assertSame([], array_filter($this->stored(), static fn (string $path): bool => str_ends_with($path, '.file')), 'the upload is not kept');
    }

    /** An upload that cannot be kept is told so, queues nothing, and the log names the kind of failure and never its text (which can hold a server path). */
    public function testAnUploadThatCannotBeKeptQueuesNothingAndLogsOnlyTheClass(): void
    {
        $adapter = new class() extends InMemoryFilesystemAdapter {
            /**
             * Fails as a store that cannot write the file does, with a message that holds a server path.
             *
             * @param resource $contents The stream the caller wanted written; not read.
             */
            public function writeStream(string $path, $contents, \League\Flysystem\Config $config): void
            {
                throw \League\Flysystem\UnableToWriteFile::atLocation($path, '/var/secret/uploads is full');
            }
        };
        $this->store = new FileStore(new Filesystem($adapter), 'uploads');
        $this->queue->async = true;

        $answer = $this->pages()->adminImportUpload($this->page(['import_type' => 'WordPress'], $this->upload('<rss/>')));

        $this->assertSame('https://example.com/admin/import/', $answer->headers->get('Location'));
        $this->assertSame(['alert-danger'], $this->kinds());
        $this->assertSame([], $this->queue->enqueued);
        $this->assertCount(1, $this->logger->lines);
        $this->assertStringNotContainsString('/var/secret', $this->logger->lines[0], 'the line holds nothing the failure said');
        $this->assertStringContainsString('FileStoreException', $this->logger->lines[0], 'it names the class of the failure');
    }

    /** An accepted import with the asynchronous queue is handed to the worker as the administrator, and is not also run after the answer. */
    public function testAnImportIsQueuedAsTheAdministratorWhenTheQueueIsAsynchronous(): void
    {
        $this->queue->async = true;
        $page = $this->page(['import_type' => ' Blogger '], $this->upload('<feed/>'));

        $this->pages()->adminImportUpload($page);

        $this->assertCount(1, $this->queue->enqueued);
        [$event, $data, $runAs] = $this->queue->enqueued[0];
        $this->assertSame(PortabilityJobs::IMPORT_EVENT, $event);
        $this->assertSame('blogger', $data['type']);
        $this->assertSame('uuid-of-the-admin', $data['user']);
        $this->assertSame('uuid-of-the-admin', $runAs);
        $this->assertSame([], $page->afterResponseWork(), 'the worker does it, not this request');
        $this->assertSame(['alert-info'], $this->kinds());
    }

    /** Without a worker the import runs after the answer has been sent, not before it: the administrator is not made to wait. */
    public function testAnImportWithTheSynchronousQueueIsLeftToRunAfterTheAnswer(): void
    {
        $page = $this->page(['import_type' => 'WordPress'], $this->upload('<rss/>'));

        $this->pages()->adminImportUpload($page);

        $this->assertSame([], $this->queue->enqueued);
        $this->assertCount(1, $page->afterResponseWork());
        $this->assertCount(1, array_filter($this->stored(), static fn (string $path): bool => str_ends_with($path, '.file')), 'the upload waits for its job');
    }

    /**
     * Every refusal before the upload is kept leaves nothing in the file store and nothing queued: no source, no file,
     * an empty file, one too large for PHP, and one over the most an import reads.
     */
    public function testARefusedUploadStoresAndQueuesNothing(): void
    {
        $huge = (string) tempnam(sys_get_temp_dir(), 'idno-pages-test-');
        $this->temporary[] = $huge;
        $handle = fopen($huge, 'wb');
        ftruncate($handle, WordPressImporter::MAX_BYTES + 1);
        fclose($handle);
        $cases = [
            'no source' => $this->page([], $this->upload('<rss/>')),
            'an unknown source' => $this->page(['import_type' => 'Known'], $this->upload('<rss/>')),
            'no file' => $this->page(['import_type' => 'WordPress']),
            'an empty file' => $this->page(['import_type' => 'WordPress'], $this->upload('')),
            'too large for PHP' => $this->page(['import_type' => 'WordPress'], new UploadedFile($this->upload('x')->getPathname(), 'big.xml', null, UPLOAD_ERR_INI_SIZE, true)),
            'over the most an import reads' => $this->page(['import_type' => 'WordPress'], new UploadedFile($huge, 'huge.xml', null, null, true)),
        ];

        foreach ($cases as $name => $page) {
            // new doubles for each case, so that one case cannot hide what another left behind
            $this->freshDoubles();
            $this->queue->async = true;
            $answer = $this->pages()->adminImportUpload($page);

            $this->assertSame('https://example.com/admin/import/', $answer->headers->get('Location'), $name);
            $this->assertSame(['alert-danger'], $this->kinds(), $name . ' is told to the administrator, once');
            $this->assertSame([], $this->queue->enqueued, $name);
            $this->assertSame([], $this->stored(), $name);
            if ($name === 'over the most an import reads') {
                $this->assertStringContainsString('32', $this->messages->messages[0][0], 'the message names the limit');
            }
        }
    }
}
