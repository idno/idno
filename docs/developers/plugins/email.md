# Sending email

This page shows you how to send a mail from your plugin that looks like the rest of the site's mail, reads well in every mail program, and tells you when it could not be sent. The Moderation plugin sends seven kinds of mail and is the one to read.

## The short way

You write two templates, and `Idno\Core\Email` does the rest. This is a service that mails a member a recipe:

    <?php

    declare(strict_types=1);

    namespace IdnoPlugins\Recipe\Service;

    use Idno\Core\Email;
    use Psr\Log\LoggerInterface;

    final class RecipeMail
    {
        public function __construct(private readonly LoggerInterface $logger)
        {
        }

        public function share(string $to, string $sender, string $title, string $id): bool
        {
            if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
                return false;
            }

            $email = new Email();
            $email->addTo($to);
            $email->setBodyFromTemplate('recipe/shared', ['sender' => $sender, 'title' => $title, 'path' => 'recipe/' . $id]);

            if ($email->send() === 0) {
                $this->logger->warning('A recipe mail was not sent: ' . ($email->lastFailure() ?? 'unknown'));

                return false;
            }

            return true;
        }
    }

`setBodyFromTemplate()` draws the template twice, as HTML and as plain text, puts each in the site's mail layout, and sets the subject the template names. `send()` never throws. It returns the number of recipients it handed to the mail server, or 0 when it could not send. The setters (`addTo()`, `addBcc()`, `setReplyTo()`, `setSubject()`) do not throw either: an address that is not an address is remembered, and `send()` then sends nothing.

You do not set the sender. `send()` uses the From address and name that the administrator saved on the [email settings page](../../admin/email.md), and adds the site's Reply-To address unless you set one.

## The two templates

A mail is two Twig files with the same name in two template types. For `recipe/shared`:

* `IdnoPlugins/Recipe/templates/email/recipe/shared.html.twig`
* `IdnoPlugins/Recipe/templates/email-text/recipe/shared.txt.twig`

Both are written with the same building blocks, called parts, so the two bodies say the same thing. You never write the HTML that mail programs need; the parts do. The HTML file also says what the mail is:

    {%- set site = mail_site_name() -%}
    {%- set who = sender|mail_one_line -%}
    {%- do mail_describe({
        subject: t('%s shared a recipe with you on %s', [who, site]),
        preheader: title|mail_one_line,
        reason: t('You got this email because %s shared a recipe with you on %s.', [who, site]),
    }) -%}
    {{ idno_include('parts/heading', {text: t('A recipe for you')}) }}
    {{ idno_include('parts/paragraph', {format: t_format('%s shared %s with you.'), values: [who, title|mail_one_line]}) }}
    {{ idno_include('parts/button', {label: t('See the recipe'), url: mail_url() ~ path}) }}

The plain-text twin has no `mail_describe()`, because it takes its reason from the HTML file. It is the same parts in the same order, with `{{-` and `-}}` so that no stray blank lines appear. A `.txt.twig` file is never escaped, so print only text in it:

    {%- set who = sender|mail_one_line -%}
    {{- idno_include('parts/heading', {text: t('A recipe for you')}) -}}
    {{- idno_include('parts/paragraph', {format: t_format('%s shared %s with you.'), values: [who, title|mail_one_line]}) -}}
    {{- idno_include('parts/button', {label: t('See the recipe'), url: mail_url() ~ path}) -}}

`mail_describe()` takes three keys:

| Key | What it is |
|---|---|
| `subject` | The subject line, with the site's name in it. |
| `preheader` | The line a mail program shows beside the subject in its list. |
| `reason` | Why the reader got the mail, shown in the footer. Start it "You got this email because". |

These are the parts. Each variable is plain text: pass what people typed as it is, because the part escapes it.

| Part | Variables |
|---|---|
| `parts/heading` | `text` |
| `parts/paragraph` | `text`, or `format` and `values` for a sentence with the values in bold (`t_format()` gives the translated sentence); `muted: true` for smaller, quieter text |
| `parts/button` | `label`, `url`. Nothing is drawn unless the address is an `http` or `https` one. |
| `parts/quote` | `text`: words somebody typed, set apart |
| `parts/rows` | `rows`: a map of label to value. A row with an empty value is left out. |
| `parts/code` | `text`: preformatted text, such as an error message |

Use `mail_one_line` on a person's name or title before you put it in a subject or a sentence, so a line break in it cannot start a line of your own. The shell, the parts and the dark-mode colors are Idno's: your templates should not carry styles. A mail template may use `t()`, `t_html()`, `t_format()`, `mail_url()`, `mail_site_name()`, `site_title()`, `setting('description')` and the `mail_*` functions and nothing that needs a request, a session or a signed-in member, because a mail is also drawn in the queue worker, which has none.

