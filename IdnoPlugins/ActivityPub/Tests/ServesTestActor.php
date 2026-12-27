<?php

namespace IdnoPlugins\ActivityPub\Tests {

    use Idno\Core\Webservice;
    use Symfony\Component\HttpClient\MockHttpClient;
    use Symfony\Component\HttpClient\Response\MockResponse;

    /**
     * For tests of the inbox, which fetches the sender's actor document for the public key to check a
     * signature with: a remote server that answers for one actor, with one key, and for any other documents
     * a test gives it. The site's HTTP clients are replaced by mocks (Webservice::useClient()), so nothing is
     * sent anywhere, and every request the inbox makes is recorded as "METHOD url".
     */
    trait ServesTestActor
    {

        /// The address of the actor, a documentation address that no real server answers for
        private static $actor = 'http://203.0.113.10/actor';

        /// PEM of the key that signs the actor's deliveries
        private static $privateKey;

        /// @var string[] "METHOD url" of each request the remote client was sent
        private $remoteRequests = [];

        /**
         * Make the key pair that signs the actor's deliveries: keeps the private key in self::$privateKey and returns the public key.
         *
         * @return string The public key in PEM form
         */
        private static function makeActorKey()
        {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            openssl_pkey_export($key, self::$privateKey);

            return openssl_pkey_get_details($key)['key'];
        }

        /**
         * An actor document, with one key
         *
         * @param string      $id      The actor's address
         * @param string      $pem     Its public key
         * @param string|null $keyId   The key's id (the actor's address and #main-key if null)
         * @param array       $changes Members of the document to replace
         *
         * @return array The actor document, ready to be served as JSON
         */
        private static function actorDocument($id, $pem, $keyId = null, array $changes = [])
        {
            return array_replace(
                [
                    'id'                => $id,
                    'type'              => 'Person',
                    'preferredUsername' => 'fixture',
                    'inbox'             => $id . '/inbox',
                    'publicKey'         => [
                        'id'           => $keyId ?? $id . '#main-key',
                        'owner'        => $id,
                        'publicKeyPem' => $pem,
                    ],
                ], $changes
            );
        }

        /**
         * Make the remote client answer for the actor with the given public key.
         *
         * @param string $publicKeyPem The actor's public key in PEM form, which the inbox checks signatures with
         * @param array  $changes      Members of the actor document to replace (an `id` that is not its address, say)
         */
        private function serveActor($publicKeyPem, array $changes = [])
        {
            $document = self::actorDocument(self::$actor, $publicKeyPem, null, $changes);
            $document['inbox'] = 'http://203.0.113.10/inbox';
            $this->serveDocuments([self::$actor => $document]);
        }

        /**
         * Make the remote client answer GETs of these addresses (the fragment left out). An answer is a document
         * (an array with an `id`), or the address of a redirect (a string), or a list of answers, one per request
         * and the last repeated. Any other GET is a 404; anything else (a delivery) is answered 202.
         *
         * @param array $answers address => answer
         */
        private function serveDocuments(array $answers)
        {
            $this->remoteRequests = [];
            $asked = [];
            $remote = new MockHttpClient(
                function (string $method, string $url) use ($answers, &$asked): MockResponse {
                    $this->remoteRequests[] = $method . ' ' . $url;
                    if ($method !== 'GET') {
                        return new MockResponse('', ['http_code' => 202]);
                    }
                    if (!array_key_exists($url, $answers)) {
                        return new MockResponse('', ['http_code' => 404]);
                    }
                    $answer = $answers[$url];
                    if (is_array($answer) && array_is_list($answer)) {
                        $nth = $asked[$url] = ($asked[$url] ?? -1) + 1;
                        $answer = $answer[min($nth, count($answer) - 1)];
                    }
                    if (is_string($answer)) {
                        return new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: ' . $answer]]);
                    }

                    return new MockResponse(json_encode($answer), ['http_code' => 200, 'response_headers' => ['Content-Type: application/activity+json']]);
                }
            );
            Webservice::useClient(new MockHttpClient(new MockResponse('', ['http_code' => 404])), $remote);
        }

        /** Put the site's HTTP clients back, so later tests send nothing through the mocks. */
        private function stopServingActor()
        {
            Webservice::useClient(null);
        }
    }

}
