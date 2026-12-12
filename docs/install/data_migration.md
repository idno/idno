# Moving your site

You can move an Idno site to another server, to another domain, or both, and keep everything: your posts, your files, your members, and the links other people have made to you. The site's address is one setting (`url`), and the files and the database come with you as they are. You do not edit your data.

Read the steps once before you start. The only time your site is unavailable is between stopping the old one and pointing the domain at the new one.

If your site is on the fediverse and you are changing its domain, read ["What other sites and people see"](#what-other-sites-and-people-see) first: your followers will need to follow you again.

## Move to a new server or a new domain

1. **Back up the old site.** Copy its database and its `Uploads/` folder (the folder `uploadpath` names) somewhere safe. The full archive on the export page is a good extra copy, but it is not what you move.
2. **Stop changes.** Switch off posting on the old site (or just stop using it) so nothing is written between the copy and the switch.
3. **Install Idno on the new server**, the same version as the old site, as described in [Installation](instructions.md). Do not set up a site in it yet: you will use the old one.
4. **Copy the database.** For MySQL or MariaDB, dump the old database and load the dump into a new one on the new server. For SQLite, copy the database file.
5. **Copy the files.** Put the contents of the old `Uploads/` folder in the new site's upload folder. Keep the folder names as they are: the folder inside `Uploads/` that holds your files keeps its name, and Idno finds it by itself. If your files are in an S3 bucket (an `s3://` upload path), leave them where they are and point `uploadpath` at the same bucket and prefix.
6. **Copy `configuration/config.ini`** to the new server and change it:
    * `url`: the new address of the site, for example `https://example.net/`.
    * `previous_addresses`: the address the site had, so links made to it keep working:

            url = 'https://example.net/'
            previous_addresses[] = 'https://old.example/'

    * the database and `uploadpath` settings, if they are different on the new server.

    Moving more than once? List every address the site has had. If you set the site up from environment variables, use `IDNO_URL` and `IDNO_PREVIOUS_ADDRESSES` (a comma-separated list).

    Only changing from `http` to `https`? List the `http` address in `previous_addresses` the same way: either one is recognised. If your site lives in a folder of the domain (`https://example.net/blog/`), put the whole address in `url`; your files are not affected by the folder.
7. **Point the domain at the new server**, with a certificate for it, and start the site.

That is all. Do not search and replace in the database or the files.

## Check it worked

* Sign in, and look at your home page, a post with a photo, and your profile.
* Open one of your old post links, with the old domain. If the old domain still reaches the server, you get the post, and every link on the page points at the new address. If it does not, check that the address is in `previous_addresses`.
* Look at your feed (`/feed.xml`) and post something new.

Idno finds your files by itself, and then remembers where they are (the setting `file_path_host`, see [Configuration](config.md)), so they stay found whatever happens to the address. If its files are in several folders and none is named after your address, it writes a line in the site's log and looks in the folder named after your address: add `file_path_host = 'the-folder-name'` to `config.ini` to say which folder is yours.

If your files were already split between two folders of the upload folder (a site that was moved before and then took new uploads), Idno uses the first of the folders named after your addresses that holds files, the current address's before the old ones, and says which in the log. Put them together: move the files from one folder into the other (the folders inside are the same shape, so they merge), then set `file_path_host` to the name of the folder you kept.

## What other sites and people see

* **Your posts keep their identity.** Every post, comment and member has a permanent id that does not change when the address does: your feed's items, and the ids that other servers hold for your posts, stay as they were. Posts you write after the move have ids under the new address.
* **Old links still find your posts.** A webmention, a reply or a Micropub request (an edit or a delete) that names a post by its old address reaches the post, and so does a visit to the old address, as long as the old name still reaches your server. You get the page itself, not a redirect: if you want browsers to move to the new address, ask your web server to redirect the old name. That is a web server setting, not an Idno one.
* **Your pages show the new address.** Links, images and comments Idno draws for you carry the address the site has now. Links you typed into a post stay as you wrote them.
* **Fediverse followers have to follow you again.** A member's fediverse address (`@you@old.example`) belongs to the domain. After the move it is `@you@new.example`, and people who followed the old one keep following an account that no longer posts. Idno does not yet send a move notice. Before you move, post a note that says where you are going, and keep the old name pointing at your site as long as you can, so old links keep opening. After the move, ask your followers to follow the new address.
* **Standard.site Sync (AT Protocol).** Posts already sent keep their place: each is stored under its own id, with a path that has no domain in it. The address your publication records is the old one until you open your account settings, Standard.site Sync, and press "Sync all my posts": do it once after the move.

## Moving from Idno 1.x

If your site runs Idno 1.x (a site hosted by `<name>.idno.co`, say), move and upgrade it in two steps: first set up the site on the new hosting from its backup as described in [Upgrading Idno](upgrade.md), then give it its new `url` with the old address in `previous_addresses` **before** you run the upgrade, so the upgrade recognises the old addresses in your posts and your members' profiles. The folder of your files in the backup is named after your old domain: put it inside `Uploads/` as it is, and set `file_path_host` to its name in `config.ini` so the upgrade looks there. If Idno hosted you, a support ticket gets you the files; the monthly backup holds the database.

## The export and import pages

An administrator finds these under Site Configuration, "Export" and "Import".

### Export

* **RSS file** and **WordPress (WXR) file**: your posts as a feed that other sites read. "Include private posts?" is off by default. Off, the file holds public, published posts only, **also for an administrator**. On, an administrator's file holds every member's private posts and drafts as well, and each private post or draft is marked `private` or `draft` in the file, so a site that imports it does not publish it. A member's own export (Account, "Export your data") holds that member's posts only.
* **Full archive** (needs the PHP `zip` extension: without it the page says so instead of offering the button): a complete, restorable copy of the site as one zip file: every entity as JSON and as HTML, every attached file, the settings (`config.json`, with passwords, keys and secrets left out *by the name of the setting*: it is a list of names that look like secrets, so a secret kept under another name would be in it, and you should read `config.json` before you share the archive; never the configuration file), and `exported_data.sql`, the stored records exactly as they are. **It contains every account's password hash and every user's private key for signing their posts to the fediverse (whoever has the archive can sign as any user), and every private post: keep it as carefully as a backup of your database.** In the entity JSON, a post's `access` is `PUBLIC`, `SITE`, or `PRIVATE` for a post limited to a member or group; a post is never written as more public than it is. `exported_data.sql` holds the records exactly as stored. Only administrators can download it, and it is removed when you make a new one and when it is a week old (checked when the export page is loaded). One archive is made at a time; you are emailed when it is ready, and the export page then links to it. It is made by the queue's worker when the site's queue is asynchronous, and right after the page answers otherwise.

### Import

* **WordPress**: a WordPress export file (an RSS file exported from another Idno site works too). Each post becomes an article, or a note when it has no title and is short. A private post (or one with a password) is imported private to you, and a draft, a pending or a scheduled post as a draft: an import never publishes what was not published. Pages, attachments and posts in the trash are skipped. Approved comments become replies (not spam, pending comments, pingbacks or trackbacks). Pictures on wordpress.com are copied to your site.
* **Blogger**: a Blogger export file. Posts become articles, drafts stay drafts, **pages become articles too** (Idno has no pages), and comments become replies. Pictures on blogspot.com are copied; most Blogger pictures are on blogger.googleusercontent.com, and stay where they are.
* Nothing you import is announced: it is not sent to your followers, syndicated, sent as a webmention or pinged to a hub.
* The file can be up to 32 MB: export a shorter period from the other site and import the files one after another. Importing the same file twice makes every post twice. An item the import cannot save is skipped and the rest goes on; the mail says how many posts were imported. If an import stops part-way, the posts already imported stay: check your posts before you upload the file again, and Idno will not run an upload it had already started (a requeued or duplicated job for the same upload; uploading the same file again is a new upload and imports its posts again). An import that meets 25 errors in a row (items that could not be saved one after another) stops, counts as failed, and its mail says so and how many posts it had imported: look in the site's log.
* You are emailed when the import is done, or when it failed (a file that is empty, is not XML or holds no post).
