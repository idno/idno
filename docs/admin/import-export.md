# Importing and exporting

This page shows you how to take a copy of your site out of Idno, as a feed of its posts or as a full archive you can
restore from, and how to bring posts in from a WordPress or Blogger blog.

## Exporting

Open `/admin/export/` ("Export" in the menu). You can download your site's posts in two formats, or make a full
archive.

**Generate RSS file**
: Press **Download file** to get an RSS feed of your posts. Many blogging tools can read RSS, and so can the WordPress
  importer of another Idno site.

**Generate WordPress (WXR) file**
: Press **Download WXR file** to get a file in WordPress eXtended RSS (WXR), the format WordPress imports. It
  carries more than plain RSS, such as post dates, slugs and comments.

Each has a switch, **Include private posts?**. Leave it off to export only public posts. Turn it on to include posts
that only some people can see, and drafts: as an administrator you get every member's, and they are marked as private
or as drafts in the file. Be careful where you take a file with private posts: the site you import it into may show
everything in it to everyone.

Large sites can take a while to export: keep the page open until the download starts.

### The full archive

**Full archive** makes a complete copy of your site as one zip file: every post and its files, the settings, and the
records of the database. It is a complete copy to keep as an extra backup; to move a site, copy its database and uploads (see [Moving your site](../install/data_migration.md)).

Press **Create archive**. It is made in the background, so you can leave the page, and you get an email when it is
ready (so set up [Email](email.md) first). The page then shows **Download your data** with the date it was made.
Pressing **Re-archive your data** makes a new one, which replaces the old.

!!! warning "Keep the archive as carefully as the database itself"
    The archive holds every member's password hash and the private keys that sign each member's posts to the
    fediverse, so whoever has it can sign as any member. It holds every private post, and, with the Moderation plugin,
    the reports and who made them, except the ones about the administrator who makes the archive. Only administrators can download it. Idno removes it from the site when you make a
    new one and after a week. Look through `config.json` in it before you share it: it leaves settings out by their
    names.

Making the archive needs the PHP `zip` extension. Without it the page says so, and the RSS and WordPress exports still
work.

If some post or file could not be written, the email says how many, and the database copy in the archive still holds
them. If it says files could not be read, check where your files are kept and make the archive again.

### Exporting from the command line

Whoever runs the server can also export from the command line, from the folder Idno is installed in:

    php bin/console export > export.json

This writes the site's posts as JSON, together with the members who wrote them, and each post's access setting. It
reads every post whatever its audience, and it includes each member's email address, so keep the file private. Run it
as the web server's user, as with the other [console commands](../install/advanced.md). Another command,
`ghost-export`, writes posts in the format of the Ghost publishing platform; see [Official plugins](../plugins/project.md).

## Importing

Open `/admin/import/` ("Import" in the menu). You can import:

**WordPress**
: Upload the XML file that WordPress makes under Tools, then Export. An RSS file exported from another Idno site
  works too. Each published blog post becomes a post on your site: a text post, or a status update when it has no
  title and is short. Categories become hashtags, comments come with their posts, and pictures stored on WordPress.com
  are copied to your site. A post that is private or a draft at its source stays private or a draft here. Pages and
  other content are skipped.

**Blogger**
: Upload the XML file Blogger makes when you back up your content. Each post becomes a text post on your site, its
  labels become hashtags, its comments come with it, and pictures stored on Blogspot are copied to your site. Drafts
  stay drafts. A Blogger page is imported as a post too, with its own date.

Choose the file, then press **Import your data**. The import runs in the background, so you can leave the page. When
it has finished, you get an email saying whether it worked (so set up [Email](email.md) first). Imported posts are
yours: they belong to the administrator who ran the import, and keep the dates they had on the old site. An import
that fails over and over stops, and the email says so; the site's log says why.

Nothing you import is announced. Your site sends no webmentions, tells no hub and delivers nothing to followers for
imported posts.

Importing the same file twice makes the posts twice, so look at what the first try brought in before you try again.

## Where next

- Set up email, so that you hear when an import or an archive is ready: [Email](email.md).
- Change what your homepage shows once the posts are in: [Homepage content](site-settings.md#homepage-content).
- Moving the whole site to another server: [Moving your site](../install/data_migration.md).
- Back to [Administering an Idno site](index.md).
