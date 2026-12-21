<?php

namespace Tests\Core {

    use ConsolePlugins\GhostExport\Main;
    use IdnoPlugins\Text\Entry;
    use Symfony\Component\Console\Input\ArrayInput;
    use Symfony\Component\Console\Output\NullOutput;

    class GhostExportPagesTest extends \Tests\IdnoTestCase
    {

        // Catches: the Ghost export dropping the posts after the last full page of 500, so a small site gets no file
        public function testPostsThatDoNotFillAPageAreWritten()
        {
            $post = new Entry();
            $post->setOwner($this->user());
            $post->title = 'Last page of a Ghost export';
            $post->body = '<p>Left over #ghostlastpage</p>';
            $post->setAccess('PUBLIC');
            $this->assertNotEmpty($post->save(true));

            $folder = sys_get_temp_dir() . '/ghost-export-' . bin2hex(random_bytes(6));
            mkdir($folder);
            $previous = getcwd();

            try {
                // The command writes into the folder it is run from
                chdir($folder);
                // The constructor registers the command with idno.php, which is not running here
                $command = (new \ReflectionClass(Main::class))->newInstanceWithoutConstructor();
                $command->execute(new ArrayInput([]), new NullOutput());

                $exported = null;
                foreach (glob($folder . '/export-*.json') as $file) {
                    $data = json_decode(file_get_contents($file), true)['data'];
                    foreach ($data['posts'] as $candidate) {
                        if ($candidate['title'] === $post->title) {
                            $exported = $candidate;
                            $page = $data;
                        }
                    }
                }

                $this->assertNotNull($exported, 'The post is in none of the exported files');
                $this->assertContains('ghostlastpage', array_column($page['tags'], 'name'));
                $this->assertSame($this->user()->getHandle(), array_column($page['users'], 'slug', 'id')[$exported['author_id']]);
            } finally {
                chdir($previous);
                array_map('unlink', glob($folder . '/*'));
                rmdir($folder);
                $post->delete();
            }
        }
    }
}
