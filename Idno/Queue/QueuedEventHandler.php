<?php

declare(strict_types=1);

namespace Idno\Queue;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Triggers a queued event as the user it was queued for, in the site's language, after reading again whether the site is private. A user that no longer exists is an error
 * and nothing is triggered. Whatever is thrown (\Error included) is thrown on, so that Messenger
 * moves the message to the failure transport; nobody is left logged on either way.
 */
#[AsMessageHandler]
final class QueuedEventHandler
{
    /**
     * Builds the handler with what triggers events, signs in a user, sets the site's language and rereads whether the site is private.
     */
    public function __construct(
        private readonly EventTrigger $events,
        private readonly UserContext $users,
        private readonly SiteLanguageContext $language,
        private readonly SitePrivacyContext $privacy,
    )
    {
    }

    /**
     * Runs one queued event and returns what its listeners answered. Throws whatever the event throws, so that
     * the message goes to the failure transport.
     */
    public function __invoke(QueuedEvent $message): mixed
    {
        // What the event may announce to other servers depends on whether the site is private NOW, not when the worker started
        $this->privacy->refresh();

        return $this->users->runAs($message->runAs, fn (): mixed => $this->language->run(fn (): mixed => $this->events->trigger($message->event, $message->data)));
    }
}
