<?php

namespace IdnoPlugins\Bridgy\Pages {

    use Idno\Common\Page;
    use IdnoPlugins\Bridgy\ConnectionState;

    class Enabled extends Page
    {

        function getContent()
        {
            $site = \Idno\Core\Idno::site();
            $user = $site->session()->currentUser();
            // These are set when this is the callback from Bridgy; the state ties it to the member's own account page (ConnectionState).
            $service = $this->getTextInput('service');
            $result  = $this->getTextInput('result');

            if ($user && $service !== '') {
                if ($result === 'success') {
                    $problem = ConnectionState::record($user, $service, $this->getTextInput('state'), 'enabled', $this->getTextInput('user'), $this->getTextInput('key'));
                } else {
                    // Bridgy reports the connection was not made: the status is off, and what was stored before stays.
                    $problem = ConnectionState::record($user, $service, $this->getTextInput('state'), 'disabled', '', '');
                }
                if ($problem !== null) {
                    $site->session()->addErrorMessage($problem);
                }
            }

            $this->forward($site->config()->getDisplayURL() . 'account/bridgy/');
        }

    }

}
