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
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * `ghost-export`: writes the site's posts, and the members who wrote them (with their email addresses), as Ghost's JSON import files,
 * `export-1.json`, `export-2.json`, ... (500 posts each), into the folder the command is run from.
 *
 * It reads every post of every content type, whatever its access setting (there is no signed-in member on the command line). Nothing
 * is written to standard output. The files are written wherever the command is run: that must not be a folder the web server serves.
 */
#[AsCommand(name: 'ghost-export')]
final class GhostExportCommand extends Command
{
    private const POSTS_PER_FILE = 500;

    /** @var array<string, int> member uuid => the id the export gives them */
    private array $authorMap = [];

    /** @var list<array<string, mixed>> */
    private array $users = [];

    /** @var array<string, int> tag => the id the export gives it */
    private array $tagMap = [];

    /** @var list<array<string, mixed>> */
    private array $tags = [];

    /**
     * @param \Closure(): Template $template
     */
    public function __construct(
        private readonly CommandTranslator $translator,
        #[AutowireServiceClosure(Template::class)]
        private readonly \Closure $template,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setDescription($this->translator->translate('Exports Idno posts to Ghost\'s Lexical JSON format.'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $template = ($this->template)();

        // Get all the registered content types
        $types = ContentType::getRegisteredClasses();

        // Get all posts
        $posts = Entity::getFromX($types, [], [], PHP_INT_MAX);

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

            $safeAuthorId = $this->safeAuthorId((string) $post->getOwnerID());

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
                'status' => 'published',
                'visibility' => 'public',
                'locale' => null,
                'meta_title' => $post->getTitle(),
                'meta_description' => $shortDescription,
                'created_at' => date('Y-m-d\TH:i:sP', $post->created),
                'updated_at' => date('Y-m-d\TH:i:sP', $post->created),
                'published_at' => date('Y-m-d\TH:i:sP', $post->created),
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
                $export['data']['tags'] = $this->tags;
                $export['data']['users'] = $this->users;

                $json = (string) json_encode($export, JSON_UNESCAPED_UNICODE);
                $json = str_replace(['\n', '\r', '\t'], '', $json);

                file_put_contents('export-' . $page . '.json', $json);

                $page++;
                $postCount = 0;
            }
        }

        return Command::SUCCESS;
    }

    private function safeAuthorId(string $userId): ?int
    {
        if (!isset($this->authorMap[$userId])) {
            $user = User::getByUUID($userId);
            if (!$user) {
                return null;
            }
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
