<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Account;

use Idno\Core\UrlValidator;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SessionMessages;
use Idno\Templating\TemplateTranslation;
use Idno\Translation\TranslatedText;
use Symfony\Component\HttpFoundation\Response;

/**
 * The follow bookmarklet: a signed-in member gives the address of a person's site, the site fetches that page, reads the people it describes (their
 * microformats `h-card`s) and offers each in a form, and the form follows the one the member chooses. The one implementation `FollowController` calls; each
 * action asks for a signed-in member the site lets write before it runs, and the POST for the session's form token, so nothing here checks who is asking.
 *
 * `profiles()`: the address is read as text and must be an http or https one; the page is fetched through the REMOTE client (`Follows::fetch()`: private
 * and reserved addresses are refused on every hop). A page that describes nobody is offered as one person, named by its title, with a warning. Everything
 * the page says about a person is another site's word: the template escapes it.
 *
 * `follow()`: the person is the member of this site or the person followed before whom the address names; else, for an address of ANOTHER site that is an
 * http or https one, a person of that site is made from the form's name, nickname and email address. The member follows them, and is told so, or that they
 * followed them already, or that it could not be stored; the answer is a redirect to the site's home page.
 *
 * Whatever is wrong with what the member sent (no address, a page that cannot be fetched or read, an address that names nobody) is a message on the
 * following settings page at status 400: never the 500 page, and nothing is reported or mailed. Every field is read as text.
 */
final class FollowPages
{
    /** The longest address a message repeats. */
    private const SHOWN = 200;

    /**
     * Takes what the follow pages draw with and store through: the renderer, the follow service, member settings, session messages and translation.
     */
    public function __construct(
        private readonly PageRenderer $renderer,
        private readonly Follows $follows,
        private readonly MemberSettings $members,
        private readonly SessionMessages $messages,
        private readonly TemplateTranslation $translation,
    )
    {
    }

    /** Fetches the page the member typed the address of, and offers the people it describes. */
    public function profiles(PageContext $page): Response
    {
        $address = UrlValidator::httpUrl($page->text('u'));
        $content = $address === '' ? null : $this->follows->fetch($address);
        if ($content === null || $content === '') {
            return $this->refused($page, $this->say('Sorry, %s could not be retrieved!', [self::shown($address !== '' ? $address : $page->text('u'))]));
        }
        $items = $this->follows->items($content, $address);
        if ($items === null) {
            return $this->refused($page, $this->say('Sorry, there was a problem parsing the page!'));
        }

        $cards = ProfileCards::in($items);
        if ($cards === []) {
            // nobody is marked up on the page: offer the page itself, to be filled in by hand
            $cards = [ProfileCards::fallback(ProfileCards::title($content), $address)];
            $this->messages->addError($this->translation->translate('Page did not contain any <a href="http://microformats.org/wiki/microformats-2">Microformats</a> markup... doing my best with what I have!'));
        }

        $body = '';
        foreach ($cards as $card) {
            $body .= $this->renderer->template('account/settings/following/mf2user', ['mf2' => $card]);
        }

        return $this->renderer->page($page, ['title' => $this->translation->translate('Found users'), 'body' => $body]);
    }

    /** Follows the person the form chose. */
    public function follow(PageContext $page): Response
    {
        $address = trim($page->text('uuid'));
        if ($address === '' || $address === '0') {
            return $this->refused($page, $this->say('No UUID, please try that again!'));
        }

        $person = $this->follows->known($address);
        if ($person === null && !$this->follows->isOnThisSite($address) && UrlValidator::httpUrl($address) !== '') {
            $person = $this->follows->createRemote($address, $page->text('name'), $page->text('nickname'), $page->text('email'));
            if ($person === null) {
                return $this->refused($page, $this->say('There was a problem saving the new remote user.'));
            }
        }
        if ($person === null) {
            return $this->refused($page, $this->say("Sorry, that user doesn't exist!"));
        }

        switch ($this->follows->follow($this->members->currentMember(), $person)) {
            case FollowOutcome::Followed:
                $this->messages->add($this->escaped('You are now following %s', [$this->follows->nameOf($person)]));
                break;
            case FollowOutcome::AlreadyFollowing:
                $this->messages->addError($this->escaped("You're already following %s", [$this->follows->nameOf($person)]));
                break;
            case FollowOutcome::NotSaved:
                $this->messages->addError($this->say('There was a problem saving that you are following %s.', [$this->follows->nameOf($person)]));
                break;
        }

        return $this->renderer->redirect($page);
    }

    /** The following settings page, with the message, at status 400. */
    private function refused(PageContext $page, string $message): Response
    {
        $this->messages->addError($message);

        return $this->renderer->page($page, [
            'title' => $this->translation->translate('Following settings'),
            'body' => $this->renderer->template('account/settings/following', []),
        ], 400);
    }

    /** A message is markup: escaped whole, so that what a member or another site supplied in it is text. @param array<int, string> $subs */
    private function say(#[TranslatedText] string $text, array $subs = []): string
    {
        return $this->escaped($text, $subs);
    }

    /**
     * Translates a text and escapes it for markup.
     *
     * @param string $text The English text to translate
     * @param array<int, string> $subs The values that replace the `%s` places in the text, in order
     *
     * @return string The translated text with its HTML special characters escaped
     */
    private function escaped(#[TranslatedText] string $text, array $subs = []): string
    {
        return htmlentities($this->translation->translate($text, $subs), ENT_QUOTES, 'UTF-8');
    }

    /** An address as a message repeats it: bounded, with control characters left out. */
    private static function shown(string $address): string
    {
        $clean = (string) preg_replace('/[\x00-\x1f\x7f]/', '', $address);

        return mb_strlen($clean) > self::SHOWN ? mb_substr($clean, 0, self::SHOWN) . '...' : $clean;
    }
}
