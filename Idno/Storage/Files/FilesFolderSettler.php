<?php

declare(strict_types=1);

namespace Idno\Storage\Files;

use Psr\Log\LoggerInterface;

/**
 * Finds the folder of the site's files (`FilesFolderChoice`) and says what it could not do in the log, in words that name no request data.
 * It answers; keeping the answer (the site setting `file_path_host`) is the caller's.
 */
final class FilesFolderSettler
{
    private bool $warnedOfSeveral = false;

    public function __construct(
        private readonly FilesFolderChoice $choice,
        private readonly LoggerInterface $logger,
    )
    {
    }

    /**
     * @param list<string> $candidates folder names, the best first: the address's own host, then the hosts of its previous addresses
     *
     * @return FilesFolderResult a failed lookup is a result of kind `FAILED`: it decides nothing
     */
    public function settle(array $candidates): FilesFolderResult
    {
        try {
            $result = $this->choice->choose($candidates);
        } catch (FileStoreException $e) {
            $this->logger->warning('The folder of the site\'s files could not be found because the upload directory could not be read; it is tried again at the next request. ' . $e->getMessage());

            return new FilesFolderResult(null, FilesFolderChoice::FAILED, []);
        }
        if ($result->kind === FilesFolderChoice::AMBIGUOUS && !$this->warnedOfSeveral) {
            $this->warnedOfSeveral = true;
            $this->logger->warning('The upload directory has files in several folders (' . implode(', ', $result->others) . ') and none is named after the site\'s address. The address\'s own folder is used. Add the setting file_path_host with the name of the folder that holds the site\'s files to the site\'s configuration.');
        }

        return $result;
    }
}
