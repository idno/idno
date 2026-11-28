<?php

namespace Tests\Core {

    /**
     * Every web server configuration the project ships refuses the folders and scripts that must never be
     * served: the site's configuration, the stored uploads (a file reached by its path skips the file page and
     * with it the post's access rules and the export archive's administrators-only mark), tests, docs, the
     * command-line installer, PHP files of installed libraries and the command-line scripts, in any letter
     * case (a file system that ignores case serves uploads/ as Uploads/), while the assets of the site and of
     * its libraries are still served.
     *
     * The deny rules are read out of each configuration and run against sample paths, with the letter-case
     * flag the configuration gives them, so a rule that is there but does not match (case-sensitive, misplaced
     * after a location that serves the file) fails too. No web server is needed.
     */
    class ShippedServerConfigurationTest extends \PHPUnit\Framework\TestCase
    {
        const DENIED = [
            '/Uploads/127.0.0.1/a/b/c/d/0123456789abcdef0123456789abcdef.file',
            '/Uploads/127.0.0.1/a/b/c/d/0123456789abcdef0123456789abcdef.data',
            '/Uploads/photo.png',
            '/uploads/127.0.0.1/a/b/c/d/0123456789abcdef0123456789abcdef.file',
            '/UPLOADS/readme.txt',
            '/uPlOaDs/x.data',
            '/Uploads/',
            '/Uploads',
            '/configuration/example.com.ini',
            '/Configuration/example.com.ini',
            '/CONFIGURATION/notes.txt',
            '/Tests/Core/fixtures/http_server.php',
            '/tests/anything.json',
            '/docs/install/config.md',
            '/DOCS/changelog.md',
            '/warmup/CLI/CLIInstaller.php',
            '/warmup/cli/CLIInstaller.php',
            '/idno.php',
            '/known.php',
            '/IDNO.PHP',
            '/Known.php',
            '/vendor/symfony/console/Application.php',
            '/Vendor/a/b.PHP',
        ];

        const SERVED = [
            '/index.php',
            '/js/idno.min.js',
            '/css/idno.min.css',
            '/gfx/logos/logo.png',
            '/IdnoPlugins/Photo/js/photo.js',
            '/vendor/twbs/bootstrap/dist/css/bootstrap.min.css',
            '/vendor/npm-asset/jquery/dist/jquery.min.js',
            '/vendor/tinymce/tinymce/tinymce.min.js',
            '/warmup/index.php',
            '/uploadsfoo/x',
            '/profile/uploads',
            '/file/0123456789abcdef0123456789abcdef',
        ];

        private $root;

        protected function setUp(): void
        {
            $this->root = dirname(__DIR__, 2);
        }

        /**
         * @return array relative path => kind of configuration
         */
        private function configurations()
        {
            return [
                '.htaccess'                                  => 'apache',
                'warmup/webserver-configs/htaccess.dist'     => 'apache',
                'warmup/webserver-configs/htaccess-2.4.dist' => 'apache',
                'warmup/webserver-configs/nginx.conf'        => 'nginx',
                'docker/caddy/Caddyfile'                     => 'caddy',
                'Tests/build/router.php'                     => 'router',
            ];
        }

        /**
         * Regular expressions (with flags) for the requests a configuration refuses outright, applied to a path
         * that starts with a slash.
         *
         * @return array
         */
        private function denyRules($kind, $text)
        {
            $rules = [];
            switch ($kind) {
                case 'apache':
                    // The forbidding rewrite rules ([F], [F,NC]) that come before the one that hands everything to
                    // index.php. In a directory context Apache matches the path without its leading slash.
                    $before = explode('index.php?', $text)[0];
                    preg_match_all('~^\s*RewriteRule\s+(\S+)\s+-\s+\[F(,NC)?\]~m', $before, $m, PREG_SET_ORDER);
                    foreach ($m as $rule) {
                        $rules[] = '~' . str_replace('~', '\~', ltrim($rule[1], '^') === $rule[1] ? $rule[1] : '^/' . ltrim($rule[1], '^')) . '~' . (($rule[2] ?? '') !== '' ? 'i' : '');
                    }
                    break;
                case 'caddy':
                    preg_match_all('~path_regexp\s+\w+\s+(\S+)\s*\n\s*respond\s+@\w+\s+40[34]~', $text, $m, PREG_SET_ORDER);
                    foreach ($m as $rule) {
                        $pattern = $rule[1];
                        $flags   = '';
                        if (strpos($pattern, '(?i)') === 0) {
                            $pattern = substr($pattern, 4);
                            $flags   = 'i';
                        }
                        $rules[] = '~' . str_replace('~', '\~', $pattern) . '~' . $flags;
                    }
                    break;
                case 'router':
                    // Every preg_match of the first refusal block, up to the response code 403
                    $block = explode('http_response_code(403)', $text)[0];
                    preg_match_all("~preg_match\\('(#[^']+#[a-z]*)'~", $block, $m);
                    $rules = $m[1];
                    break;
            }

            return $rules;
        }

