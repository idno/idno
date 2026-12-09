# Mail

Reference for Idno's coding agents and contributors. The core rules are in `AGENTS.md`; read this file before you change code in this area, and update it in the same change when behaviour changes. Cross-references name the file that holds the section.

#### Mail

Mail is sent by Symfony Mailer (`symfony/mailer`, `symfony/mime`); SwiftMailer is gone. FrameworkBundle's own
mailer is switched off in `config/packages/framework.php` (it needs a configured DSN), so there is exactly one.

- The mail settings (`smtp_host`, `smtp_port`, `smtp_username`, `smtp_password`, `smtp_secure`, plus
  `from_email` and `title` for the sender) are STORED settings, which an admin edits, not boot
  configuration. `Idno\Mail\MailerFactory` reads them through `Idno\Config\SiteSettings` (so `Idno\Mail`
  depends on neither `Idno\Legacy` nor `Idno::site()`) at each `create()`, and builds a `Mailer` over the
  transport the injected `TransportFactoryInterface` makes from the DSN
  (`idno.mail.transport_factory`, `SmtpTransportFactory`, below, in `config/services.php`). The container service
  `Symfony\Component\Mailer\MailerInterface` is public and NOT shared: it is built at each fetch from the settings as THIS process last
  loaded them, so a change reaches a long-running queue worker only when the worker next starts (it stops
  itself after an hour; the documented rule of the queue: a changed setting reaches the worker when it restarts). Like the storage services it needs the legacy
  application (the settings are in the database), so it must not be fetched while the kernel boots.
  Nothing from the settings is compiled into the container. `Idno/Mail/` is in
  `CodeFingerprint::SERVICE_DIRECTORIES`; `MailTransportDsn.php`, `InvalidMailSetting.php`, `CramMd5Authenticator.php` and
  `SmtpTransportFactory.php` (wired by hand) are in the `$excludes`.
