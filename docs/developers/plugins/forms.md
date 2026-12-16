# Form input

Form submissions and API calls in Idno reach the same controller. A controller that takes a POST is also an API endpoint: a client that signs its request, or sends a token your page accepts, posts the same fields a form does.

* Prerequisites: [you should read about pages in Idno.](pages.md)

## Browser-based form submission

A form that changes something posts over POST, and carries the session's form token. Idno checks the token before it calls your controller, so the controller never validates it. A POST without a valid token is refused. The token protects a signed-in member from a page on another site that makes their browser post.

### From within an HTML form

Put the token in the form with `form_token()`. This is the Webhooks plugin's form, trimmed:

    <form action="" method="post">
        <input type="text" name="titles[]" placeholder="{{ t('Name of this webhook') }}" class="idno-input">
        <input type="text" name="webhooks[]" placeholder="{{ t('Webhook URL') }}" class="idno-input">
        {{ form_token('/admin/webhooks/') }}
        <button type="submit" class="idno-btn idno-btn-primary">{{ t('Save Webhooks') }}</button>
    </form>

The argument is the form's address. The token is the session's own: one for the whole session, the same in every form, and it changes when the member signs in. It does not expire by time, so `form_token_expiry` in the site configuration is ignored. Never put a token in a log line or an address. A form drawn by an earlier release fails once with "Invalid token."; reloading the page gives a new one.

The page that takes the form lists POST in its route and in `#[SitePage]`:

    #[Route('/{lead}admin/webhooks{slash}', name: 'admin', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS', 'POST'])]
    #[SitePage(name: 'IdnoPlugins\Webhooks\Pages\Admin', settingsPage: true, methods: ['GET', 'POST'])]

and reads the fields with `$page->input()` or `$page->text()`:

    $form = WebhookList::fromForm($page->input('webhooks'), $page->input('titles'));

`$page->text('name')` returns the field as text, or an empty string. `$page->input('name')` returns whatever the request holds under that name, an array for `name[]`. A JSON body is parsed for you, and its values come through the same two methods.

A `.tpl.php` template of an older plugin prints the token with `\Idno\Core\Idno::site()->actions()->signForm('your/form/url')`. It still works.

### From within a link

A link can submit a POST with the token. In Twig, `action_link()` makes one. This is the delete link of a static page:

    {% set delete_label %}<i class="fa fa-trash-o"></i>{{ t('Delete') }}{% endset %}{{ action_link(object.getDeleteURL(), delete_label, [], {'method': 'POST', 'class': 'edit', 'confirm': true, 'confirm-text': t('Are you sure you want to permanently delete this entry?')}) }}

The first argument is the address, the second the label (a `{% set %}` block, so the markup stays markup), the third the fields to send with the request, and the fourth the options:

* `class`: a CSS class to apply
* `title`: a title attribute for the link
* `confirm`: if true, asks the person to confirm before submitting
* `confirm-text`: a custom text for `confirm`
* `method`: `POST` by default; leave it as it is. The link sends a form with the form token, and a browser sends a form only as GET or POST (it sends any other method as a GET, with the token in the address), so `PUT`, `DELETE` and any other value are sent as a POST, and a warning is logged. `GET` draws a plain link instead, with no token and without `$data`. To send a PUT or DELETE, make the request from a script.

`action_link()` gives nothing for an address that is not on the site or a web address. In a PHP template, `\Idno\Core\Idno::site()->actions()->createLink($url, $label, $data, $options)` takes the same arguments.

## Pages that other servers post to

A page that is posted to by another server, a webmention sender or an ActivityPub server for example, has no browser session, so it cannot carry a form token. Such a page says what proves the request instead, with `formTokenReplacedBy` in `#[SitePage]`, and checks that proof itself. See [the form token](pages.md#the-form-token).

## API form submission

See [making and accepting API calls](api.md).

## Posting to a page

A controller that takes a POST needs nothing more for an API call than for a form. Send the fields the form would send, and the request signature or token the page accepts. For example, `/status/edit` takes `body` whether it comes from the site's form or from a client.
