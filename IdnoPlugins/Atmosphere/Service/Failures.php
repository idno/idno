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
    /**
     * Takes the logger that failed writes are logged to.
     */
    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    /**
     * Logs a failed write and keeps what the member should be told on their settings page.
     *
     * `$what` says what was being done, `$e` is what went wrong, and `$client` carries anything the client learned along the way
     * (a refreshed token, a new nonce), which is kept too. Nothing is thrown from here, so the post that was being saved is not lost.
     */
    public function record(string $what, \Throwable $e, User $user, ?ATProtoClient $client): void
    {
        $this->logger->error('Atmosphere: ' . $what . ': ' . LogText::clean($e->getMessage()));

        try {
            // Tell the member on their settings page, and keep what the client learned (a refreshed token, a new nonce). Written onto the member as
            // stored now, and only while they are still connected: see Main::keepSession().
            Main::keepSession($user, $client, Main::describeFailure($e) + ['at' => time()]);
        } catch (\Throwable) {
            // Nothing more can be done here
        }
    }
}
