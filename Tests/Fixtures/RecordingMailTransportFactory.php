<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Symfony\Component\Mailer\Transport\AbstractTransportFactory;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\TransportInterface;

/**
 * Test-environment only: the factory MailerFactory is given in the test container (it reads the
 * same DSN the production factory would), so the settings still decide what is recorded.
 */
final class RecordingMailTransportFactory extends AbstractTransportFactory
{
    /** Makes the transport that records mail instead of sending it, for the given DSN. */
    public function create(Dsn $dsn): TransportInterface
    {
        return RecordingMailTransport::forDsn($dsn);
    }

    /** The mail schemes this factory answers for: the ones the production factory reads. */
    protected function getSupportedSchemes(): array
    {
        return ['smtp', 'smtps'];
    }
}