## Language

A mail is written in the site's language, the `language` setting an administrator chooses, and never in the language of the member whose request caused it. Idno draws every mail, the subject too, in that language and puts the request's language back afterwards. Register your plugin's translations as usual ([Translating Idno](../languages/index.md)) and use `t()`: nothing else is needed.

## Links

Build every link with `mail_url()`, which gives the site's configured `url` with a trailing slash: `{{ mail_url() ~ 'recipe/' ~ id }}`. It never uses the address of the request that caused the mail, so a mail asked for over plain `http` still carries an `https` link. Do not use `site_url()` in a mail. An address you stored from an earlier request may carry that request's host or scheme: rebuild it on the configured address, as `Notices::onSite()` in the Moderation plugin does.

## When the mail cannot be sent

A site with no mail service set up still tries a mail server on the machine itself (`localhost`, port 25), which is rarely there. A site with no From address sends nothing at all. In both cases `send()` returns 0 and logs one line, `Error sending mail:` and the kind of failure, with no server reply, because a reply can quote the password.

`Email::isConfigured()` says whether the site has a server and a valid From address, so a page that promises a mail can warn when it will not arrive. After a failed `send()`:

* `lastFailure()` is `settings: <name>`, `message` (an address was refused, or there is no sender or body) or `transport`. Its words are fixed, so it is safe to log.
* `failureKind()` and `explanation()` say more (`auth`, `connect`, `unconfigured` and so on). They are for an administrator: `explanation()` can carry the mail server's own reply, so never show it to anybody else.

## Sending from the queue

A slow mail server should not hold up a page. Put the mail on the queue and send it from a listener, as Moderation does. `Email::drawMail()` draws a mail without a message and returns its `subject`, `html` and `text`:

    use Idno\Core\Email;
    use Idno\Core\EventQueue;
    use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

    #[Autoconfigure(public: true)]
    final class RecipeNotices
    {
        public const EVENT = 'recipe/mail';

        public function __construct(private readonly EventQueue $queue)
        {
        }

        public function deliver(string $to, string $sender, string $title, string $id): void
        {
            $mail = Email::drawMail('recipe/shared', ['sender' => $sender, 'title' => $title, 'path' => 'recipe/' . $id]);
            if ($mail['subject'] === '') {
                return;
            }
            $this->queue->enqueue('default', self::EVENT, ['to' => $to, 'subject' => $mail['subject'], 'html' => $mail['html'], 'text' => $mail['text']]);
        }

        public function send(array $mail): void
        {
            $email = new Email();
            $email->setSubject((string) $mail['subject']);
            $email->addTo((string) $mail['to']);
            $email->setHTMLBody((string) $mail['html'], false);
            $email->setTextBody((string) $mail['text'], false);
            $email->send();
        }
    }

The `false` says the body already has its layout. The listener, in your plugin's `registerEventHooks()`, calls it through the container, which is why the class is public:

    \Idno\Core\Idno::site()->events()->addListener(Service\RecipeNotices::EVENT, function (\Idno\Core\Event $event) {
        $data = $event->data();
        if (is_array($data)) {
            \Idno\Core\Idno::container()->get(Service\RecipeNotices::class)->send($data);
        }
    });

The data you queue is stored, so put in it only what the mail needs. See [Events that run later](events.md#events-that-run-later). A site that does not run the asynchronous queue runs the event at once. When it does, the worker reads the mail settings when it starts, so a change to them reaches it only after a restart, and it needs an explicit `url` (see [Running background services](../../install/advanced.md)).

## Testing

No test sends real mail. In the test site, mail goes to a recorder instead of a server. A test of a plugin gives the site a mail server name and a From address, so that it can send, then reads what was recorded:

    $this->runInSite('$c = \Idno\Core\Idno::site()->config(); $c->config["smtp_host"] = "127.0.0.1"; $c->config["from_email"] = "site@example.com"; $c->save();');
    // ... do what sends the mail ...
    $mail = \Tests\Fixtures\RecordingMailTransport::drain();

`drain()` returns the recorded messages and empties the record. Each has `to`, `subject`, `html` and `text`. Moderation's `Tests/MailTest.php` checks who is mailed, that the link is on the configured address and that what a person typed is escaped. See [Testing a plugin](../testing.md#testing-a-plugin) for the test site itself.

## Where next

* [Services](services.md): what your classes can ask Idno for.
* [Events](events.md): listening to events, and running them later on the queue.
* [Extending templates](../templating/extending.md): how Idno finds your templates.
* [Email](../../admin/email.md): the administrator's side, the settings and the test mail.
