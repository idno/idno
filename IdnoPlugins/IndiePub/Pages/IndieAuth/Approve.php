<?php

namespace IdnoPlugins\IndiePub\Pages\IndieAuth {

    class Approve extends \Idno\Common\Page
    {

        function postContent()
        {
            if (!($user = \Idno\Core\site()->session()->currentUser())) {
                $this->setResponse(403);
                echo 'You must be logged in to approve IndieAuth requests.';
                exit;
            }

            $me           = $this->getInput('me');
            $client_id    = $this->getInput('client_id');
            $redirect_uri = $this->getInput('redirect_uri');
            $state        = $this->getInput('state');
            $scope        = $this->getInput('scope');
            $code_challenge        = $this->getInput('code_challenge');
            $code_challenge_method = $this->getInput('code_challenge_method');

            // The code vouches for the member who approves, and for nobody else: it is issued
            // for that member's own address, whatever the form says
            if (!Auth::isAddressOfMember($me, $user)) {
                $this->setResponse(403);
                echo 'You can only approve a sign-in as yourself.';
                exit;
            }
            $me = $user->getIndieAuthURL();

            if ($problem = Auth::clientError($client_id, $redirect_uri)) {
                $this->setResponse(400);
                echo $problem;
                exit;
            }

            if ($problem = Auth::challengeError($code_challenge, $code_challenge_method)) {
                $this->setResponse(400);
                echo $problem;
                exit;
            }

            $code = Auth::issueCode($user, array(
                'me'           => $me,
                'redirect_uri' => $redirect_uri,
                'scope'        => $scope,
                'state'        => $state,
                'client_id'    => $client_id,
                'code_challenge'        => (string) $code_challenge,
                'code_challenge_method' => (string) $code_challenge_method,
            ));

            if (strpos($redirect_uri, '?') === false) {
                $redirect_uri .= '?';
            } else {
                $redirect_uri .= '&';
            }

            $redirect_uri .= http_build_query(array(
                'code'  => $code,
                'state' => $state,
                'me'    => $me,
            ));

            $this->forward($redirect_uri);
        }
    }
}
