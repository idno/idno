<?php

declare(strict_types=1);

namespace Idno\Storage\Files;

use Psr\Log\LoggerInterface;

/**
 * Finds the folder of the site's files (`FilesFolderChoice`) and says what it could not do in the log, in words that name no request data (a
 * folder's name from the listing has its control characters replaced and its length bounded). It answers; keeping the answer (the site
 * setting `file_path_host`) is the caller's. Each warning is given once a process.
 */
final class FilesFolderSettler
{
    private const NAME_LENGTH = 80;

    private const NAMES = 5;

    /** @var array<string, true> */
    private array $warned = [];

    public function __construct(
        private readonly FilesFolderChoice $choice,
        private readonly LoggerInterface $logger,
    )
    {
    }

    /**
     * @param list<string>             $candidates
     * @param \Closure(): list<string> $proofs
     *
     * @return FilesFolderResult a failed lookup is a result of kind `FAILED`: it decides nothing
     */
    public function settle(array $candidates, bool $searchCandidates, \Closure $proofs): FilesFolderResult
    {
        try {
            $result = $this->choice->choose($candidates, $searchCandidates, $proofs);
        } catch (FileStoreException) {
            $this->warnOnce('failed', 'The folder of the site\'s files could not be found because the upload directory or the site\'s records could not be read. Add the setting file_path_host with the name of the folder that holds the site\'s files to the site\'s configuration to stop the lookup.');

            return new FilesFolderResult(null, FilesFolderChoice::FAILED, []);
        }
        if ($result->kind === FilesFolderChoice::AMBIGUOUS) {
            $this->warnOnce('several', 'Files of the site are in several folders of the upload directory (' . self::names($result->others) . ') and none is named after the site\'s address, so reads use the address\'s own folder. Add the setting file_path_host with the name of the folder that holds the site\'s files to the site\'s configuration; until then uploads are refused.');
        } elseif ($result->kind === FilesFolderChoice::HELD && $result->others !== []) {
            $this->warnOnce('split', 'The site\'s files are in several folders (' . self::names([(string) $result->folder, ...$result->others]) . '). The folder ' . self::names([(string) $result->folder]) . ' is used (the address\'s own first, then the addresses the site had before). Move the files into one folder and set the setting file_path_host to its name.');
        }

        return $result;
    }

    private function warnOnce(string $kind, string $message): void
    {
        if (!isset($this->warned[$kind])) {
            $this->warned[$kind] = true;
            $this->logger->warning($message);
        }
    }

    /**
     * @param list<string> $names
     */
    private static function names(array $names): string
    {
        $shown = array_map(static fn (string $name): string => substr((string) preg_replace('/[^\x20-\x7e]/', '?', $name), 0, self::NAME_LENGTH), array_slice($names, 0, self::NAMES));

        return implode(', ', $shown) . (count($names) > self::NAMES ? ', ...' : '');
    }
}
