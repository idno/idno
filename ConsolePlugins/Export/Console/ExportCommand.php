<?php

declare(strict_types=1);

namespace ConsolePlugins\Export\Console;

use Idno\Common\ContentType;
use Idno\Common\Entity;
use Idno\Console\CommandTranslator;
use Idno\Entities\User;
use mapkyca\autop\MrClayAutoP;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `export`: prints the site's posts, and the members who wrote them (with their email addresses), as one JSON document on standard output.
 *
 * It reads every post of every content type, whatever its access setting (there is no signed-in member on the command line; each post's
 * `access` is part of the output), and writes nothing: where the output goes is up to whoever runs it.
 */
#[AsCommand(name: 'export')]
final class ExportCommand extends Command
{
    /** @var array<string, int|null> member record id => the id the export gives them */
    private array $authorMap = [];

    /** @var list<array<string, mixed>> */
    private array $users = [];

    /**
     * @param CommandTranslator $translator translates the command's description
     */
    public function __construct(private readonly CommandTranslator $translator)
    {
        parent::__construct();
    }

    /** Sets the command's translated description. */
    protected function configure(): void
    {
        $this->setDescription($this->translator->translate('Exports Idno posts to a simple JSON format.'));
    }

    /** Prints every post and its author as one JSON document (a Ghost-style export) and returns the console success code. */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->authorMap = [];
        $this->users = [];
        $export = ['posts' => [], 'users' => []];

        // Get all the registered content types
        $types = ContentType::getRegisteredClasses();

        // Initialize autop
        $autop = new MrClayAutoP();

        // Get all posts
        $posts = Entity::getFromX($types, [], [], PHP_INT_MAX);
        foreach ($posts as $post) {
            $postObject = [
                'id' => count($export['posts']),
                'title' => $post->getTitle(),
                'slug' => $post->getSlug(),
                'html' => $autop->process($post->getDescription()),
                'type' => $post->getClassName(),
                'access' => $this->exportedAccess($post->access),
                'meta_title' => $post->getTitle(),
                'meta_description' => $post->getShortDescription(),
                'created_at' => date('Y-m-d\TH:i:sP', $post->created),
                'mf2_object_type' => $post->getActivityStreamsObjectType(),
                'owner_id' => $this->safeAuthorId((string) $post->getOwnerID()),
            ];

            $tags = $post->getTags();
            $tags[] = $post->getActivityStreamsObjectType(); // Adding microformat type so it can be added back in Ghost template
            $postObject['tags'] = str_replace('#', '', $tags);

            $export['posts'][] = $postObject;
        }

        $export['users'] = $this->users;

        // Raw: a post's text such as <info> is not formatting.
        $output->writeln((string) json_encode($export), OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }

    /** The access a post has in the export: `PUBLIC`, `SITE`, or `PRIVATE` for a post limited to a member or group (their record id means nothing to whoever reads the export). */
    private function exportedAccess(mixed $access): string
    {
        if (!is_string($access) || $access === '' || $access === 'PUBLIC') {
            return 'PUBLIC';
        }

        return $access === 'SITE' ? 'SITE' : 'PRIVATE';
    }

    /**
     * The export's own number for the member with this record id, adding them to the `users` list the first time they are seen.
     * Null when no such member exists (the post then has no owner in the export).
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
                'username' => $user->getHandle(),
                'bio' => $user->getDescription(),
                'website' => $user->profile['url'] ?? null,
                'created_at' => date('Y-m-d\TH:i:sP', $user->created),
                'email' => $user->email,
                'name' => $user->getName(),
                'profile_image' => $user->getIcon(),
            ];
            $this->authorMap[$userId] = $id;

            return $id;
        }

        return $this->authorMap[$userId];
    }
}
