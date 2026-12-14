<?php

namespace IdnoPlugins\Photo\Tests {

    use Idno\Common\Page;
    use Idno\Core\Config;
    use Idno\Core\DataConcierge;
    use Idno\Core\DefaultTemplate;
    use Idno\Core\EventDispatcher;
    use Idno\Core\Idno;
    use Idno\Core\Language;
    use Idno\Core\Session;
    use Idno\Core\Template;
    use Idno\Files\LocalFileSystem;
    use IdnoPlugins\Photo\Photo;
    use PHPUnit\Framework\TestCase;

    /**
     * Mocked unit tests verifying that uploaded photo filenames are randomized
     * with bin2hex(random_bytes(...)) while keeping canonical extensions and
     * matching thumbnail keys across the upload pipeline.
     */
    class PhotoRandomFilenameTest extends TestCase
    {
        private $tmpDir;
        private $previousFiles;
        private $previousSite;
        private $previousPage;
        private $previousFilesystem;

        protected function setUp(): void
        {
            parent::setUp();

            $this->previousFiles = $_FILES;
            $this->tmpDir = sys_get_temp_dir() . '/idno_photo_rand_' . bin2hex(random_bytes(6));
            mkdir($this->tmpDir . '/uploads', 0777, true);

            $this->previousSite = $this->getStaticProperty(Idno::class, 'site');

            if ($this->previousSite === null) {
                $site = (new \ReflectionClass(Idno::class))->newInstanceWithoutConstructor();

                $config = (new \ReflectionClass(Config::class))->newInstanceWithoutConstructor();
                $config->config = [
                    'url'        => 'http://localhost/',
                    'uploadpath' => $this->tmpDir . '/uploads',
                    'host'       => 'localhost',
                ];

                $session = $this->createMock(Session::class);
                $session->method('isAdmin')->willReturn(false);
                $session->method('currentUser')->willReturn(null);

                $template = $this->createMock(DefaultTemplate::class);
                $template->method('sanitize_html')->willReturnArgument(0);
                $template->method('parseURLs')->willReturn('');

                $db = $this->createMock(DataConcierge::class);
                $db->method('processID')->willReturnArgument(0);

                $this->setObjectProperties($site, [
                    'db'         => $db,
                    'dispatcher' => new EventDispatcher(),
                    'config'     => $config,
                    'filesystem' => new LocalFileSystem(),
                    'session'    => $session,
                    'template'   => $template,
                ]);

                $this->setStaticProperty(Idno::class, 'site', $site);
                $this->setObjectProperties($site, [
                    'language' => new Language(),
                ]);
            } else {
                $this->previousPage = Idno::site()->currentPage();
                $this->previousFilesystem = $this->getObjectProperty(Idno::site(), 'filesystem');
                $this->setObjectProperties(Idno::site(), [
                    'filesystem' => new LocalFileSystem(),
                ]);
                Idno::site()->config()->uploadpath = $this->tmpDir . '/uploads';
            }

            $page = $this->createMock(Page::class);
            $page->method('getInput')->willReturnCallback(function (string $name, $default = null) {
                $inputs = [
                    'title'          => 'Mock Photo Upload',
                    'body'           => '<p>Testing randomized filenames</p>',
                    'tags'           => '#test',
                    'access'         => 'PUBLIC',
                    'publish_status' => 'published',
                    'nomention'      => '1',
                ];

                return $inputs[$name] ?? $default;
            });
            Idno::site()->setCurrentPage($page);
        }

        protected function tearDown(): void
        {
            $_FILES = $this->previousFiles;

            if ($this->previousSite === null) {
                $this->setStaticProperty(Idno::class, 'site', null);
            } else {
                $this->setObjectProperties(Idno::site(), [
                    'filesystem'  => $this->previousFilesystem,
                    'currentPage' => $this->previousPage,
                ]);
            }

            $this->removeDirectory($this->tmpDir);
            parent::tearDown();
        }

        public function testRandomizedFilenameGeneratesUniqueCanonicalNames(): void
        {
            $jpegPath = $this->createTempImage('jpeg', 100, 80);
            $pngPath = $this->createTempImage('png', 60, 60);
            $gifPath = $this->createTempImage('gif', 40, 40);
            $svgPath = $this->tmpDir . '/vector.svg';
            file_put_contents($svgPath, '<svg xmlns="http://www.w3.org/2000/svg"></svg>');

            $firstJpeg = Photo::randomizedFilename($jpegPath, 'IMG_1234.JPEG');
            $secondJpeg = Photo::randomizedFilename($jpegPath, 'IMG_1234.JPEG');
            $png = Photo::randomizedFilename($pngPath, 'passport-scan.png');
            $gif = Photo::randomizedFilename($gifPath, 'clip.gif');
            $svg = Photo::randomizedFilename($svgPath, 'diagram.svg');
            $longer = Photo::randomizedFilename($jpegPath, 'wide.jpg', 32);

            $this->assertMatchesRegularExpression('/^[0-9a-f]{32}\.jpg$/', $firstJpeg);
            $this->assertMatchesRegularExpression('/^[0-9a-f]{32}\.jpg$/', $secondJpeg);
            $this->assertNotSame($firstJpeg, $secondJpeg, 'Repeated calls must produce distinct random names.');
            $this->assertMatchesRegularExpression('/^[0-9a-f]{32}\.png$/', $png);
            $this->assertMatchesRegularExpression('/^[0-9a-f]{32}\.gif$/', $gif);
            $this->assertMatchesRegularExpression('/^[0-9a-f]{32}\.svg$/', $svg);
            $this->assertMatchesRegularExpression('/^[0-9a-f]{64}\.jpg$/', $longer);

            $this->assertStringNotContainsString('IMG_1234', $firstJpeg);
            $this->assertStringNotContainsString('passport-scan', $png);
        }

