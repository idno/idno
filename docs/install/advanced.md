# Running background services

This page shows you how to move Idno's slow work into a background worker and keep it running, so that pages save
quickly and nothing that should reach another site is lost. It also covers running Idno behind a reverse proxy.

## The event queue

When a member publishes a post, Idno has work to do besides saving it: sending webmentions, telling the WebSub hub,
delivering the post to followers on the Fediverse, and more. Each of these is an *event* on the *event queue*.

By default the queue is *synchronous*: the work is done inside the web request that started it, so the member waits for
it, and a timeout can cut it short.

With the *asynchronous* queue, the request only records each event in the database and returns. A separate *worker*
process picks the events up and runs them. If the worker stops, events wait in the database and are run once it starts
again.

**Turn on the asynchronous queue for any site that uses ActivityPub.** ActivityPub is built to deliver through the
worker. Without it, the site still federates, but every delivery is made during the request of the member who
published.

### 1. Turn on the asynchronous queue

Add these lines to `configuration/config.ini`:

```ini
event_queue = 'AsynchronousQueue'
url = 'https://your.domain/'
```

`url` is the address visitors use, with its scheme. The worker has no web request to learn it from, so it refuses to
start without an explicit one (`IDNO_URL` in its environment works too). From now on, events wait for the worker.
Start it straight away.

### 2. Start the worker

The worker is a command of Idno's command line tool, `bin/console`, in the top folder of the installation. Run it as
the web server's user, so that it can read the configuration and write uploaded files:

```bash
cd /var/www/idno
sudo -u www-data php bin/console service-event-queue
```

The worker takes these options:

| Option | Default | What it does |
|---|---|---|
| `--interval=SECONDS` | `1` | How long to wait between looks at the queue. |
| `--queue=NAME` | `default` | Accepted for compatibility. One worker handles the events of every queue name. |
| `--once` | | Run the events waiting now, then exit. For cron. |
| `--time-limit=SECONDS` | `3600` | Stop after the current event once this many seconds have passed, so that a supervisor starts it again with the current settings and plugins. `0` means no limit. |
| `--requeue-abandoned` | | Put back the events a worker took over an hour ago and never finished (for example because it was killed), before starting. |

The worker runs until you stop it or until its time limit. It also stops by itself, with exit status 0, when it has used
80% of PHP's `memory_limit` (never more than 256 MiB). Both are normal: your supervisor starts it again. It prints one
line when it takes an event and one when the event is done.

The queue lives in your database, in the table `idno_messages`, and Symfony Messenger manages it. If `event_queue` isn't
set to `AsynchronousQueue`, the worker says so and exits. (`SynchronousQueue`, the name of the default, means the same as
leaving the setting out.) Use `service-event-queue` and not Messenger's own `messenger:consume`, which Idno does not
offer.

If you change the mail settings on the Email page, restart the worker. It reads them when it starts, so the mails it
sends (the results of an export or an import) use the old ones until then.

### 3. Keep it running with systemd

The worker must run all the time. On most Linux servers, systemd can start it at boot and restart it when it stops.
Create `/etc/systemd/system/idno-queue.service`, with your own folder and user:

```ini
[Unit]
Description=Idno event queue worker
After=network.target

[Service]
Type=simple
User=www-data
WorkingDirectory=/var/www/idno
ExecStart=/usr/bin/php /var/www/idno/bin/console service-event-queue
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
```

If your database runs on the same server, add its unit (for example `mysql.service`) to the `After=` line.

If `configuration/config.ini` has no `url`, add `Environment=IDNO_URL=https://your.domain/` to the `[Service]` section.

Then start it, and have it start at boot:

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now idno-queue
```

To see whether it is running, and to follow what it does:

```bash
sudo systemctl status idno-queue
sudo journalctl -u idno-queue -f
```

### Or run it from cron

If you can't keep a process running (on shared hosting, for example), run the worker from cron with `--once`. It handles
everything that is waiting and exits. This line in the web server user's crontab (`sudo -u www-data crontab -e`) runs it
every minute:

```
* * * * * cd /var/www/idno && php bin/console service-event-queue --once >> /var/log/idno/queue.log 2>&1
```

Make sure the log file's folder exists and the user can write to it. Events now wait up to a minute before they run,
rather than about a second.

### Events that failed

An event that fails is not tried again by itself, because what an event sends to other servers must not be sent twice.
It goes once to a separate `failed` queue with its error, and stays there until you look at it:

```bash
php bin/console messenger:failed:show        # the failed events and why, with their ids
php bin/console messenger:failed:retry 12    # run event 12 again
php bin/console messenger:failed:remove 12   # forget it
```

`messenger:failed:retry` needs the id of each event you want to run again, and refuses without one. It also needs the
same `url` as the worker. An event that had partly succeeded (it reached some followers before it failed) is sent again
to everyone it already reached, so look before you retry. An event that fails again is kept under a new id, and the plain
`messenger:failed:show` hides it for a minute. Add `-vv` to see the error in full. It can include the arguments of the call
that failed unless PHP's `zend.exception_ignore_args` is on (the usual setting in a production `php.ini`), so treat that
output as private.

### Events that were being handled when the worker was killed

If a worker is killed in the middle of an event (it ran out of memory, or the power went), the event may already have
sent something, so nothing runs it again by itself. When the worker starts and finds events that were taken more than an
hour ago and never finished, it says how many. If running them again is safe, start the worker once with
`--requeue-abandoned`, and only while no other worker is running: an event can take longer than an hour (a video
transcode, for example), and one that is still running would run twice.

### Coming from an earlier version

The first time the worker starts on a site that used the 1.x queue or an earlier 2.0 build, it moves the events that
queue left into the new one and says how many. Stop the old worker before you upgrade: it cannot be left running. The
worker also deletes the old queue's finished records, a few hundred at each start.

There is no scheduler in Idno 2.0. The old `service-cron` command and its minute, hourly and daily events are gone.
A plugin that needs something to run on a schedule brings a crontab line of its own.

## After an upgrade

The worker loads Idno's code once, when it starts. After you upgrade Idno or change a plugin, restart it, or it goes on
running the old code:

```bash
sudo systemctl restart idno-queue
```

`php bin/console messenger:stop-workers` asks every worker to stop after its current event, which a supervisor then
restarts.

## Behind a reverse proxy

If a proxy (a load balancer, nginx, Caddy, a CDN) ends HTTPS and talks to Idno over plain http, it must send
`X-Forwarded-Proto: https`, and Idno should be told which proxies to believe: set `trusted_proxies` in
`configuration/config.ini` (or `IDNO_TRUSTED_PROXIES` in the environment) to the proxy's address or range, for example
`trusted_proxies[] = '10.0.0.0/8'`. Then the session cookie is marked Secure, and the site's https address follows the
header, only for requests that come from that proxy. The proxy must overwrite `X-Forwarded-Proto` with its own value
(in nginx, `proxy_set_header X-Forwarded-Proto $scheme;`), not append to what the client sent. Until it is set, Idno
believes `X-Forwarded-Proto` from anyone, which keeps an existing site working but lets any visitor claim that their
own request was made over https. Set `url` to the address visitors use, with its scheme: it decides the site's
address. See `trusted_proxies` in the [configuration reference](config.md#behind-a-proxy-and-moving).

## Other commands

`bin/console` has other commands, such as `version` and `export`. To see them all:

```bash
sudo -u www-data php bin/console list
```

## Where next

- [Configuration reference](config.md)
- [Logs and diagnostics](debugging.md)
- [Upgrading Idno](upgrade.md)
