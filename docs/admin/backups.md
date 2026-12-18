# Backups

This page tells you what to copy to be able to bring your site back after a disk failure, a bad upgrade or a hosting
mistake, and how often to copy it. Idno does not make backups for you. Whoever runs the server, which may be you, has to.

## What to back up

A working site is made of four things. Back up the first three, and keep a note of the fourth.

| What | Where it is | Why it matters |
|---|---|---|
| **The database** | A MySQL or MariaDB database, or for a SQLite site the file `data/idno.sqlite` in the folder Idno is installed in | Every post, comment, member, setting and invitation. Without it you have nothing. |
| **The uploaded files** | The folder named by `uploadpath` in `config.ini` (the web installer uses `Uploads/`), or the S3 bucket an `s3://` upload path names | Photos, audio, members' pictures and other attachments. The database holds only their names. |
| **The configuration** | `configuration/config.ini` | The site's address, the database login and the upload path. Losing it leaves a site that cannot find its data. |
| **Plugins and themes you added** | `IdnoPlugins/` and `Themes/`, for folders that did not come with Idno | Idno itself can be installed again from a release, but a plugin you copied in is yours to keep. |

Keep `configuration/config.ini` as private as a password: it holds the database password. Never put it in a public
place. See [the configuration reference](../install/config.md).

## How to copy it

- **MySQL or MariaDB:** make a dump of the database with `mysqldump` (or the tool your host gives you) and store the file
  somewhere other than the server.
- **SQLite:** copy `data/idno.sqlite` while nobody is posting, or use SQLite's own backup command so that the copy is
  consistent while the site runs.
- **Uploaded files:** copy the whole upload folder. Keep the folder names as they are: the folder inside it that holds
  your files is found by name. For files on S3, turn on versioning on the bucket, or copy it to a second bucket.
- **Configuration, plugins and themes:** copy the files.

Store at least one copy away from the server, in a different place from the site's own disk or account. A copy on the
same disk does not survive the disk.

## How often

Copy the database daily if your members post daily, and the uploads at least as often. Keep several generations, not
only the latest, so that you can go back past a mistake you only notice a week later. Take an extra copy of everything
before an [upgrade](../install/upgrade.md) and before you delete the [legacy tables](site-settings.md#legacy-tables) of
an old site.

## The full archive is an extra copy, not the backup

On the [Export page](import-export.md#the-full-archive), **Full archive** makes one zip file with every post and its
files, the settings and a copy of the database's records. It is useful as one more copy that you can read without a
database server. It is not what you move a site with, and it leaves out the configuration file. Treat it like the
database: it holds every member's password hash, the private keys that sign each member's posts to the fediverse, and
every private post. Idno keeps only the latest archive, and removes it after a week.

## Check that you can restore

A backup you have not tried is a hope. Once, and again after big changes, set up a test copy:

1. Install the same version of Idno on a spare server or folder (see [Installation](../install/instructions.md)).
2. Load the database copy into a new database, put the uploads in place, and use a copy of `config.ini` with the new
   database login.
3. Open the copy, sign in, and look at a post with a photo.

[Moving your site](../install/data_migration.md) walks through the same steps for a real move, including what changes
if the address does.

## What a restore does to other servers

Restoring puts your site back as it was at the time of the copy. Posts made after that copy are gone from your site.
If they were already delivered to followers on the fediverse or saved to members' AT Protocol accounts, those copies
stay where they are, and they will point at posts your site no longer has. Anything waiting in the event queue when the
copy was made is restored with it, and runs when the worker starts. There is no way to recall what other servers have
already received, so back up often enough that a restore loses little.

## Where next

- Moving to a new server or domain: [Moving your site](../install/data_migration.md).
- Making the full archive: [Importing and exporting](import-export.md).
- Back to [Administering an Idno site](index.md).
