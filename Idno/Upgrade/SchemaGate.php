<?php

declare(strict_types=1);

namespace Idno\Upgrade;

/**
 * Whether the legacy application may boot on the site's database: the gate is closed while the
 * schema is not current (see SchemaStatus::closesTheGate()). Idno\Kernel asks it when it boots, in a
 * kernel that would boot the legacy application; the status is computed when first asked and kept
 * for the life of this object (one per container, so once per request or console run).
 *
 * Constructing it queries nothing.
 */
final class SchemaGate
{
    /** What the entry points that cannot serve the upgrade (Idno/start.php, the console) say while the gate is closed. */
    public const CLOSED_MESSAGE = 'Idno\'s database needs an upgrade: load the site in a browser or run php bin/console idno:upgrade';

    private ?SchemaStatus $status = null;

    /**
     * Keeps the source of the database's status; nothing is queried until the status is asked for.
     */
    public function __construct(private readonly SchemaState $state)
    {
    }

    /**
     * What the database is (SchemaStatus), worked out on the first call and kept after that.
     */
    public function status(): SchemaStatus
    {
        return $this->status ??= $this->state->status();
    }

    /**
     * What an entry point that cannot serve the upgrade page says on stderr while the gate is closed:
     * the message that names `idno:import:mongo` for a site configured for MongoDB, otherwise
     * CLOSED_MESSAGE.
     */
    public function closedMessage(): string
    {
        return $this->status() === SchemaStatus::MongoRetired ? PublicMessage::mongoRetired()->text : self::CLOSED_MESSAGE;
    }

    /**
     * Whether the legacy application must not boot yet: the schema needs an upgrade, or the database cannot be used at all.
     */
    public function closed(): bool
    {
        return $this->status()->closesTheGate();
    }

    /**
     * Whether the status has been computed (by the kernel's boot); asking this computes nothing.
     */
    public function asked(): bool
    {
        return $this->status !== null;
    }

    /**
     * For an unsupported database server: what is required and what was found; otherwise null.
     */
    public function refusal(): ?PublicMessage
    {
        $this->status();

        return $this->state->refusal();
    }
}
