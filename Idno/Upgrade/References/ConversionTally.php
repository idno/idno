<?php

declare(strict_types=1);

namespace Idno\Upgrade\References;

/**
 * What the conversion of references has written since the converter was built: rows rewritten, settings written, files marked, references listed. A second
 * run over converted data leaves every count at zero.
 */
final class ConversionTally
{
    public int $rows = 0;

    public int $settings = 0;

    public int $filesMarked = 0;

    public int $filesMissing = 0;

    public int $filesClaimed = 0;

    /** Files the posts attach that were left unconverted on purpose (the administrator chose to go on without them). */
    public int $filesSkipped = 0;

    public int $listed = 0;

    /**
     * Everything written: zero when the run changed nothing.
     */
    public function writes(): int
    {
        return $this->rows + $this->settings + $this->filesMarked + $this->listed;
    }
}