- `Idno\Mail\MailTransportDsn::fromSettings(array)` is pure and keeps what the settings did under
  SwiftMailer (read `git show 9c7f3f8c2:Idno/Core/Email.php`; the proof is `Tests/Mail/SwiftMailerParityTest`,
  below): the DSN ALWAYS carries a port, `smtp_port` when it is a positive integer (also as numeric text),
  else 25, WHATEVER the security (`ssl` with no port connected to port 25, encrypted from the start, so a
  site that set it keeps working; the docs say to set the port, usually 465; Symfony's own default for a DSN
  with no port is 465 with implicit TLS: never rely on it); an empty host is `localhost`, and the port and
  security still apply to it, but a user name and password do NOT (SwiftMailer ignored them without a host);
  `smtp_secure`, compared exactly, `ssl` is `smtps://` (implicit TLS), `tls` adds `?require_tls=true`
  (STARTTLS, mandatory), anything else is `?auto_tls=false` (sent in the clear, no STARTTLS even if the
  server offers it: the old code did that); a host written `ssl://host` OR `tls://host` is that host with
  implicit TLS (PHP's `tls://` stream scheme is TLS from the first byte, so that is what SwiftMailer did),
  unless `smtp_secure` is `ssl` or `tls` itself, which decides (SwiftMailer built an address that could not
  connect in every such combination: it never delivered), any other scheme is refused; the user name
  and password are percent-encoded; a user name with no password is used as it is (SwiftMailer logged in
  with an empty password), a password only with a user name. A host that is not a host name or an IP
  address or a port that is not 1 to 65535 throws `Idno\Mail\InvalidMailSetting` (an
  `\InvalidArgumentException`; `setting()` and the message name the setting, never its value).
- `Idno\Mail\SmtpTransportFactory` (the container's `idno.mail.transport_factory`, public) builds the SMTP
  transport and does exactly what the DSN says: Symfony's `EsmtpTransportFactory` would choose implicit TLS
  for port 465 whatever the DSN asks for (so `tls` on 465 would change from STARTTLS to implicit TLS, as
  SwiftMailer's `tls` was STARTTLS on a plain connection) and try STARTTLS on every server that offers it.
  It bounds the connection and every read at `SmtpTransportFactory::TIMEOUT_SECONDS` (30, SwiftMailer's own
  default; Symfony's is PHP's `default_socket_timeout`, 60) through the stream's `setTimeout()`, and the
  constructor takes another bound for a test of a server that hangs (production uses the default). It
  replaces Symfony's CRAM-MD5 authenticator with `Idno\Mail\CramMd5Authenticator`, which accepts an empty
  password. Certificates are always verified: nothing in the settings or the DSN reads a `cafile` or any
  verification option (pinned by `testNoVerificationOptionIsReadFromTheDsn`). Pinned, without connecting,
  by `Tests/Unit/Mail/SmtpTransportFactoryTest` (host, port, implicit TLS, auto-TLS and require-TLS of the
  transport for the whole table, the timeout, the authenticators) and, for the production container,
  `Tests/Kernel/MailServicesTest`.
- `Idno\Core\Email` stays as the adapter for legacy callers (the password reset, invitations, the admin test
  mail, the import and export mails, `Logging::oopsAlert()`), with the same methods. Its `message` is a
  `Symfony\Component\Mime\Email`. A setter that is given an address or name the message refuses (a line
  break, not an address) does not throw: it remembers it, and `send()` sends nothing. A subject's line
  breaks become a space. `send()` sets From from `from_email` and `title` when `from_email` is set (else what
  the caller set stands; with neither there is no sender and nothing is sent), triggers `email/send` with the
  `Email` adapter as data and the message as the value (a listener may return another
  `Symfony\Component\Mime\Email` to replace it; anything else is ignored), sends through the container's
  `MailerInterface`, and returns the number of To and Bcc recipients. It catches every `\Throwable` (also
  while building or sending), logs ONE line `Error sending mail: <exception class>` (the exception's message
  can quote the DSN, so it is never logged, and a failing logger changes nothing) and returns 0. This is
  what lets `Logging::oopsAlert()` call it from an error handler: with no container or no legacy
  application it returns 0 quietly. `Email::lastFailure()` says why the last send returned 0 in a fixed
  vocabulary, never exception text: `settings: <name>` (an `InvalidMailSetting`), `message` (an address or
  name refused, or no sender or body) or `transport`. For an administrator `Email::failureKind()` (`auth`, `tls`, `connect`, `sender`, `rejected`,
  `temporary`, `unknown`, and `unconfigured` or `message`) and `Email::explanation()` say more: `Idno\Mail\MailFailure::classify()` reads the exception (pure) and
  the adapter gives ONE fixed sentence for the kind, naming the host and port the settings mean, followed by the mail server's own reply with the user name and
  password taken out in every form they travel in (as they are, base64, the AUTH PLAIN blob) and cut at 300 characters. The explanation never holds exception text, a user name,
  a password or the DSN, and is shown to administrators only (the admin test mail, `Admin\MailSettingsPages::sendTest()`); the log line holds the exception's class and the kind. The
  recipient's address and the sender's can be in the server's reply: administrator-only, as the page is. The email settings (`from_name`, `reply_to_email`) are stored
  settings: the From name is `from_name`, else the title, and a Reply-To of the settings is added unless the message names one. `Email::isConfigured()` is a host and a valid
  From address. `Email::useMailer(?MailerInterface)` replaces the mailer for tests.
  `Logging::oopsAlert()` is called from the exception handler and the fatal-error shutdown function, so
  everything in it after its early returns is in a `try`/`catch (\Throwable)`: it closes any output buffer
  a failing template left open, writes one line `Could not send the alert: <class>` through the logger if
  there is one, and otherwise does nothing. When drawing the HTML or text part throws (a broken engine, an unloadable template)
  it still sends a short plain text alert built in PHP (the site's address and the message, which carries the file and line; nothing
  from the request) and logs `Could not draw the alert: <class>`; only if sending fails too does it log `Could not send the alert`. The email shell does not need `REQUEST_URI` (a console process
  has none).
  EVERY MAIL HAS ONE SHELL AND ONE SET OF PARTS. A mail is two short Twig files, `templates/email/<name>.html.twig` and `templates/email-text/<name>.txt.twig`, written with the
  same parts (`parts/heading`, `paragraph`, `button`, `quote`, `rows`, `code` in `templates/email/parts/*.html.twig` and `templates/email-text/parts/*.txt.twig`, drawn with
  `idno_include`; a part escapes every value, a paragraph takes `text` or `format` (`t_format('%s ... %s')`, the translated sentence with numbered specifiers) and `values`, which the
  HTML set in bold), inside `shell` of each (the HTML shell: tables, inline styles, a preheader, a dark-mode block, a footer saying why the reader got the mail and which site sent
  it, right-to-left aware; the text shell: the reason and the site's name and address after `-- `). The HTML file says what the mail is with
  `{% do mail_describe({subject, preheader, reason}) %}` (the text file needs no call: `Email::setBodyFromTemplate()` draws the HTML file first and gives the text its reason). The
  colours are `Idno\Mail\MailDesign::PALETTE` (a light and a dark colour for each role: light inline, dark in the style block and for Outlook's `data-ogsc`/`data-ogsb`; every text sits
  on a background the palette names, and `MailDesignTest` holds each pair to WCAG AA contrast in both looks); `mail_colour()`, `mail_font()`, `mail_dark_css()`, `mail_emphasise()`,
  `mail_sentence()`, `mail_wrap()`, `mail_rule()`, `mail_site_name()` and the filter `mail_one_line` are the template functions over it (the two safe ones, `mail_dark_css` and
  `mail_emphasise`, are in `IdnoTwigExtensionTest::SAFE_FUNCTIONS`). `Email::setBodyFromTemplate($name, $vars)` writes both bodies and the subject the template names;
  `Email::drawMail()` returns the three without a message (the goldens use it); `setHTMLBodyFromTemplate()` and `setTextBodyFromTemplate()` remain for a caller that sets its own
  subject (a third-party `.tpl.php` template still wins). A person's words are one line in a part (`mail_one_line`: a line break cannot start a line of the mail's own), and every
  link is built with `mail_url()` from `Email::siteAddress()`: the site's CONFIGURED `url` as written, with its own scheme (`Email` hands it to every draw as the variable `mail_address`; `site_url()` keeps its meaning for web pages and swaps the scheme to the request's), never the request's host or scheme, so a reset asked for over plain http still mails an https link. With no `url` configured the site detects its address from the request and the mail uses that, as it always did: set `url` for the guarantee (`MailFlowsTest::testALinkInAMailIsBuiltFromTheConfiguredAddressWhateverRequestAskedForTheMail`). EVERY MAIL IS WRITTEN IN THE SITE'S LANGUAGE (the `language` setting, which an administrator chooses in the site settings or `config.ini` or `IDNO_LANGUAGE` sets, else `en_US`), never the language of the request that caused it (`Email::inSiteLanguage()` wraps every draw, the subject included, in `Language::inLocale()`, which swaps the translations and puts the requester's language back in a `finally`, in a web request and in the worker alike); the shell's `lang` and `dir` are that language's, written as the language the mail was drawn in even when only a plugin's catalogue has it (a page says `en` for such a locale, `Language::htmlTag()`: the page's `lang` says what the core serves, the mail's says what its words were written in) (`PasswordResetMailPageTest`, `LanguageInLocaleTest`). Ports: `MailTransportDsn` is unchanged, so a stored host with no port still means port 25; only
  the email settings form fills in the usual port of the security chosen (587, 465, 25) when it is saved with the port empty.
  The mail templates are Twig: `templates/email/**/*.html.twig` (the shell `shell.html.twig`, the parts and the eight bodies) and
  `templates/email-text/**/*.txt.twig`, drawn as every ported template is (a third-party `.tpl.php` mail template still wins,
  and its HTML is placed in core's shell as `body`). A `.txt.twig` is never escaped and never holds HTML: it controls its
  newlines with `{%-`/`-%}` and is compared with its original byte for byte (a `{{ }}` does not eat the newline that follows
  it, as PHP's `?>` does, so a text template has one newline fewer than the original source where an echo ended a line). The HTML
  parts escape every value from outside. The shell has no postal address and no request-derived tracking link; the mail
  templates use only `mail_url()`, `site_title()`, `setting('description')`, `t()`/`t_html()`/`t_format()` and the pure `mail_*` functions and filters, so they
  draw in a console process with no request, no session and no logged-in user (`TemplateEscapingTest` draws them in a
  console subprocess). Pinned by `TemplateEscapingTest::testTheOopsMailEscapesRequestValues`, `testAnInviteEscapesTheInvitersName`,
  `testATextMailIsNeverHtmlEscaped`, `testALineBreakInAnInvitersNameCannotStartALineOfTheMail` and `MailFlowsTest::testALinkInAMailIsBuiltFromTheConfiguredAddressAndNotFromTheRequest`;
  `EmailAdapterTest::testOopsAlertReturnsWithoutThrowingWhenATemplateThrows` and `testOopsAlertSendsAPlainTextAlertWhenTheTemplatesCannotBeDrawn` pin that a mail
  template that throws is logged, never escapes `oopsAlert()`, and still sends the plain text alert.
- Secrets: `smtp_password` is in the DSN given to the transport factory and nowhere else: never in a log
  line, an exception message that reaches a page (the exceptions of `MailTransportDsn` name settings
  only) or the compiled container.
- No test sends real mail. In the test environment `config/services_test.php` replaces
  `idno.mail.transport_factory` with `Tests\Fixtures\TestMailTransportFactory`. By default it builds
  `RecordingMailTransport`, which sends nothing and appends each message (From, To, Bcc, Reply-To, subject,
  text and HTML bodies, the prepared headers, the envelope's recipients and the transport's DSN WITHOUT the
  password) as one JSON line to `<sys_get_temp_dir()>/idno-test-mail-<first 12 hex digits of the SHA-256
  of the checkout's real path>/mail.jsonl`, made on demand (CI's servers do not use the rig's directory),
  under `LOCK_EX`. The PHPUnit process and the rig's web server both append to it: a test reads it with
  `RecordingMailTransport::drain()` (which empties it) or, for mail the web server sent, over HTTP from
  `/_test/mail/log` (`Tests\Fixtures\MailLogController`, which also empties it). A test that sends mail
  drains the file in `setUp()` and `tearDown()`.
- Test hooks for delivering to a real (scripted) server, inert unless set, read at each transport built from
  `$_SERVER` then the process environment, and live only in `Tests/` and `config/services_test.php`:
  `IDNO_TEST_MAIL_DELIVER=host:port` makes `TestMailTransportFactory` build the PRODUCTION transport
  (`SmtpTransportFactory`, from the DSN the settings give) and replace only its host and port with that
  address (so the port the settings mean, 25, 465 or 587, which a test cannot bind, is read from what the
  factory built: `TestMailTransportFactory::built()`, `forget()`), and `IDNO_TEST_MAIL_CAFILE=<PEM file>`
  gives the TLS stream that authority as its `cafile` (the way a test trusts its own certificate authority;
  `SSL_CERT_FILE` does not work where PHP names a default `openssl.cafile`). The rig's web server never has
  them; a test of the web path starts a site of its own (`AdminEmailTestPageTest` extends
  `Tests\Queue\AsyncSiteTestCase` and passes them in `siteEnvironment()`). A hung server is tested with the
  production factory's constructor argument (`new SmtpTransportFactory(timeout: 1.0)`), not a switch.
- `Tests\Fixtures\Smtp\ScriptedSmtpServer::start(array)` is a real SMTP server in a subprocess
  (`Tests/Fixtures/Smtp/server.php`) on 127.0.0.1 and a free port: plain, STARTTLS, implicit TLS, AUTH PLAIN,
  LOGIN and CRAM-MD5, failure points (`connect`, `auth`, `rcpt`, `data`, `hang`, `hangAtStartTls`). Options
  `implicitTls`, `offerStartTls`, `certificate` (`valid-for-localhost`, signed by the test authority of the
  `pki` option, or `self-signed`), `auth`, `failAt`. `port()`, `transcript()` (decrypted lines, AUTH credentials
  decoded), `connections()` (per connection: TLS first or not, STARTTLS sent, AUTH mechanism, MAIL FROM, RCPT
  TO, accepted), `messages()` and `stop()` (always in `tearDown()`: a moment's wait, then SIGKILL; it also ends
  when its parent has gone and after ten minutes). `Tests\Fixtures\Smtp\TestPki` makes the authority and the
  certificates with ext-openssl in a temporary directory, once per test class. `Tests/Mail/MailTestSupport`
  is the trait the mail tests share.
- Parity with SwiftMailer. `Tests/Mail/SettingsMatrix` lists the settings rows (each with the server it is
  meant for); `Tests/Mail/fixtures/swiftmailer-transcripts.php` is what SwiftMailer 6.3.0 did with each, captured
  ONCE by `Tests/Mail/fixtures/capture-swiftmailer.php` (it installs `swiftmailer/swiftmailer` 6.3.0 with
  Composer into a temporary directory outside the repository, and drives the transport-building code of
  `git show 9c7f3f8c2:Idno/Core/Email.php`; it cannot be regenerated once that revision is gone, and the test
  suite only reads the fixture). `Tests/Mail/SwiftMailerParityTest` sends each row through the production
  wiring and compares the port the settings mean, whether the connection began with a TLS handshake, whether
  STARTTLS was sent, MAIL FROM, RCPT TO and delivered or not; its allow-list of differences holds only `tls`
  against a server that does not offer STARTTLS (SwiftMailer sent the command anyway; both fail, nothing in
  clear), and eight rows with a scheme in the host AND `smtp_secure` that SwiftMailer never delivered.
  The old `Email::setFrom()`, `addTo()` and `setReplyTo()` passed a NAME as `addFrom([name => email])`, which
  SwiftMailer 6.3.0 throws a `TypeError` for on PHP 8.5: named addresses never worked there; they are delivered now.
- `Tests/Mail/SmtpWireTest` (the behaviour beyond parity on the wire: no STARTTLS when `smtp_secure` is
  empty even if offered, `tls` needs STARTTLS, certificates verified, special-character passwords, refused
  logins logging neither user nor password, refused recipients, a server that hangs given up on within the
  bound, the headers and parts as built, an injected header never reaching the wire, and every call site: the
  password reset, the invitation, the admin test mail, `oopsAlert`, the import and export results) and
  `Tests/Mail/AdminEmailTestPageTest` (the test mail page over HTTP: success, a refused setting named, a
  plain error for a failing transport) run in `composer test`.
- `composer test:mail` (`Tests/rig/mail.sh`, in Docker; CI job `mail`) runs `Tests/Mail/MailpitDeliveryTest`
  against three `axllent/mailpit` containers (plain 1025, STARTTLS 587, implicit TLS 465, each with a login) on
  a network of their own, no port published on the host, in a PHP 8.4 container built from a COPY of the
  checkout (`Tests/rig/mail.Dockerfile`, `mail-container.sh`); the certificates are made by `TestPki` in a
  throwaway container; the four mails are read back through Mailpit's API (subject, both bodies, From, To,
  Reply-To). The test skips without `IDNO_TEST_MAILPIT_SMTP` and `IDNO_TEST_MAILPIT_API`, and
  `Tests/rig/mail-check.php` fails a run in which it skipped. For a release, also send the admin's test mail
  (Admin, Email) against the site's real provider once.
- Other tests: `Tests/Unit/Mail/MailTransportDsnTest`, `SmtpTransportFactoryTest`, `Tests/Kernel/MailServicesTest`, `Tests/Kernel/EmailAdapterTest`, and
  `Tests/Characterisation/MailFlowsTest` (what each mail carries: the password reset, the invitation, the
  admin test mail and `oopsAlert`: recipients, From, Reply-To, subject, the HTML part in the email shell, the
  text part and the link; and a password reset sent by the web server and read from `/_test/mail/log`).
