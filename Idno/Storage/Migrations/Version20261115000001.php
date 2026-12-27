<?php

declare(strict_types=1);

namespace Idno\Storage\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * An empty migration that stands for the indexed fields: it has no SQL of its own. The upgrade
 * (Idno\Upgrade\UpgradeRunner) holds back the NEWEST pending migration, whichever it is, and runs every
 * other one. It then creates the indexes the entity classes declare (#[IndexedField]) and records the
 * held-back migration only once nothing is left to create. Until then the schema counts as not current
 * and the schema gate stays closed, so an upgrade stopped between the baseline and the indexes is
 * carried on by the next one. Later migrations exist, so this one is recorded with the baseline and the
 * newest migration is the one held back.
 *
 * A new #[IndexedField] declaration on a first-party class ships with a new empty migration like this
 * one, with its own version. Being the newest, it makes existing sites create the index on upgrade.
 */
final class Version20261115000001 extends AbstractMigration
{
    /**
     * What the migration is, as shown when migrations are listed.
     */
    public function getDescription(): string
    {
        return 'An empty migration of the indexed fields (no SQL; it was the one the upgrade held back until the indexes existed, while it was the newest).';
    }

    /**
     * This migration has no SQL, so there is nothing to wrap in a transaction.
     */
    public function isTransactional(): bool
    {
        return false;
    }

    /**
     * Does nothing: the migration only marks the indexed fields as reconciled.
     */
    public function up(Schema $schema): void
    {
        // Nothing (see the class comment).
    }

    /**
     * Refuses to undo the migration.
     */
    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('A marker of reconciled indexes is not undone.');
    }
}
