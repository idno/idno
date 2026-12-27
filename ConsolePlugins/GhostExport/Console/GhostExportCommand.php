<?php

declare(strict_types=1);

namespace ConsolePlugins\GhostExport\Console;

use Idno\Common\ContentType;
use Idno\Common\Entity;
use Idno\Console\CommandTranslator;
use Idno\Core\Template;
use Idno\Entities\User;
use mapkyca\autop\MrClayAutoP;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * `ghost-export [directory] [--force]`: writes the site's posts, and the members who wrote them (with their email addresses), as Ghost's JSON
 * import files, `export-1.json`, `export-2.json`, ... (500 posts each), and prints the path of each.
 *
 * The directory defaults to `var/export/` of the project (created with mode 0700; `var/` is not served over HTTP); the files are written with
 * mode 0600. A directory that is named must exist. It refuses to run when the directory already holds `export-*.json` files, unless `--force`.
 *
 * It reads every post of every content type (there is no signed-in member on the command line, so it reads with access ignored), and writes only what is for anyone to read: a post
 * that is not public, and every post of an account that is being deleted, is left out, and the command says at the end how many were. With
 * `--include-private` the posts that are not public are written too, as drafts that are not for the public (Ghost never publishes them); a draft is
 * always written as a draft. The files hold the email addresses of the authors of the posts they hold. Standard output has the paths and that count.
 */
#[AsCommand(name: 'ghost-export')]
final class GhostExportCommand extends Command
{
    private const POSTS_PER_FILE = 500;

    /** @var array<string, int> member record id => the id the export gives them */
    private array $authorMap = [];

    /** @var list<array<string, mixed>> */
    private array $users = [];

    /** @var array<string, int> tag => the id the export gives it */
    private array $tagMap = [];

    /** @var list<array<string, mixed>> */
    private array $tags = [];

    /**
     * @param CommandTranslator $translator translates the command's texts
     * @param string $projectDir the project's root; the default output folder is `var/export/` under it
     * @param \Closure(): Template $template gives the template service, used to turn addresses and hashtags in a post into links
     * @param \Closure(): \Idno\Core\DataConcierge $database gives the database that the posts and members are read from
     */
    public function __construct(
        private readonly CommandTranslator $translator,
        #[AutowireServiceClosure(Template::class)]
        private readonly \Closure $template,
        #[AutowireServiceClosure(\Idno\Core\DataConcierge::class)]
        private readonly \Closure $database,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    )
    {
        parent::__construct();
    }

    /**
     * Sets the command's description, its optional output directory argument and its `--force` and `--include-private` options.
     */
    protected function configure(): void
    {
        $this->setDescription($this->translator->translate('Exports Idno posts to Ghost\'s Lexical JSON format.'))
            ->addArgument('directory', InputArgument::OPTIONAL, $this->translator->translate('Where to write the files (default: var/export/)'))
            ->addOption('force', null, InputOption::VALUE_NONE, $this->translator->translate('Overwrite files of an earlier export'))
            ->addOption('include-private', null, InputOption::VALUE_NONE, $this->translator->translate('Also write the posts that are not public, as drafts that are not public (they are left out otherwise)'));
    }

