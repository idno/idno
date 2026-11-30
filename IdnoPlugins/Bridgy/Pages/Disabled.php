<?php

namespace IdnoPlugins\Bridgy\Pages {

    use Idno\Common\Page;
    use IdnoPlugins\Bridgy\ConnectionState;

    class Disabled extends Page
    {

        function getContent()
        {
            $site = \Idno\Core\Idno::site();
            $user = $site->session()->currentUser();
            // These are set when this is the callback from Bridgy; the state ties it to the member's own account page (ConnectionState).
            $service = $this->getTextInput('service');

            if ($user && $service !== '' && $this->getTextInput('result') === 'success') {
                $problem = ConnectionState::record($user, $service, $this->getTextInput('state'), 'disabled', $this->getTextInput('user'), $this->getTextInput('key'));
                if ($problem !== null) {
                    $site->session()->addErrorMessage($problem);
                }
            }

            $this->forward($site->config()->getDisplayURL() . 'account/bridgy/');
        }

    }

}
