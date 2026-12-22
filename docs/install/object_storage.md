# Keeping files in object storage

By default Idno keeps the files people upload (photos, audio, attachments, member pictures) in a folder on the server. Instead, you can keep them in Amazon S3 or in any service that speaks the same protocol (several providers and self-hosted servers offer one). Your database stays where it is; only the files move.

## When to choose it

Choose object storage when:

* the server has little disk space, or its disk is not kept between deployments (a container, a platform that rebuilds the server);
* you run more than one web server for the same site, and they must share their files;
* you want the provider to look after durability and backups of the files.

If you have one server with a disk you back up, the default folder is simpler and there is nothing to set up.

## What you need

* **A bucket that is not public.** Turn on "block all public access" (or the equivalent) and leave it on. Idno never asks anyone to fetch a file from the bucket: the site reads each file itself, checks who may see it, and sends it on. A public bucket would show private posts' files to anyone who guessed an address.
* **An access key** (a key and a secret) that can read, write and delete objects in the bucket, and list the objects under the prefix you choose. It needs nothing more. On AWS, a policy like this one does it, for a bucket named `example-bucket` where Idno keeps its files under `idno/`:

```json
{
  "Version": "2012-10-17",
  "Statement": [
    {
      "Effect": "Allow",
      "Action": ["s3:GetObject", "s3:PutObject", "s3:DeleteObject"],
      "Resource": "arn:aws:s3:::example-bucket/idno/*"
    },
    {
      "Effect": "Allow",
      "Action": "s3:ListBucket",
      "Resource": "arn:aws:s3:::example-bucket",
      "Condition": { "StringLike": { "s3:prefix": ["idno", "idno/*"] } }
    }
  ]
}
```

  Other services have their own way to make a key limited to one bucket; give it the same four abilities. Without the right to list, AWS answers "access denied" for a file that does not exist, and the site cannot tell the two apart.
* **A name for the place**: the bucket and a prefix (a folder inside the bucket). A prefix lets one bucket hold several things. Use one that nothing else writes to.
* For a service other than AWS, **its address** (the "endpoint"), which its documentation gives, such as `https://objects.example.com`.
* This server must be able to reach the service over the network.

## Setting it up

Everything is set in `configuration/config.ini` (see the [configuration reference](config.md)) or in the environment. These settings are read when the site starts and are never shown in, or saved by, the Site Settings page.

| Setting | Environment variable | What it is |
|---|---|---|
| `uploadpath` | `IDNO_UPLOADPATH` | `s3://<bucket>/<prefix>/`. Anything else is a folder on this server. |
| `aws_region` | `IDNO_AWS_REGION` | The bucket's region, such as `eu-west-1`. Set it for AWS: a bucket in another region than the one given is refused. |
| `aws_key` | `IDNO_AWS_KEY` | The access key. |
| `aws_secret` | `IDNO_AWS_SECRET` | The secret that goes with it. |
| `aws_endpoint` | `IDNO_AWS_ENDPOINT` | The address of a service other than AWS: `https://host` or `https://host:port`, with no user name, password or path. Plain `http://` is accepted only for a service on the same machine or network (`localhost` or a private address). |
| `aws_path_style` | `IDNO_AWS_PATH_STYLE` | `true` puts the bucket in the path (`https://host/bucket/...`) instead of the host name (`https://bucket.host/...`). Services reached by an address that has no wildcard name need it. |
| `aws_acl` | `IDNO_AWS_ACL` | Leave it out. Idno sends no access-control header, which is right for a new AWS bucket (they have ACLs turned off) and for most other services. If yours insists on one, `private` is the only other value. |

The older environment variables `IDNO_AWS_S3_BUCKET`, `IDNO_AWS_S3_ACCESS_KEY_ID`, `IDNO_AWS_S3_SECRET_ACCESS_KEY`, `IDNO_AWS_S3_REGION` and `IDNO_AWS_S3_PATH_PREFIX`, and the `CLOUDCUBE_*` variables of the Cloudcube add-on, still work for a site that already uses them. A new site should use the settings above.

`aws_key` and `aws_secret` go together: set both or neither. Neither means "use the credentials this server already has", which works only on AWS itself (an instance or container role). A service at another address always needs both.

### A new site on Amazon S3

The installer will not run once `configuration/config.ini` exists, so the storage settings reach it through the environment, not through that file. Set them for the installer, then add them to `config.ini` when it has finished.