    /**
     * Writes the export files and prints the path of each. Returns failure, without writing, when the folder is unusable or
     * already holds export files and `--force` was not given. Status updates are never exported, and neither is a post with no text.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $directory = $this->directory($input, $output);
        if ($directory === null) {
            return Command::FAILURE;
        }
        $template = ($this->template)();

        // Get all the registered content types
        $types = ContentType::getRegisteredClasses();

        // Get all posts
        // (with no signed-in member the site's own access rules show only public posts: the command reads all of them, and decides below what is written)
        $db = ($this->database)();
        $ignoring = $db->setIgnoreAccess(true);
        try {
            $posts = Entity::getFromX($types, [], [], PHP_INT_MAX);
        } finally {
            $db->setIgnoreAccess($ignoring);
        }

        $includePrivate = (bool) $input->getOption('include-private');
        $leftOutClosed = 0;
        $leftOutPrivate = 0;
        $export = [];
        $postCount = 0;
        $page = 1;
        foreach ($posts as $post) {
            if ($postCount === 0) {
                $export = [
                    'data' => [
                        'posts' => [],
                        'tags' => [],
                        'users' => [],
                        'posts_tags' => [],
                    ],
                    'meta' => [
                        'version' => '5.75.1',
                    ],
                ];
                $this->authorMap = [];
                $this->users = [];
                $this->tags = [];
                $this->tagMap = [];
            }

            $safePostId = count($export['data']['posts']);
            $autop = new MrClayAutoP();

            if ($post->getClassName() === 'Status') {
                continue;
            }
            switch ($post->getClassName()) {
                case 'Like':
                    $description = $post->description . '<p>[<a href="' . $post->body . '" class="u-bookmark-of">Link</a>]</p>';
                    $shortDescription = '';
                    break;
                default:
                    $description = $post->getDescription();
                    $shortDescription = $post->getShortDescription();
                    break;
            }

            $body = $autop->process($template->parseURLs($template->parseHashtags($description)));

            if ($body == '') {
                continue;
            }

            // What an account that is being deleted owns is not exported; a post that is not public is left out unless it was asked for
            if (!empty($post->owner) && \Idno\Core\AccountRegistry::isClosed($post->owner)) {
                $leftOutClosed++;
                continue;
            }
            // (a post with an empty audience is not public: nobody but its owner can read it)
            $public = ($post->access ?? '') === 'PUBLIC';
            if (!$public && !$includePrivate) {
                $leftOutPrivate++;
                continue;
            }
            $publishStatus = $post->getPublishStatus();
            $published = $public && (empty($publishStatus) || $publishStatus === 'published');

            $safeAuthorId = $this->safeAuthorId((string) $post->getOwnerID());

            $postObject = [
                'id' => $safePostId,
                'title' => $post->getTitle(),
                'slug' => $post->getSlug(),
                'html' => $body,
                'feature_image' => null,
                'feature_image_alt' => null,
                'feature_image_caption' => null,
                'featured' => 0,
                'type' => substr_count($post->getClassName(), 'StaticPage') ? 'page' : 'post',
                'status' => $published ? 'published' : 'draft',
                'visibility' => $public ? 'public' : 'members',
                'locale' => null,
                'meta_title' => $post->getTitle(),
                'meta_description' => $shortDescription,
                'created_at' => date('Y-m-d\TH:i:sP', $post->created),
                'updated_at' => date('Y-m-d\TH:i:sP', $post->created),
                'published_at' => $published ? date('Y-m-d\TH:i:sP', $post->created) : null,
                'author_id' => $safeAuthorId,
                'email_only' => false,
                'class_name' => $post->getClassName(),
            ];

            $tags = $post->getTags();
            if ($post->getClassName() === 'Like') {
                $tags[] = 'NotableLinks';
            }

            $postObject['tags'] = $tags;

            foreach ($tags as $tag) {
                $export['data']['posts_tags'][] = [
                    'post_id' => $safePostId,
                    'tag_id' => $this->safeTagId((string) $tag),
                    'sort_order' => 0,
                ];
            }

            $export['data']['posts'][] = $postObject;

            $postCount++;

            if ($postCount === self::POSTS_PER_FILE) {
                $this->write($export, $directory . '/export-' . $page . '.json', $output);
                $page++;
                $postCount = 0;
            }
        }
        if ($postCount > 0) {
            $this->write($export, $directory . '/export-' . $page . '.json', $output);
        } elseif ($page === 1) {
            $output->writeln($this->translator->translate('There is nothing to export.'));
        }
        if ($leftOutPrivate > 0) {
            $output->writeln($this->translator->plural('%d post that is not public was left out: use --include-private to write it as a draft.', '%d posts that are not public were left out: use --include-private to write them as drafts.', $leftOutPrivate));
        }
        if ($leftOutClosed > 0) {
            $output->writeln($this->translator->plural('%d post of an account that is being deleted was left out.', '%d posts of accounts that are being deleted were left out.', $leftOutClosed));
        }

        return Command::SUCCESS;
    }

    /**
     * The folder to write into, made if it is the default, or null (after saying why) when the export must not go on.
     */
    private function directory(InputInterface $input, OutputInterface $output): ?string
    {
        $given = $input->getArgument('directory');
        if (is_string($given) && $given !== '') {
            $directory = rtrim($given, '/') === '' ? '/' : rtrim($given, '/');
            if (!is_dir($directory)) {
                $output->writeln('<error>' . $directory . ' is not a directory.</error>');

                return null;
            }
        } else {
            $directory = $this->projectDir . '/var/export';
            if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
                $output->writeln('<error>Could not create ' . $directory . '.</error>');

                return null;
            }
        }
        if (!$input->getOption('force') && glob($directory . '/export-*.json') !== []) {
            $output->writeln('<error>' . $directory . ' already holds export files: use --force to replace them, or name another directory.</error>');

            return null;
        }

        return $directory;
    }

    /**
     * Writes one export file (mode 0600) with the tags and members collected so far, and prints its path.
     *
     * @param array<string, mixed> $export the Ghost export document for this file, with its posts under `data`; its `tags` and `users` are filled in here
     *
     * @throws \RuntimeException when the file cannot be opened for writing
     */
    private function write(array $export, string $file, OutputInterface $output): void
    {
        $export['data']['tags'] = $this->tags;
        $export['data']['users'] = $this->users;
        $json = (string) json_encode($export, JSON_UNESCAPED_UNICODE);

        $handle = @fopen($file, 'wb');
        if ($handle === false) {
            throw new \RuntimeException('Could not write ' . $file . '.');
        }
        chmod($file, 0600);
        fwrite($handle, $json);
        fclose($handle);
        $output->writeln($file);
    }

    /**
     * The export's own number for the member with this record id, adding them to the `users` list the first time they are seen.
     * Null when no such member exists.
     */
    private function safeAuthorId(string $userId): ?int
    {
        $user = User::getByID($userId);
        if (!$user instanceof User) {
            return null;
        }
        $userId = (string) $user->getID();
        if (!isset($this->authorMap[$userId])) {
            $id = count($this->authorMap);
            $this->users[] = [
                'id' => $id,
                'slug' => $user->getHandle(),
                'bio' => '', // Idno bios are too long for Ghost
                'website' => null,
                'created_at' => date('Y-m-d\TH:i:sP', $user->created),
                'email' => $user->email,
                'name' => $user->getName(),
                'profile_image' => $user->getIcon(),
                'roles' => ['Contributor'],
            ];
            $this->authorMap[$userId] = $id;

            return $id;
        }

        return $this->authorMap[$userId];
    }

    /**
     * The export's own number for a tag (its `#` removed), adding it to the `tags` list the first time it is seen.
     */
    private function safeTagId(string $tag): int
    {
        $tag = str_replace('#', '', $tag);
        if (!isset($this->tagMap[$tag])) {
            $id = count($this->tagMap);
            $this->tags[] = [
                'id' => $id,
                'name' => $tag,
                'slug' => $tag,
                'description' => '',
            ];
            $this->tagMap[$tag] = $id;

            return $id;
        }

        return $this->tagMap[$tag];
    }
}