        public function testSaveDataFromInputRandomizesUploadedImageFilenamesAndSyncsThumbnails(): void
        {
            $firstTmp = $this->createTempImage('jpeg', 1200, 900);
            $secondTmp = $this->createTempImage('jpeg', 1000, 800);

            // Simulate two uploaded photos sharing the exact same client-supplied name
            $originalName = 'private-camera-IMG_0001.jpg';
            $_FILES = [
                'photo' => [
                    'name'     => [$originalName, $originalName, ''],
                    'type'     => ['image/jpeg', 'image/jpeg', 'application/octet-stream'],
                    'tmp_name' => [$firstTmp, $secondTmp, ''],
                    'error'    => [UPLOAD_ERR_OK, UPLOAD_ERR_OK, UPLOAD_ERR_NO_FILE],
                    'size'     => [filesize($firstTmp), filesize($secondTmp), 0],
                ],
            ];

            // Subclass Photo so publish() succeeds without requiring a database connection
            $photo = new class extends Photo {
                public function publish()
                {
                    return true;
                }

                public function getURL()
                {
                    return 'http://localhost/view/mock-photo';
                }
            };

            $this->assertTrue($photo->saveDataFromInput(), 'Mocked upload flow should succeed.');

            $attachments = $photo->getAttachments();
            $this->assertCount(2, $attachments, 'Both non-empty photo slots should be attached.');

            $storedNames = [];
            $fs = Idno::site()->filesystem();

            foreach ($attachments as $attachment) {
                $storedName = $attachment['filename'];
                $storedNames[] = $storedName;

                $this->assertNotSame($originalName, $storedName, 'Original filename must not be kept.');
                $this->assertStringNotContainsString('private-camera', $storedName);
                $this->assertMatchesRegularExpression('/^[0-9a-f]{32}\.jpg$/', $storedName);
                $this->assertStringEndsWith('/' . $storedName, $attachment['url']);

                // Verify the file exists in LocalFileSystem with the randomized filename metadata
                $storedFile = $fs->findOne($attachment['_id']);
                $this->assertNotFalse($storedFile, 'Stored file must exist in LocalFileSystem.');
                $this->assertSame($storedName, $storedFile->file['filename']);

                // Verify all thumbnail sizes are keyed under the exact same randomized filename
                foreach (['thumbs_large', 'thumbs_medium', 'thumbs_small'] as $thumbProp) {
                    $this->assertArrayHasKey($storedName, $photo->$thumbProp, "{$thumbProp} must be keyed by the randomized filename.");
                    $this->assertNotEmpty($photo->$thumbProp[$storedName]['id']);
                    $this->assertNotEmpty($photo->$thumbProp[$storedName]['url']);
                }
            }

            $this->assertCount(2, array_unique($storedNames), 'Duplicate client filenames must receive distinct randomized names.');
        }

        private function createTempImage(string $format, int $width, int $height): string
        {
            $path = $this->tmpDir . '/' . bin2hex(random_bytes(8)) . '.' . $format;
            $image = imagecreatetruecolor($width, $height);
            imagefilledrectangle($image, 0, 0, $width, $height, imagecolorallocate($image, 40, 120, 200));

            switch ($format) {
                case 'jpeg':
                    imagejpeg($image, $path, 85);
                    break;
                case 'png':
                    imagepng($image, $path);
                    break;
                case 'gif':
                    imagegif($image, $path);
                    break;
            }

            return $path;
        }

        private function setObjectProperties(object $object, array $properties): void
        {
            $ref = new \ReflectionObject($object);
            foreach ($properties as $name => $value) {
                $prop = $this->findProperty($ref, $name);
                $prop->setAccessible(true);
                $prop->setValue($object, $value);
            }
        }

        private function getObjectProperty(object $object, string $name)
        {
            $prop = $this->findProperty(new \ReflectionObject($object), $name);
            $prop->setAccessible(true);

            return $prop->getValue($object);
        }

        private function findProperty(\ReflectionClass $ref, string $name): \ReflectionProperty
        {
            while ($ref) {
                if ($ref->hasProperty($name)) {
                    return $ref->getProperty($name);
                }
                $ref = $ref->getParentClass();
            }

            throw new \RuntimeException("Property {$name} not found.");
        }

        private function getStaticProperty(string $class, string $name)
        {
            $prop = (new \ReflectionClass($class))->getProperty($name);
            $prop->setAccessible(true);

            return $prop->getValue();
        }

        private function setStaticProperty(string $class, string $name, $value): void
        {
            $prop = (new \ReflectionClass($class))->getProperty($name);
            $prop->setAccessible(true);
            $prop->setValue(null, $value);
        }

        private function removeDirectory(string $dir): void
        {
            if (!is_dir($dir)) {
                return;
            }
            $items = scandir($dir);
            if ($items === false) {
                return;
            }
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $path = $dir . '/' . $item;
                if (is_dir($path)) {
                    $this->removeDirectory($path);
                } else {
                    @unlink($path);
                }
            }
            @rmdir($dir);
        }
    }

}
