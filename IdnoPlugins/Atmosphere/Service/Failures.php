<?php

declare(strict_types=1);

namespace IdnoPlugins\Atmosphere\Service;

use Idno\Entities\User;
use Idno\Http\Page\LogText;
use IdnoPlugins\Atmosphere\ATProtoClient;
use IdnoPlugins\Atmosphere\Main;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * What is done when writing to a member's PDS fails: the failure is logged, and kept for the member's settings page. It is never passed on, so a post
 * is saved whatever the PDS answers.
 *
 * The log line holds the exception's message, which is the client's own (the status and the name of the error of a refusal, never the server's words,
 * and no token or proof). The stored failure holds a kind and the HTTP status and error name only.
 */
#[Autoconfigure(public: true)]
final class Failures
{
    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    public function record(string $what, \Throwable $e, User $user, ?ATProtoClient $client): void
    {
        $this->logger->error('Atmosphere: ' . $what . ': ' . LogText::clean($e->getMessage()));

        try {
            // Tell the member on their settings page, and keep what the client learned (a refreshed token, a new nonce)
            $user->standardsitesync_failure = Main::describeFailure($e) + ['at' => time()];
            if ($client !== null) {
                Main::saveATProtoSessionForUser($user, $client->getSession());
            } else {
                $user->save();
            }
        } catch (\Throwable) {
            // Nothing more can be done here
        }
    }
}
