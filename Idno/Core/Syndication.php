<?php

    /**
     * The registry of services a post can be copied to (syndication, as in POSSE: Publish Own Site,
     * Syndicate Elsewhere).
     *
     * A plugin for a social network registers its service here with registerService(), and registers
     * each account a member has connected with registerServiceAccount(). When a post is published, the
     * `syndicate` event reads which services and accounts the member ticked on the form and queues one
     * `post/<content type>/<service>` event for each. The plugin listens for that event and does the
     * posting.
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Core {

    /**
     * The registry of services a post can be copied to, and of the member accounts connected to them; it queues one event per chosen service when a post is published.
     */
    class Syndication extends \Idno\Common\Component
    {

        /** @var array<string, string[]> Service names keyed by the content type they can syndicate. */
        public $services = array();

        /** @var array<string, array[]> Connected accounts (`username`, `name`, and any extra properties) keyed by service. */
        public $accounts = array();

        /** @var array<string, callable> For each service, a function answering "does the current user have this service enabled?" */
        public $checkers = array();

        /**
         * Nothing to set up. Services register themselves as plugins load.
         */
        function init()
        {
        }

        /**
         * Listens for the `syndicate` event. For each service or account the member chose on the
         * posting form (the `syndication` input), it queues a `post/<content type>/<service>` event
         * carrying the event's data, plus `syndication_account` when a single account was chosen
         * (false when a whole service was). Does nothing outside a page, since there is no form to read.
         */
        function registerEventHooks()
        {
            \Idno\Core\Idno::site()->events()->addListener(
                'syndicate', function (\Idno\Core\Event $event) {

                    $eventdata = $event->data();
                    if (!empty($eventdata['object'])) {
                        $content_type = $eventdata['object']->getActivityStreamsObjectType();
                        // The services to syndicate to are chosen in the request for the current page.
                        // Outside a page (a script, a cron job) there is none, so nothing is chosen.
                        $page = \Idno\Core\Idno::site()->currentPage();
                        if ($page && ($services = \Idno\Core\Idno::site()->syndication()->getServices($content_type))) {
                            if ($selected_services = $page->getInput('syndication')) {
                                if (!empty($selected_services) && is_array($selected_services)) {
                                    foreach ($selected_services as $selected_service) {
                                        $eventdata['syndication_account'] = false;
                                        if (in_array($selected_service, $services)) {
                                            site()->queue()->enqueue('default', 'post/' . $content_type . '/' . $selected_service, $eventdata);
                                        } else if ($implied_service = $this->getServiceByAccountString($selected_service)) {
                                            $eventdata['syndication_account'] = $this->getAccountFromAccountString($selected_service);
                                            site()->queue()->enqueue('default', 'post/' . $content_type . '/' . $implied_service, $eventdata);
                                        }
                                    }
                                }
                            }
                        }
                    }

                }
            );
        }

        /**
         * The services registered for a content type, or for all content types when none is given.
         * Other code can add or remove services through the `syndication/services/get` event.
         *
         * @param  string|false $content_type For example `note`.
         * @return string[] Lower-case service names, without duplicates.
         */
        function getServices($content_type = false)
        {
            $services = [];

            if (!empty($content_type)) {
                if (!empty($this->services[$content_type])) {
                    $services = $this->services[$content_type];
                }
            } else {
                if (!empty($this->services)) {
                    foreach ($this->services as $service) {
                        $services = array_merge($services, $service);
                    }
                }

            }

            $services = Idno::site()->events()->triggerEvent('syndication/services/get', ['services' => $services], $services);

            return array_unique($services);
        }

        /**
         * The service an account string belongs to. An account string is `service::username`, as the
         * syndication buttons on the posting form send it.
         *
         * @param  string $account_string The `service::username` string
         * @return string|false The service name, or false when no registered account matches.
         */
        function getServiceByAccountString($account_string)
        {
            if ($accounts = $this->getServiceAccountsByService()) {
                foreach ($accounts as $service => $account_list) {
                    foreach ($account_list as $listed_account) {
                        if ($account_string == $service . '::' . $listed_account['username']) {
                            return $service;
                        }
                    }
                }
            }

            return false;
        }

        /**
         * Every registered account, keyed by service. Other code can add or remove accounts through
         * the `syndication/accounts/get` event.
         *
         * @return array<string, array[]> Each service's name with its accounts; empty when none is registered
         */
        function getServiceAccountsByService()
        {
            $accounts = [];

            if (!empty($this->accounts)) {
                $accounts = $this->accounts;
            }

            $accounts = Idno::site()->events()->triggerEvent('syndication/accounts/get', ['accounts' => $accounts], $accounts);

            return $accounts;
        }

        /**
         * The username part of an account string (`service::username`).
         *
         * @param  string $account_string The `service::username` string
         * @return string|false False when no registered account matches.
         */
        function getAccountFromAccountString($account_string)
        {
            if ($service = $this->getServiceByAccountString($account_string)) {
                return str_replace($service . '::', '', $account_string);
            }

            return false;
        }

        /**
         * Registers a service that posts can be syndicated to. Also adds the service's own form
         * fragment, `content/syndication/<service>`, to the `content/syndication` template, so its
         * button shows on the posting form. Registering a service twice is harmless.
         *
         * @param string   $service       The name of the service.
         * @param callable $checker       A function that will return true if the current user has the service enabled; false otherwise
         * @param array    $content_types An array of content types that the service supports syndication for
         */
        function registerService($service, callable $checker, $content_types = array('article', 'note', 'event', 'rsvp', 'reply'))
        {
            $service = strtolower($service);
            if (!empty($content_types)) {
                foreach ($content_types as $content_type) {
                    if (empty($this->services[$content_type])) {
                        $this->services[$content_type] = [];
                    }
                    if (!in_array($service, $this->services[$content_type]) || empty($this->services[$content_type])) {
                        $this->services[$content_type][] = $service;
                    }
                }
            }
            $this->checkers[$service] = $checker;
            \Idno\Core\Idno::site()->template()->extendTemplate('content/syndication', 'content/syndication/' . $service);
        }

        /**
         * Registers an account on a service as available to syndicate to. The service itself must also
         * have been registered. An account already registered under the same username is replaced.
         *
         * @param string $service          The name of the service.
         * @param string $username         The username or user identifier on the service.
         * @param string $display_name     A human-readable name for this account.
         * @param array  $other_properties An optional list of additional properties to include in the account record
         */
        function registerServiceAccount($service, $username, $display_name, $other_properties=array())
        {
            $service = strtolower($service);
            if (!empty($this->accounts[$service])) {
                foreach ($this->accounts[$service] as $idx => $account) {
                    if ($account['username'] == $username) {
                        unset($this->accounts[$service][$idx]); // Remove existing entry if it exists, so fresher one can be added
                    }
                }
            }
            $this->accounts[$service][] = array_merge($other_properties, ['username' => $username, 'name' => $display_name]);
        }

        /**
         * Lets an already registered service syndicate one more content type. Does nothing if no
         * service has registered that content type yet, or the service already has it.
         *
         * @param string $service      The name of the registered service
         * @param string $content_type The content type to add, for example `note`
         */
        function addServiceContentType($service, $content_type)
        {
            if (!empty($this->services[$content_type]) && !in_array($service, $this->services[$content_type])) {
                $this->services[$content_type][] = $service;
            }
        }

        /**
         * The accounts registered for a service.
         *
         * @param  string $service The name of the service
         * @return array[]|false False when the service has no accounts.
         */
        function getServiceAccounts($service)
        {
            if (!empty($this->accounts[$service])) {
                return $this->accounts[$service];
            }

            return false;
        }

        /**
         * Every registered account as a `service::username` string, the form the syndication
         * buttons send back.
         *
         * @return string[] One `service::username` string per account; empty when none is registered
         */
        function getServiceAccountStrings()
        {
            $strings = [];
            if ($services = $this->getServiceAccountsByService()) {
                foreach ($services as $service_name => $service) {
                    foreach ($service as $account) {
                        $strings[] = $service_name . '::' . $account['username'];
                    }
                }
            }

            return $strings;
        }

        /**
         * Every registered account as a `uid` (the `service::username` string) and a display `name`
         * such as "Ben on Mastodon", for building the choices on the posting form.
         *
         * @return list<array{uid: string, name: string}> One entry per account; empty when none is registered
         */
        function getServiceAccountData()
        {
            $data = [];
            if ($services = $this->getServiceAccountsByService()) {
                foreach ($services as $service_name => $service) {
                    foreach ($service as $account) {
                        $data[] = [
                            'uid'  => $service_name . '::' . $account['username'],
                            'name' => $account['name'] . ' on ' . ucwords($service_name),
                        ];
                    }
                }
            }

            return $data;
        }

        //function triggerSyndication

        /**
         * Whether the signed-in member has a service enabled, by asking the checker the service
         * registered. False for a service that was never registered.
         *
         * @param  string $service The name of the service
         * @return bool True when the service's checker says the signed-in member has it enabled, false when it does not or the service was never registered
         */
        function has($service)
        {
            if (!array_key_exists($service, $this->checkers)) {
                return false;
            }
            $checker = $this->checkers[$service];

            return $checker();
        }

    }

}
