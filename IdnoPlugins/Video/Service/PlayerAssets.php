<?php

declare(strict_types=1);

namespace IdnoPlugins\Video\Service;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Which of the plugin's files a request has already been given. A page that shows videos loads the style sheet once, and the stream player once,
 * however many videos it shows, and a page with no video loads neither: the player's template asks, and the first ask of a request is the one that
 * is answered yes.
 */
final class PlayerAssets
{
    /** @var \WeakMap<Request, array<string, true>> */
    private \WeakMap $given;

    /**
     * @param RequestStack $requests gives the request being answered, which each file is claimed for
     */
    public function __construct(private readonly RequestStack $requests)
    {
        $this->given = new \WeakMap();
    }

    /** Whether this is the first time this request asks for the file: only then is it to be loaded. With no request (a draw outside one) it is always. */
    /**
     * Whether this is the first time this request asks for the file. Only then is it to be loaded.
     * With no request (a draw outside one) the answer is always yes.
     */
    public function claim(string $name): bool
    {
        $request = $this->requests->getCurrentRequest();
        if ($request === null) {
            return true;
        }
        $already = $this->given[$request] ?? [];
        if (isset($already[$name])) {
            return false;
        }
        $already[$name] = true;
        $this->given[$request] = $already;

        return true;
    }
}