        private function refused(array $rules, $path)
        {
            foreach ($rules as $rule) {
                if (preg_match($rule, $path) === 1) {
                    return true;
                }
            }

            return false;
        }

        /**
         * A letter-case variant of an uploads or configuration path was served by a site on a file system that
         * ignores case, or by a rule that only knew the spelling `Uploads`.
         */
        public function testEveryShippedConfigurationRefusesWhatMustNotBeServedInAnyLetterCase()
        {
            foreach ($this->configurations() as $file => $kind) {
                if ($kind === 'nginx') {
                    continue;
                }
                $rules = $this->denyRules($kind, file_get_contents($this->root . '/' . $file));
                $this->assertNotSame([], $rules, $file . ': no deny rule was found');
                foreach (self::DENIED as $path) {
                    $this->assertTrue($this->refused($rules, $path), $file . ' must refuse ' . $path);
                }
                foreach (self::SERVED as $path) {
                    $this->assertFalse($this->refused($rules, $path), $file . ' must serve ' . $path);
                }
            }
        }

        /**
         * nginx picks ONE location for a request: an exact one, else the longest prefix; when that prefix is
         * `^~` it wins and no regular expression is tried; otherwise the FIRST matching regular expression
         * location in the file's order wins over the prefix. So a deny rule that is a plain prefix, or that
         * comes after the static-asset or .php location, hands an uploaded .png or a PHP script to the
         * location that serves it. This picks the location for each path as nginx does.
         */
        public function testNginxPicksADenyingLocationForEveryPathThatMustNotBeServed()
        {
            $text = file_get_contents($this->root . '/warmup/webserver-configs/nginx.conf');
            preg_match_all('#location\s+(=|\^~|~\*|~)?\s*(\S+)\s*\{([^{}]*)\}#', $text, $m, PREG_SET_ORDER);
            $locations = [];
            foreach ($m as $l) {
                $locations[] = ['modifier' => $l[1], 'pattern' => $l[2], 'deny' => strpos($l[3], 'deny all') !== false];
            }
            $this->assertGreaterThan(8, count($locations), 'the locations were read');

            $paths = array_merge(self::DENIED, ['/UPLOADS/x.png', '/Uploads/x.php', '/uploads/a/b.jpg', '/Uploads/a.css', '/UpLoads/x.js', '/.git/config']);
            foreach ($paths as $path) {
                $chosen = $this->nginxLocation($locations, $path);
                $this->assertNotNull($chosen, $path);
                $this->assertTrue($chosen['deny'], 'nginx would serve ' . $path . ' from location ' . $chosen['modifier'] . ' ' . $chosen['pattern']);
            }
            foreach (self::SERVED as $path) {
                $chosen = $this->nginxLocation($locations, $path);
                $this->assertTrue($chosen === null || !$chosen['deny'], 'nginx would refuse ' . $path);
            }
        }

        private function nginxLocation(array $locations, $path)
        {
            $prefix = null;
            foreach ($locations as $location) {
                if ($location['modifier'] === '=' && $location['pattern'] === $path) {
                    return $location;
                }
                if (($location['modifier'] === '' || $location['modifier'] === '^~') && strpos($path, $location['pattern']) === 0
                    && ($prefix === null || strlen($location['pattern']) > strlen($prefix['pattern']))) {
                    $prefix = $location;
                }
            }
            if ($prefix !== null && $prefix['modifier'] === '^~') {
                return $prefix;
            }
            foreach ($locations as $location) {
                if (($location['modifier'] === '~' || $location['modifier'] === '~*')
                    && preg_match('#' . str_replace('#', '\\#', $location['pattern']) . '#' . ($location['modifier'] === '~*' ? 'i' : ''), $path) === 1) {
                    return $location;
                }
            }

            return $prefix;
        }

        /**
         * The folder of stored files refuses everything itself, so a server that ignores the root rules (or
         * a site that copied a configuration made before them) still does not hand out a file by its path.
         */
        public function testTheUploadsFolderRefusesEverythingItself()
        {
            $text = file_get_contents($this->root . '/Uploads/.htaccess');
            $this->assertStringContainsString('Require all denied', $text);
            $this->assertStringContainsString('Deny from all', $text, 'Apache 2.2 and 2.4 without mod_authz_core');
        }
    }
}
