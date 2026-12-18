# Permissions and escaping

An Idno site has many members and receives requests from other servers, so a plugin has to assume that every value it is given came from someone who wants to break something. This page is the short list of rules that keep a plugin safe, with the reason for each. It is for every plugin author, and the first three rules matter most.

## Escape what you print

Anything a person or another site supplied (a title, a comment, a profile name, a URL from a webmention) can contain markup. A template that prints it unescaped lets that person run script in every visitor's browser.

* In Twig, `{{ value }}` escapes. Leave it at that.
* Do not use `|raw` on a value from outside. `|raw` is for markup your own code made, such as the result of `idno_include()`.
* To print HTML a person wrote (a post body), pass it through `|sanitize_html`, which keeps harmless tags and removes the rest.
* An address in `href` or `src` must be an `http` or `https` one: a `javascript:` address is a link that runs script. Use `{{ url|http_url }}` in Twig, or `\Idno\Core\UrlValidator::httpUrl($url)` in PHP, which returns the address or an empty string. It does not escape; printing is still the template's job (`htmlspecialchars()` in PHP).
* In PHP that builds markup, escape with `htmlspecialchars()` yourself.

## Who may do it

A page that changes something asks three questions, in this order, before it changes anything:

1. **Who is asking?** `#[IsGranted('ROLE_USER')]` on a controller means a signed-in member; `ROLE_ADMIN` means an administrator; `SitePermission::WRITE` means a member the site lets write. See [Pages](pages.md#permissions).
2. **Did the page ask for this?** A form carries a token (`{{ form_token('/the/form/address') }}`), and Idno checks it for a page marked `#[SitePage]` before the action runs. This stops another site from making a member's browser submit your form. See [The form token](pages.md#the-form-token) and [Forms](forms.md).
3. **May this member change this thing?** The first two prove who is asking and that they meant it, not that they may touch this post. Check it yourself: `$entity->canEdit()` is true for the post's owner, an administrator and anyone a plugin's own rule allows. If it is false, return `$renderer->denied($page)` before you change anything. `save()` and `delete()` check `canEdit()` too and refuse, but a handler that does work first (sends a mail, removes a file) must ask before that work.

Hiding a button does not stop a request. Every handler checks for itself.

Two more rules sit beside these:

* An unpublished post (a draft) is visible only to its owner and administrators. A finder such as `Recipe::get()` already leaves out what the visitor may not read; do not write a query that skips that.
* On a private site, a plugin announces nothing and names no member to other servers.

### Pages other servers call

A page that other servers call (a webhook receiver, an inbox) has no browser session and so no form token. Say what proves the request with `formTokenReplacedBy` in `#[SitePage]`, and verify it in the page (a signature, a shared secret). Do not call `Session::setIsAPIRequest(true)` or `authenticateStatelessly()` for a request that has not presented a credential, and never decide what a request is for by looking at its address (`REQUEST_URI`). See [The form token](pages.md#the-form-token).

## Trust nothing from a request

* A request value reaches a lookup as text or finds nothing. `PageContext::text('name')` returns a string; use it for finders. An array where text was expected can be read as a search operator.
* A redirect target that came from input goes through `\Idno\Http\RedirectTarget::sanitize($url, $siteUrl)`, which keeps it on your own site.
* A record is referred to by its record id, `getID()`. A value that is not an id grants nothing. See [Storing and finding data](data.md#records-refer-to-each-other-by-id).

## Call other sites safely

A server that fetches any address it is given can be made to read the site's own network. For a URL you did not choose (from a post, a webmention, a feed, an ActivityPub actor), use the remote client: take `HttpClientInterface $remoteClient` in your constructor, or call `\Idno\Core\Webservice::safeSend()` from legacy code. It refuses private and local addresses, on every redirect. Read a response through `\Idno\Http\Client\BoundedBody::read()` so a huge answer cannot use all the memory. [Outbound HTTP requests](http.md) has the details.

## Write messages and logs with care

* Do not put request data in a log line unless you have replaced control characters and bounded its length (`\Idno\Http\Page\LogText::clean($text)` does both). A visitor could otherwise add forged lines to the log.
* Never log a password, token, signature or secret. To show settings, print them through `\Idno\Portability\SettingsRedactor::redact()`.
* An exception's message is shown to visitors. Throw `\Idno\Exceptions\TechnicalException` for a message written for the maintainer: it is logged, and shown only when the site is in debug mode.
* Passwords go through `\Idno\Security\Passwords` (`hash()` and `verify()`, a service you take by constructor injection); never store or compare one yourself. Never pass a secret to a template: the JSON and JSONP views print every template variable.

## A checklist before you ship

* Every template value from outside is `{{ }}`, not `|raw`.
* Every address in `href`/`src` goes through `|http_url`.
* Every state-changing page has a token and a `canEdit()` check.
* Every fetched URL that is not yours goes through the remote client.
* No secret is in a log, a template variable or a message.
