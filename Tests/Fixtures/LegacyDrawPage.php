<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Idno\Common\Page;
use Idno\Core\Idno;

/**
 * Test-environment only (registered by TestEventHooks): a legacy page that draws, answers and forwards the way the pages of
 * the site do, for each `case` of the request. The fixture controller `SitePageFixtureController` does the same for each case
 * through `PageRenderer`, and `SitePageDrawingTest` compares the two answers. Keep each case here and there identical. The directories
 * that have a shell of their own have a class of their own (LegacyAdminDrawPage, LegacyAccountDrawPage): a page is a settings page by its class.
 */
class LegacyDrawPage extends Page
{
    /** Answer the request as the `case` input says: draw a page, send a cache or conditional header, queue a message, answer with an error status, throw an exception or redirect. */
    public function getContent()
    {
        $t = Idno::site()->template();
        $case = (string) $this->getInput('case', 'draw');
        switch ($case) {
            case 'drawmessage':
                Idno::site()->session()->addMessage('A message to be shown once');
                // no break
            case 'draw':
                $t->__(['title' => 'A drawn page', 'description' => 'A page drawn for a test.', 'body' => $t->__(['offset' => 0])->draw('pages/home/blurb')])->drawPage();
                break;
            case 'cached':
                $this->setLastModifiedHeader(1700000000);
                $t->__(['title' => 'A drawn page', 'description' => 'A page drawn for a test.', 'body' => $t->__(['offset' => 0])->draw('pages/home/blurb')])->drawPage();
                break;
            case 'conditional':
                // a page that answers a conditional request: the gatekeeper first, as a permalink does, then the date it sends
                $this->lastModifiedGatekeeper(1700000000);
                $this->setLastModifiedHeader(1700000000);
                $t->__(['title' => 'A drawn page', 'description' => 'A page drawn for a test.', 'body' => $t->__(['offset' => 0])->draw('pages/home/blurb')])->drawPage();
                break;
            case 'conditional-page':
                // through the current page, as legacy code and templates ask it (a controller's page answers the same call)
                Idno::site()->currentPage()->lastModifiedGatekeeper(1700000000);
                Idno::site()->currentPage()->setLastModifiedHeader(1700000000);
                $t->__(['title' => 'A drawn page', 'description' => 'A page drawn for a test.', 'body' => $t->__(['offset' => 0])->draw('pages/home/blurb')])->drawPage();
                break;
            case 'conditional-missing':
                // a page with no date (a record with no `updated`): it has no change to compare with and is always sent
                $missing = null;
                Idno::site()->currentPage()->lastModifiedGatekeeper($missing);
                $t->__(['title' => 'A drawn page', 'description' => 'A page drawn for a test.', 'body' => $t->__(['offset' => 0])->draw('pages/home/blurb')])->drawPage();
                break;
            case 'queue-message':
                // a message for the next page that is drawn, and an answer that draws none
                Idno::site()->session()->addMessage('A message to be shown once');
                echo 'queued';
                break;
            case 'no-cache':
                $this->setNoCache();
                $t->__(['title' => 'A drawn page', 'description' => 'A page drawn for a test.', 'body' => $t->__(['offset' => 0])->draw('pages/home/blurb')])->drawPage();
                break;
            case 'permalink':
                $this->setPermalink();
                $user = Idno::site()->session()->currentUser();
                if ($user) {
                    $this->setOwner($user);
                }
                $t->__(['title' => 'A drawn page', 'description' => 'A page drawn for a test.', 'body' => $t->__(['offset' => 0])->draw('pages/home/blurb')])->drawPage();
                break;
            case 'notfound':
                $this->noContent();
                break;
            case 'gone':
                $this->goneContent();
                break;
            case 'denied':
                $this->deniedContent((string) $this->getInput('title', ''));
                break;
            case 'error':
                $this->exception(self::brokenPage());
                break;
            case 'technical':
                $this->exception(self::technicalPage());
                break;
            // Cases that stop the page by a call or an exception, as the pages of the site do: `SitePageDrawingTest` compares each with the controller's
            case 'throw-missing':
                $this->noContent();
                break;
            case 'throw-gone':
                $this->goneContent();
                break;
            case 'throw-denied':
                $this->deniedContent((string) $this->getInput('title', ''));
                break;
            case 'throw-redirect':
                $this->forward((string) $this->getInput('to', ''));
                break;
            case 'throw-runtime':
                throw self::brokenPage();
            case 'throw-technical':
                throw self::technicalPage();
            case 'throw-echo':
                echo 'Output before the exception. ';
                throw self::brokenPage();
            case 'throw-error':
                throw self::phpError();
            case 'throw-5xx':
                throw self::unavailable();
            case 'throw-4xx':
                throw new \Symfony\Component\HttpKernel\Exception\BadRequestHttpException('A bad request');
            case 'redirect201':
                $this->setResponse(201);
                $this->forward((string) $this->getInput('to', ''));
                break;
            case 'redirect':
                $this->forward((string) $this->getInput('to', ''));
                break;
        }
    }

    /**
     * The exception of the `error` case, made in one place so that both pages show the same file and line.
     */
    public static function brokenPage(): \RuntimeException
    {
        return new \RuntimeException('Broken <b>page</b>');
    }

    /**
     * The exception of the `technical` case: one whose message is for whoever maintains the site, not for a visitor.
     */
    public static function technicalPage(): \Idno\Exceptions\TechnicalException
    {
        return new \Idno\Exceptions\TechnicalException('Broken <b>query</b> on idno_entities');
    }

    /**
     * The \Error of the `throw-error` case: a TypeError, as a typo in a page makes.
     */
    public static function phpError(): \TypeError
    {
        return new \TypeError('A PHP <b>type</b> error in the page');
    }

    /**
     * The exception of the `throw-5xx` case: a server error an HTTP exception names.
     */
    public static function unavailable(): \Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException
    {
        return new \Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException(null, 'Down for <b>maintenance</b>');
    }
}