1. **Give the installer the settings in its environment.** For the command line:

        IDNO_AWS_REGION='eu-west-1' IDNO_AWS_KEY='AKIAEXAMPLEEXAMPLE' IDNO_AWS_SECRET='example-secret-do-not-use' \
          php bin/console idno:install --upload-path='s3://example-bucket/idno/' --url=https://example.com/ ...

   (Put the key and secret in the environment as your shell or deployment tool does, rather than typing them on a line that is kept in your shell's history.) For the web installer, set `IDNO_UPLOADPATH=s3://example-bucket/idno/`, `IDNO_AWS_REGION`, `IDNO_AWS_KEY` and `IDNO_AWS_SECRET` in the web server's or PHP's environment before you open the installer.
2. **The installer tries the bucket before it writes anything**, and stops with the reason if it cannot be used. When it works, it writes `uploadpath = 's3://example-bucket/idno/'` into `config.ini`. It never writes your key or secret, or any other `aws_*` setting.
3. **Add the settings to `config.ini`** (unless the web server's own environment already holds them, as it does if you set the web installer up that way), so that the site, which runs without the installer's environment, can reach the bucket:

        aws_region = 'eu-west-1'
        aws_key = 'AKIAEXAMPLEEXAMPLE'
        aws_secret = 'example-secret-do-not-use'
4. **Check the Diagnostics page** (see below).

### A new site on an S3-compatible service

Follow the same steps. The settings for your service are:

    uploadpath = 's3://example-bucket/idno/'
    aws_endpoint = 'https://objects.example.com'
    aws_region = 'auto'
    aws_path_style = true
    aws_key = 'EXAMPLEKEYID'
    aws_secret = 'example-secret-do-not-use'

Your service's documentation says which region name to use (some accept anything, some want a particular word such as `auto` or `us-east-1`) and whether it needs `aws_path_style`.

The same settings as environment variables, which is how you give them to the installer, and how a site set up that way keeps them:

    IDNO_UPLOADPATH=s3://example-bucket/idno/
    IDNO_AWS_ENDPOINT=https://objects.example.com
    IDNO_AWS_REGION=auto
    IDNO_AWS_PATH_STYLE=true
    IDNO_AWS_KEY=EXAMPLEKEYID
    IDNO_AWS_SECRET=example-secret-do-not-use

### A site that already exists

Put the same lines in `config.ini` (or the environment), but do not change `uploadpath` yet: the site would then look for its existing files in the bucket and find nothing. Add the `aws_*` settings, check the store, move the files, and only then change `uploadpath`. The steps are [below](#moving-the-files-you-already-have).

## Checking that it works

Sign in as an administrator and open **Diagnostics** in the administration side bar (`/admin/diagnostics/`). On a site with files in object storage, the upload path check writes one small file to the bucket, reads it back and deletes it, so it proves the site can do all three. Nothing else in the bucket is touched. If it cannot, the page says why:

| What the page says | What it means and what to do |
|---|---|
| "its settings in config.ini or the environment are wrong" (and which one) | A setting is missing or not allowed: `aws_key` without `aws_secret` (or the reverse), an `aws_endpoint` that is not a plain `https://host` address, an `aws_acl` that is not `none` or `private`, or an endpoint set with no key. Fix the setting it names. |
| "this server could not reach the service" | The name does not resolve, the connection is refused or times out, or the service answers with a server error. Check `aws_endpoint` for a typo, that this server's firewall lets it out to the service, and, if you use a proxy, the site's proxy settings. |
| "the service refused the access key" | The key or secret is wrong, expired, or missing from this server. Check `aws_key` and `aws_secret`. |
| "does not let the access key read, write or delete files" | The key is accepted but the bucket's policy does not allow that step (it names which). Compare it with the policy above. |
| "no bucket with the name in uploadpath" | The bucket does not exist for this key and service. Check the name in `uploadpath`. |
| "the bucket is in another region than the one in aws_region" | Set `aws_region` to the bucket's region. |
| "for a reason Idno does not know" | The server's error log holds what the service answered (its status and error code). Look there. |

The report never shows your key, your secret or the bucket's address, so it is safe to paste when you ask for help.

## Moving the files you already have

`idno:files:move` copies every uploaded file from where the site keeps them now to another place, and reads each copy back to check it matches. It changes no setting; at the end it prints the lines to put in `config.ini`. It is safe to run again, and the first copy can run while the site is in use. **The last run cannot**: Idno has no maintenance mode, so you stop the site yourself for it (step 4), and that is a required step.

Run it from Idno's folder, as the same user as the web server (for example `sudo -u www-data php bin/console ...`).

1. **Set the S3 settings but not `uploadpath`.** Add `aws_region`, `aws_key`, `aws_secret` and, for a service other than AWS, `aws_endpoint` and `aws_path_style` to `config.ini`. The site keeps using its folder, because `uploadpath` has not changed.
2. **Try it without writing anything.**

        php bin/console idno:files:move --to=s3://example-bucket/idno/ --dry-run

   It reads both places and says how many files it would copy and how big they are. It writes and removes nothing. If it says the folder holds nothing, see "If it finds nothing" below.
3. **Copy, with the site running.**

        php bin/console idno:files:move --to=s3://example-bucket/idno/

   It prints how many objects it has looked at as it goes, and at the end the totals. It exits with `0` when everything is copied and checked, `1` when something failed, did not match or could not be opened, and `2` when it refused what you typed (nothing was done). A file that is already there and identical is left alone, so if it stops (a dropped connection, a Ctrl-C), run the same command again and it carries on.
4. **Stop the site, and copy again.** People may have uploaded files since the copy began, and anyone who uploads between the last copy and the switch would have a file that exists only in the old place. So stop the site: have the web server answer `503` for it (a maintenance page, or a rule that refuses every request), or stop PHP (for example PHP-FPM). The command line is not affected by either. Then run the same command once more; it copies only what is new:

        php bin/console idno:files:move --to=s3://example-bucket/idno/

   **It must exit with `0`.** If it does not, fix what it names and run it again, still with the site stopped. Do not go on until a run ends with `0`.
5. **Switch.** Put these lines in `configuration/config.ini`, as the command prints them at the end (your key and secret stay where they are, if the target is on the same account and service). A site configured with the environment changes `IDNO_UPLOADPATH` (and drops the older `IDNO_AWS_S3_*` group) instead:

        uploadpath = 's3://example-bucket/idno/'
        aws_region = 'eu-west-1'

   Leave `file_path_host` alone. It is the name of the folder inside the store, and it is the same in the new one. Nothing in your posts says where the files are, so nothing else needs to change.
6. **Start the site.**
7. **Check it.** Open the Diagnostics page, and look at a few posts with pictures, one of them a private post if you have one.
8. **Only then remove the old copies, if you want to.** Nothing needs to go: the old folder is a free backup for as long as you keep it. When you are sure the new store is right, delete the old folder by hand.

   As another way, the command can remove the old copies itself in the last run of step 4, with the site stopped: add `--delete-source --yes`, and change `config.ini` before you start the site.

        php bin/console idno:files:move --to=s3://example-bucket/idno/ --delete-source --yes

   It removes a file only after both of its copies are checked, and keeps any file that changed while it ran (run it again for those). It refuses to run without `--yes`, and it cannot be undone. The site uses the old store until `config.ini` is changed, so it must not be started before then.

If the target is on another account or service than the one in `config.ini`, give it its own settings in the environment, never on the command line (a secret there is visible to everyone on the machine): `IDNO_TARGET_AWS_KEY`, `IDNO_TARGET_AWS_SECRET`, `IDNO_TARGET_AWS_ENDPOINT`, `IDNO_TARGET_AWS_REGION`, `IDNO_TARGET_AWS_PATH_STYLE` and `IDNO_TARGET_AWS_ACL`. If any of the key, secret or endpoint is set, none of the site's own `aws_*` settings is used for the target. At the end the command tells you which settings to give `config.ini`.

### If it finds nothing, or does not finish cleanly

* "The store holds nothing in the folder ...": your files are in another folder of the upload directory. The command lists the other folders it saw. Set `file_path_host` in `config.ini` to the right one, and run it again.
* A list of objects that "did not match" or "failed" names the first of them. The bad copy is removed from the target and the source is kept. Run the command again; if the same ones fail, the target's address, key or policy is likely the cause, and the Diagnostics page (after you switch) or the error log says which.
* "The move stopped after ... objects in a row failed": the source or the target is not usable. Fix that and run it again.
* "The target is the place the site already uses", or "one inside the other": `--to` must be a different place from `uploadpath`, and neither may sit inside the other.

## Going back to a folder on the server

The same command works in the other direction. Give it a folder, as an absolute path, and the site's S3 settings stay in `config.ini` while it runs:

    php bin/console idno:files:move --to=/var/www/idno-uploads/ --dry-run
    php bin/console idno:files:move --to=/var/www/idno-uploads/

The web server's user must be able to write to the folder (and it should not be inside the document root: see [Where uploaded files go](instructions.md#where-uploaded-files-go)). Then set `uploadpath = '/var/www/idno-uploads/'` and remove the `aws_*` settings, which a folder does not use.

## What to expect

* **Files still go through the site.** A visitor asking for a file asks Idno, which checks who may see it, reads it from the store and sends it. So a private post's files stay private, and the bucket is never public. It also means your server carries the traffic for each file.
* **For busy public media, put a CDN in front of the site.** Files are sent with caching headers, so a content delivery network (or a caching proxy) in front of your site's address takes most of the load. Do not point a CDN at the bucket.
* **Three requests to the store for each file shown**: two to find it and one to read it. Most providers charge a very small amount per request; if yours charges for traffic out, a file's bytes are counted each time it is sent.
* **The largest file is 5 GB.** Idno stores each file in a single request, which S3 limits to 5 GB.
* **Moving needs temporary disk.** While `idno:files:move` reads from the store (when you go from object storage to a folder, or from one bucket to another), it keeps one file at a time in the server's temporary folder, so it needs free space equal to your largest file.
* **Certificate checking applies to storage too.** If you turn off certificate checking for the site (`disable_ssl_verify = true`), it is off for traffic to the store as well. Leave it on. The site's proxy settings apply to storage traffic.
* **An outage looks like an outage.** If the service cannot be reached or refuses the site's key, a visitor asking for a file gets an error page (HTTP 503, which no cache keeps), not "not found". A service that cannot be reached is given three seconds and no second try, so the page comes quickly; one that accepts the connection and then says nothing is waited for up to a minute. Nothing is deleted because of it, and the files appear again when the service does.
* **Your key is yours to keep safe.** It lives in `configuration/config.ini` or the environment, never in the database (a setting that comes from `config.ini` or the environment is never saved with the site's settings), the Site Settings page, the logs or the diagnostics. Do not commit `config.ini` to a repository.
