<?php

    /**
     * WebSub callback: where hubs verify a subscription and deliver what was published
     */

namespace Idno\Pages\WebSub {

    /**
     * Class to receive pings from WebSub hubs
     */
    class Callback extends \Idno\Common\Page
    {

        /**
         * A field of the hub's request, as `hub.x` or `hub_x` (PHP writes a dot in a name as an
         * underscore): its text, or '' when it is missing or is not text.
         */
        private function hubInput($name)
        {
            return $this->getTextInput('hub.' . $name, $this->getTextInput('hub_' . $name));
        }

        /**
         * The member and the other entity in the address; the page is the site's "gone" page
         * when either does not exist.
         */
        private function parties($subscriptionMustBeMember = false)
        {
            $subscriber   = null;
            $subscription = null;
            if (!empty($this->arguments[0]) && is_string($this->arguments[0])) {
                $subscriber = \Idno\Common\Entity::getByID($this->arguments[0]);
            }
            if (!empty($this->arguments[1]) && is_string($this->arguments[1])) {
                $subscription = \Idno\Common\Entity::getByID($this->arguments[1]);
            }
            if (!($subscriber instanceof \Idno\Entities\User) || empty($subscription)
                || ($subscriptionMustBeMember && !($subscription instanceof \Idno\Entities\User))) {
                $this->goneContent();
            }

            return array($subscriber, $subscription);
        }

        /**
         * A hub verifies a subscription (or an unsubscription) by asking the callback to repeat
         * a challenge. The callback does so only for something the site asked the hub for: the
         * subscription is pending for that mode, and the hub names the topic the site stored.
         */
        function getContent()
        {
            list($subscriber, $subscription) = $this->parties();

            $hub_mode      = $this->hubInput('mode');
            $hub_topic     = $this->hubInput('topic');
            $hub_challenge = $this->hubInput('challenge');

            \Idno\Core\Idno::site()->logging()->debug("WebSub: verification ping");

            $expected = $subscription->pubsub_self;
            if (($hub_mode === 'subscribe' || $hub_mode === 'unsubscribe')
                && strlen($hub_challenge) <= \Idno\Core\WebSub::MAX_CHALLENGE
                && is_string($expected) && $expected !== ''
                && hash_equals($expected, $hub_topic)
            ) {
                $pending = \Idno\Core\WebSub::readPending($subscriber->pubsub_pending);
                // A subscription is in the list by its uuid; an earlier release stored its id for an unsubscription
                $wanted  = array($subscription->getUUID(), (string) $subscription->getID());

                if (\Idno\Core\WebSub::isPending($pending, $hub_mode, $wanted)) {
                    \Idno\Core\WebSub::removePending($pending, $hub_mode, $wanted);
                    $subscriber->pubsub_pending = serialize($pending);
                    if ($hub_mode == 'unsubscribe' && $subscription instanceof \Idno\Entities\User) {
                        \Idno\Core\WebSub::setSecret($subscriber, $subscription, '');
                    }
                    $subscriber->save(true);

                    \Idno\Core\Idno::site()->logging()->debug("WebSub: $hub_mode verified");

                    // The challenge is taken from the request: answer in plain text, and
                    // tell browsers not to guess another type, so it is never run as HTML
                    header('Content-Type: text/plain; charset=utf-8');
                    header('X-Content-Type-Options: nosniff');
                    echo $hub_challenge;
                    exit;
                }
            }

            $this->deniedContent();
        }

        /**
         * A hub delivers content of a feed a member follows. The addresses of members are public,
         * so a delivery counts only for a subscription that exists (the subscriber follows the
         * subscription, which has a hub) and, when the site gave the hub a secret, only with a
         * valid signature. It is handed to the listeners of WebSub::RECEIVED_EVENT.
         */
        function post()
        {
            // Since we've overloaded post, we need to parse the arguments
            $arguments = func_get_args();
            if (!empty($arguments)) {
                $this->arguments = $arguments;
            }

            list($subscriber, $subscription) = $this->parties(true);
            if (!$subscriber->isFollowing($subscription) || empty($subscription->pubsub_hub)) {
                $this->goneContent();
            }

            // Read no more than a download is allowed to be
            $limit = 1024 * 1024 * 10;
            if (!empty(\Idno\Core\Idno::site()->config()->webservice_max_download)) {
                $limit = (int) \Idno\Core\Idno::site()->config()->webservice_max_download;
            }
            $stream = fopen('php://input', 'r');
            $body   = $stream ? (string) stream_get_contents($stream, $limit + 1) : '';
            if ($stream) {
                fclose($stream);
            }
            if (strlen($body) > $limit) {
                $this->setResponse(413);
                http_response_code($this->response);

                return;
            }

            $this->deliver($subscriber, $subscription, $body, $_SERVER['HTTP_X_HUB_SIGNATURE'] ?? null);
        }

        /**
         * Hand a delivery to the listeners of WebSub::RECEIVED_EVENT, unless the subscription has a
         * secret and the delivery is not signed with it.
         *
         * @param  \Idno\Entities\User $subscriber
         * @param  \Idno\Entities\User $subscription
         * @param  string              $body      What the hub sent
         * @param  string|null         $signature The X-Hub-Signature header
         * @return bool Whether the delivery was handed on
         */
        function deliver($subscriber, $subscription, $body, $signature)
        {
            $secret = \Idno\Core\WebSub::getSecret($subscriber, $subscription);
            if ($secret !== '' && !\Idno\Core\WebSub::isSignedWith($secret, $body, $signature)) {
                // Answered as an accepted delivery is, and nothing is done with it
                \Idno\Core\Idno::site()->logging()->debug("WebSub: a delivery with no valid signature was ignored");

                return false;
            }

            \Idno\Core\Idno::site()->logging()->debug("WebSub: content received");

            \Idno\Core\Idno::site()->events()->triggerEvent(
                \Idno\Core\WebSub::RECEIVED_EVENT, array(
                'subscriber'   => $subscriber,
                'subscription' => $subscription,
                'data'         => trim($body)
                )
            );

            return true;
        }

    }

    // The class's name before the protocol was renamed. Deprecated: use \Idno\Pages\WebSub\Callback.
    class_alias('Idno\\Pages\\WebSub\\Callback', 'Idno\\Pages\\Pubsubhubbub\\Callback');

}
