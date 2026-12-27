<?php

namespace Idno\Core {

    use Idno\Portability\ArchiveExporter;
    use Idno\Portability\BloggerImporter;
    use Idno\Portability\FeedExporter;
    use Idno\Portability\ImportedImages;
    use Idno\Portability\ImportedMedia;
    use Idno\Portability\SiteFacts;
    use Idno\Portability\WordPressImporter;

    /**
     * Import and export, as they were called before they became services.
     *
     * @deprecated These static methods stay for one release, for code that calls them: each one calls the
     *             service that does the work (Idno\Portability\ArchiveExporter, FeedExporter,
     *             WordPressImporter, BloggerImporter, ImportedMedia), which is what to call instead.
     */
    class Migration extends \Idno\Common\Component
    {

        /**
         * Prepares a folder containing all of this site's data.
         *
         * @deprecated Use Idno\Portability\ArchiveExporter::exportToFolder().
         * @param  string|false $dir Folder to write into, or false for a new one.
         * @return string|false the folder
         */
        static function exportToFolder($dir = false)
        {
            set_time_limit(0);  // Switch off the time limit for PHP

            return Idno::container()->get(ArchiveExporter::class)->exportToFolder($dir ?: null);
        }

        /**
         * Given the path to an Idno export folder, creates a zip archive of it and returns the path to that.
         * The archive is made in a directory of its own, in the temporary directory, that only the web server's
         * user can enter (mode 0700) and whose name cannot be guessed, never at a name anyone can predict.
         * The caller removes the archive and its directory when it is done (the directory is the archive's parent).
         *
         * @deprecated Use Idno\Portability\ArchiveExporter::zip().
         * @param  string $path      The export folder, which must hold an `idno.json` (or the older `known.json`).
         * @param  mixed  $save_path Not used.
         * @return string|false The path of the zip, or false when the folder is not an export or the archive could not be made.
         */
        static function archiveExportFolder($path, $save_path = false)
        {
            if (!is_dir($path) || !(file_exists(rtrim($path, '/\\') . DIRECTORY_SEPARATOR . 'idno.json') || file_exists(rtrim($path, '/\\') . DIRECTORY_SEPARATOR . 'known.json'))) {
                return false;
            }
            $exporter = Idno::container()->get(ArchiveExporter::class);
            $private  = rtrim(Idno::site()->config()->getTempDir(), '/\\') . DIRECTORY_SEPARATOR . 'idno-archive-' . bin2hex(random_bytes(16));
            if (!@mkdir($private, 0700)) {
                Idno::site()->logging()->debug('archiveExportFolder() could not make its private directory');

                return false;
            }
            $zip = $private . DIRECTORY_SEPARATOR . $exporter->archiveName();
            try {
                $exporter->zip($path, $zip);
            } catch (\Throwable $e) {
                Idno::site()->logging()->debug('archiveExportFolder() failed: ' . get_class($e));
                ArchiveExporter::removeTree($private);

                return false;
            }

            return $zip;
        }

        /**
         * Exports the site and returns the path to the archive of it.
         *
         * @deprecated Use Idno\Portability\ArchiveExporter::export(), which stores the archive for administrators.
         * @param  string|false $dir Folder to export into, or false for a new one.
         * @return bool|string The path of the archive, or false when the export failed. The folder it was built in is removed.
         */
        static function createCompressedArchive($dir = false)
        {
            if ($path = self::exportToFolder($dir)) {
                if ($archive = self::archiveExportFolder($path)) {
                    self::cleanUpFolder($path);

                    return $archive;
                }
                self::cleanUpFolder($path);
            }

            return false;
        }

        /**
         * Given the path to an archive folder, recursively removes it
         *
         * @deprecated Use Idno\Portability\ArchiveExporter::removeTree().
         * @param string $path The folder to remove, with everything in it.
         */
        static function cleanUpFolder($path)
        {
            ArchiveExporter::removeTree((string)$path);
        }

        /**
         * Given the XML source of a feed (Blogger's Atom, or the RSS Idno exports), imports each post as the signed-in user.
         *
         * @deprecated Use Idno\Portability\BloggerImporter::import(), which reads a file.
         * @param  string $xml The XML source of the feed.
         * @return bool True when at least one post was imported. False when nobody is signed in or nothing was imported.
         */
        static function importFeedXML(string $xml): bool
        {
            return self::importString($xml, BloggerImporter::class);
        }

        /**
         * Replaces the pictures of a post's HTML that are on $src_url (or a subdomain) with copies kept by the site.
         *
         * @deprecated Use Idno\Portability\ImportedImages and ImportedMedia.
         * @param  string $body    The post's HTML.
         * @param  string $src_url The address of the site the pictures came from.
         * @return string The HTML with the pictures that could be copied now pointing at this site.
         */
        static function importImagesFromBodyHTML(string $body, string $src_url): string
        {
            $media = Idno::container()->get(ImportedMedia::class)->forDomain($src_url);

            return ImportedImages::bring($body, $media, Idno::container()->get(SiteFacts::class)->url())[0];
        }

        /**
         * Given the XML source of a Blogger export, imports each post into Idno as the signed-in user.
         *
         * @deprecated Use Idno\Portability\BloggerImporter::import(), which reads a file.
         * @param  string $xml The XML source of the Blogger export.
         * @return bool True when at least one post was imported.
         */
        static function importBloggerXML(string $xml): bool
        {
            return self::importString($xml, BloggerImporter::class);
        }

        /**
         * Given the XML source of a WordPress export, imports each post into Idno as the signed-in user.
         *
         * @deprecated Use Idno\Portability\WordPressImporter::import(), which reads a file.
         * @param  string $xml The XML source of the WordPress export.
         * @return bool True when at least one post was imported.
         */
        static function importWordPressXML(string $xml): bool
        {
            return self::importString($xml, WordPressImporter::class);
        }

        /**
         * Retrieve all posts as an RSS feed
         *
         * @deprecated Use Idno\Portability\FeedExporter::rss() (chunks) or stream() (a readable stream).
         * @param  bool|true $hide_private Should we hide private posts? Default: true.
         * @param  string    $user_id      The record id of the user to export for (`User::getID()`; a public id exports nothing). Default: all users.
         * @param  bool|false $wxr_mode    Generate WXR (WordPress eXtended RSS) format. Default: false.
         * @return resource a readable stream on success, false on error
         */
        static function getExportRSS($hide_private = true, $user_id = '', $wxr_mode = false)
        {
            return Idno::container()->get(FeedExporter::class)->stream((bool)$hide_private, (string)$user_id, (bool)$wxr_mode);
        }

        /**
         * Writes the XML to a private temporary file, runs the importer on it as the logged-in user, and
         * removes the file.
         *
         * @param string $xml The XML source to import.
         * @param class-string<WordPressImporter|BloggerImporter> $importer The importer service to run
         *
         * @return bool True when at least one post was imported. False when nobody is signed in, no temporary file could be made, or nothing was imported.
         */
        private static function importString(string $xml, string $importer): bool
        {
            $path = tempnam(Idno::site()->config()->getTempDir(), 'import_');
            if ($path === false) {
                return false;
            }
            try {
                file_put_contents($path, $xml);
                $user = Idno::site()->session()->currentUserId();
                if (empty($user)) {
                    return false;
                }

                return Idno::container()->get($importer)->import($path, $user)['posts'] > 0;
            } finally {
                @unlink($path);
            }
        }

    }

}
