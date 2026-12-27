<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Core\Idno;
use Idno\Http\Page\AddedHeaders;
use Idno\Http\Page\DrawnPage;
use Idno\Http\Page\ExactShellDrawer;
use Idno\Http\Page\PageDrawer;
use Idno\Templating\ShellHeaders;

/**
 * Draws a site page with the site's template object (`Idno::site()->template()`), as a legacy page did
 * (`$t->__([...])->draw(...)`, `->drawPage()`). It is built with the page renderer but reads the legacy application only when something is
 * drawn. Drawing a whole page also gathers the headers PHP was given while the page was drawn, so that the response can send them.
 */
final class LegacyPageDrawer implements PageDrawer, ExactShellDrawer
{
    /**
     * Builds the drawer with the place the headers PHP was given while drawing are read from.
     */
    public function __construct(private readonly HeaderQueue $php = new PhpHeaders())
    {
    }

    /**
     * The template type the request is being drawn in (`default`, `json`, `rss`, and so on).
     */
    public function templateType(): string
    {
        return (string) Idno::site()->template()->getTemplateType();
    }

    /**
     * Whether the request is a signed or token API request, not a browser session.
     */
    public function isApiRequest(): bool
    {
        return (bool) Idno::site()->session()->isAPIRequest();
    }

    /**
     * Closes the browser's session for the rest of the request, so a slow draw does not hold up the member's other requests.
     */
    public function finishSession(): void
    {
        Idno::site()->session()->finishEarly();
    }

    /**
     * For a site that has `forward_trace` on: the line saying where a redirect was made and by what, which is also written to the debug log. Null when the setting is off or
     * the frames hold no caller.
     */
    public function forwardTrace(?array $frames): ?string
    {
        $site = Idno::site();
        if (empty($site->config()->forward_trace) || empty($frames[1])) {
            return null;
        }
        $trace = '';
        if (!empty($frames[0])) {
            $trace .= "Forward at {$frames[0]['file']}:{$frames[0]['line']}";
        }
        $file = !empty($frames[1]['file']) ? $frames[1]['file'] : 'UNKNOWN';
        $line = !empty($frames[1]['line']) ? $frames[1]['line'] : 'xxx';
        $trace .= ", called by {$frames[1]['function']} in {$file}:{$line}";
        $site->logging()->debug($trace);

        return $trace;
    }

    /**
     * The site's address as it is shown, from the configuration.
     */
    public function displayUrl(): string
    {
        return (string) Idno::site()->config()->getDisplayURL();
    }

    /**
     * The address with the query variable set to the value.
     */
    public function urlWithVar(string $name, string $value, string $url): string
    {
        return (string) Idno::site()->template()->getURLWithVar($name, $value, $url);
    }

    /**
     * Draws one template with the variables, on the site's template object, and returns the markup.
     */
    public function drawTemplate(string $name, array $vars): string
    {
        return (string) Idno::site()->template()->__($vars)->draw($name);
    }

    /**
     * Draws one template with the variables added to the ones already set, on a copy of the site's template object, so the variables are not kept afterwards.
     */
    public function drawTemplateOnACopy(string $name, array $vars): string
    {
        $template = Idno::site()->template();

        return (string) $template->withVars(array_merge($template->vars, $vars))->draw($name);
    }

    /**
     * Draws the page in the named shell and returns its body with the headers and any status the draw set.
     */
    public function drawPage(array $vars, int $status, string $shell = 'shell'): DrawnPage
    {
        return $this->draw($vars, $status, $shell, false);
    }

    /**
     * Draws the page in the named shell only, without falling back to another shell when the template type has none of that name.
     */
    public function drawPageInExactShell(array $vars, int $status, string $shell): DrawnPage
    {
        return $this->draw($vars, $status, $shell, true);
    }

    /**
     * Draws the page and returns it with what the draw did to PHP's headers. The process's status is set to `$status` for the draw, because templates read it,
     * and put back afterwards. Header lines the draw added to PHP's list are taken out of it and handed back in the result, so the response sends them once.
     */
    private function draw(array $vars, int $status, string $shell, bool $exactShell): DrawnPage
    {
        $template = Idno::site()->template()->__($vars);
        // PHP keeps a list of the headers `header()` sets under a web server (not the CLI), and refuses them once the output has begun
        $lists = $this->php->listed();
        // Templates read the process's status (the Markdown shell does), as they did when a legacy page had set it; the answer's own
        // status is the response's, so the process's is put back (once the output has begun a status cannot be set: PHP warns)
        $previous = $this->php->status();
        $this->php->setStatus($status);
        $before = $this->php->queued();
        $drawn = null;
        $set = false;
        $changes = null;
        try {
            // The type's headers are sent as `drawPage()` sent them, before the shell is drawn, so that what the draw does to them (a plugin's
            // `header_remove()`, a header added beside one, a replacement) is PHP's own and is read back from its list
            $php = $this->php;
            $drawn = $template->renderPage($status, $shell, $lists ? static function (array $headers) use ($php): void {
                foreach ($headers as [$name, $value]) {
                    $php->send($name . ': ' . $value, ShellHeaders::replaces($name));
                }
            } : null, $exactShell);
            // A status the draw set (`http_response_code()` in a template or a shell) is the answer's
            $set = $this->php->status();
            // The type's headers are those of the status the page ends with: a draw that set another one (an error the type has a form for) is
            // answered with that status's headers, not the ones that were declared when it was still the page's
            if (is_int($set) && $set !== $status && $drawn !== null) {
                $declared = $template->shellHeaders($set);
                if ($declared !== $drawn['headers']) {
                    if ($lists) {
                        $names = array_map(static fn (array $header): string => strtolower($header[0]), $declared);
                        foreach ($drawn['headers'] as [$name]) {
                            if (!in_array(strtolower($name), $names, true)) {
                                $this->php->remove($name);
                            }
                        }
                        foreach ($declared as [$name, $value]) {
                            $this->php->send($name . ': ' . $value, ShellHeaders::replaces($name));
                        }
                    }
                    $drawn['headers'] = $declared;
                }
            }
        } finally {
            if (is_int($previous)) {
                $this->php->setStatus($previous);
            } else {
                $this->php->unsetStatus();
            }
            // What was sent, the type's and the draw's alike (also by a draw that failed: the error page that answers is not its page),
            // is the response's to send, once and with the replace or append each had: the lines that are new in PHP's list, taken out
            // of it (what PHP held of those names put back, and a cookie never taken). Not once the draw has flushed output: PHP's list
            // is gone then, and what it held has been sent.
            if ($lists && $this->php->listed()) {
                $changes = AddedHeaders::between($before, $this->php->queued());
                foreach ($changes['remove'] as $name) {
                    $this->php->remove($name);
                }
                foreach ($changes['keep'] as $line) {
                    $this->php->send($line, false);
                }
            }
        }

        if ($changes === null) {
            return new DrawnPage($drawn['body'], $drawn['headers']);
        }

        return new DrawnPage($drawn['body'], $changes['added'], is_int($set) && $set !== $status ? $set : null);
    }
}
