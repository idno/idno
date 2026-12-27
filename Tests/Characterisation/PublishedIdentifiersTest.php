<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\PrivateSiteTestCase;

/**
 * What the site tells other servers and readers about a record: the identifier it published when the post was made, whatever address the site is
 * served at afterwards.
 */
final class PublishedIdentifiersTest extends PrivateSiteTestCase
{
    private const BOUNDARY = '----idno-moved-site-boundary';

    /** Has the web server name the site after each request's Host, and send requests to remote hosts to a stand-in address. */
    protected function siteEnvironment(): array
    {
        // the web server names the site after the request's Host, as Apache does by default
        return parent::siteEnvironment() + ['IDNO_TEST_REMOTE_STAND_IN' => '93.184.216.34:80', 'IDNO_TEST_SERVER_NAME_FROM_HOST' => '1'];
    }

    /** @return list<string> the folders of the upload directory */
    private function uploadFolders(): array
    {
        $folders = array_map('basename', glob($this->uploadDirectory() . '/*', GLOB_ONLYDIR) ?: []);
        sort($folders);

        return $folders;
    }

    /** Catches: a moved site publishing new ids for old posts, which breaks every federated reply and duplicates feed items. */
    public function testAPostKeepsItsPublishedIdWhenTheSiteIsServedAtANewAddress(): void
    {
        $this->addUser('ada');
        $stored = $this->runInSite(<<<'PHP'
        $post = new \IdnoPlugins\Status\Status();
        $post->body = 'A note that keeps its identity';
        $post->setOwner(\Idno\Entities\User::getByHandle('ada'));
        $post->setAccess('PUBLIC');
        $post->save(true);
        return ['id' => $post->getID(), 'path' => (string) parse_url($post->getURL(), PHP_URL_PATH)];
        PHP);
        // The reference is the saved record's own `uuid`, as the record store returns it (the `db()->getRecord()` row), not what an entity says its id is.
        $stored['uuid'] = $this->runInSite('$record = \Idno\Core\Idno::site()->db()->getRecord(' . $this->literal($stored['id']) . '); return $record["uuid"] ?? null;');
        $this->assertIsString($stored['uuid']);
        $this->assertNotSame('', $stored['uuid']);

        // The extra server serves the same database at an address that differs by port, not host: published ids are stored values, so that is enough.
        $moved = $this->startExtraServer([]);
        $this->assertNotSame($this->baseUrl(), $moved);
        $path = ltrim($stored['path'], '/');
        $client = new HttpSiteClient($moved);
        $activity = $client->request('GET', $path, ['Accept' => 'application/activity+json']);
        $this->assertSame(200, $activity->status, $activity->body);
        $this->assertSame($stored['uuid'], $activity->json()['id'], 'the ActivityPub id');

        $feed = $client->request('GET', 'feed.xml');
        $this->assertSame(200, $feed->status);
        $xml = simplexml_load_string($feed->body);
        $this->assertNotFalse($xml);
        $this->assertSame($stored['uuid'], (string) $xml->channel->item[0]->guid, 'the RSS guid');

        $shell = $client->request('GET', $path . '?_t=json');
        $this->assertSame(200, $shell->status);
        $this->assertSame($stored['uuid'], $shell->json()['object']['uuid'], 'the JSON uuid');
    }

    /** Catches: a moved site linking its own members' comments and its own files to the old address. */
    public function testAMovedSitesOwnCommentsAndAttachmentsPointAtTheCurrentAddress(): void
    {
        $this->addUser('ada');
        $this->addUser('bea');
        $made = $this->runInSite(<<<'PHP'
        $ada = \Idno\Entities\User::getByHandle('ada');
        $bea = \Idno\Entities\User::getByHandle('bea');
        $old = \Idno\Core\Idno::site()->config()->getURL();
        $tmp = tempnam(sys_get_temp_dir(), 'idno-moved-');
        file_put_contents($tmp, 'a file that goes with the note');
        $file = \Idno\Entities\File::createFromFile($tmp, 'note.txt', 'text/plain', true);
        unlink($tmp);
        $post = new \IdnoPlugins\Status\Status();
        $post->body = 'A note with a file and two comments';
        $post->setOwner($ada);
        $post->setAccess('PUBLIC');
        $post->attachFile($file);
        $post->save(true);
        // a comment Bea made on the post page
        $post->addAnnotation('reply', 'Bea', $bea->getURL(), $bea->getIcon(), 'Made after addresses stopped being stored', null, null, '', ['owner_id' => (string) $bea->getID()], false, true);
        // a comment and a file address stored the way earlier releases stored them: under the address the site had then
        $key = $post->getURL() . '/annotations/' . md5('earlier');
        $annotations = $post->annotations;
        $annotations['reply'][$key] = ['permalink' => $key, 'owner_name' => 'Cy', 'owner_url' => 'https://remote.example/cy', 'owner_image' => '', 'content' => 'Made before', 'time' => time() - 60, 'title' => '', 'made_here' => true];
        $post->annotations = $annotations;
        $attachments = $post->attachments;
        $attachments[0]['url'] = $old . 'file/' . $attachments[0]['_id'] . '/note.txt';
        $post->attachments = $attachments;
        $post->save(true);
        return ['path' => (string) parse_url($post->getURL(), PHP_URL_PATH), 'file' => (string) $attachments[0]['_id'], 'old' => $old];
        PHP);

        $moved = $this->startExtraServer([]);
        $this->assertNotSame($made['old'], $moved);
        $client = new HttpSiteClient($moved);
        $path = ltrim($made['path'], '/');

        $json = $client->request('GET', $path . '?_t=json');
        $this->assertSame(200, $json->status, $json->body);
        $object = $json->json()['object'];
        $this->assertSame($moved . 'file/' . $made['file'] . '/note.txt', $object['attachments'][0]['url'], 'the file is at the current address');
        $replies = array_values($object['annotations']['reply']);
        $this->assertCount(2, $replies);
        foreach ($replies as $reply) {
            $this->assertStringStartsWith($moved . $path . '/annotations/', $reply['permalink'], 'each comment is at the current address of the post');
        }
        $byContent = array_column($replies, null, 'content');
        $this->assertSame($moved . 'profile/bea', $byContent['Made after addresses stopped being stored']['owner_url'], 'its author is the member, at the current address');
        $this->assertSame('https://remote.example/cy', $byContent['Made before']['owner_url'], 'a commenter from another site is as they were');

        $html = $client->request('GET', $path);
        $this->assertSame(200, $html->status);
        $this->assertStringContainsString('href="' . $moved . 'profile/bea"', $html->body);
        $this->assertStringNotContainsString($made['old'] . 'profile/bea', $html->body);
    }

    /**
     * A member, a post with a file attached (stored in the folder of the site's address), the site's own record and a token for Micropub.
     *
     * @return array{file: string, address: string, token: string, old: string, site: string, cookie: string}
     *         The file's id, the post's address, the Micropub token, the site's old address, the site record's id and the member's session cookie.
     */
    private function siteWithAnUpload(): array
    {
        $cookie = $this->registerUser('ada');
        $made = $this->runInSite(<<<'PHP'
        $tmp = tempnam(sys_get_temp_dir(), 'idno-moved-');
        file_put_contents($tmp, 'a file that was uploaded before the move');
        $file = \Idno\Entities\File::createFromFile($tmp, 'before.txt', 'text/plain', true);
        unlink($tmp);
        $post = new \IdnoPlugins\Status\Status();
        $post->body = 'A note from before the move';
        $post->setOwner(\Idno\Entities\User::getByHandle('ada'));
        $post->setAccess('PUBLIC');
        $post->attachFile($file);
        $post->save(true);
        $record = new \Idno\Core\Site();
        $record->domain = \Idno\Core\Idno::site()->config()->host ?: '127.0.0.1';
        $record->save(true);
        $ada = \Idno\Entities\User::getByHandle('ada');
        $token = \Idno\Core\Idno::container()->get(\IdnoPlugins\IndiePub\Service\Tokens::class)->issue($ada, new \IdnoPlugins\IndiePub\Service\Grant((string) $ada->getUUID(), 'https://client.invalid/', 'https://client.invalid/cb', 'create delete'));
        $attachments = $post->attachments;
        return ['file' => (string) $attachments[0]['_id'], 'address' => $post->getURL(), 'token' => $token, 'old' => \Idno\Core\Idno::site()->config()->getURL(), 'site' => (string) $record->getID()];
        PHP);
        $made['cookie'] = $cookie;

        return $made;
    }

    /** the PNG the upload tests send */
    private function uploadAPhoto(SiteClient $client, string $cookie, array $headers = []): SiteResponse
    {
        $form = $client->request('GET', 'account/settings/', ['Cookie' => $cookie] + $headers);
        $this->assertSame(1, preg_match('/name="__bTk" value="([0-9a-f]{64})"/', $form->body, $m), 'the settings form carries the token');
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
        $body = '--' . self::BOUNDARY . "\r\nContent-Disposition: form-data; name=\"__bTk\"\r\n\r\n" . $m[1] . "\r\n"
            . '--' . self::BOUNDARY . "\r\nContent-Disposition: form-data; name=\"title\"\r\n\r\nA photo\r\n"
            . '--' . self::BOUNDARY . "\r\nContent-Disposition: form-data; name=\"photo\"; filename=\"tiny.png\"\r\nContent-Type: image/png\r\n\r\n" . $png . "\r\n--" . self::BOUNDARY . "--\r\n";

        return $client->request('POST', 'photo/edit', ['Cookie' => $cookie, 'Content-Type' => 'multipart/form-data; boundary=' . self::BOUNDARY] + $headers, $body);
    }

    /** the stored file_path_host, or null */
    private function storedFilesFolder(): ?string
    {
        $value = $this->siteConnection()->fetchOne('select value from idno_settings where name = ?', ['file_path_host']);

        return is_string($value) ? json_decode($value, true) : null;
    }

    /** Catches: a moved site losing its uploads (folder named after the old host) and its old links. */
    public function testAMovedSiteServesItsFilesAndOldLinks(): void
    {
        $made = $this->siteWithAnUpload();
        $this->assertSame(1, (int) $this->siteConnection()->fetchOne('select count(*) from idno_site'));
        $folders = $this->uploadFolders();
        $this->assertSame([(string) parse_url($made['old'], PHP_URL_HOST)], $folders, 'the files are in a folder named after the host the site had');

        // the site moves to another host name: its url changes, and the old address is named
        $moved = $this->startExtraServer(['IDNO_PREVIOUS_ADDRESSES' => $made['old']], [], 'localhost');
        $this->assertNotSame(parse_url($made['old'], PHP_URL_HOST), parse_url($moved, PHP_URL_HOST));
        $client = new HttpSiteClient($moved);

        $file = $client->request('GET', 'file/' . $made['file'] . '/before.txt');
        $this->assertSame(200, $file->status, 'an upload made before the move is still served');
        $this->assertSame('a file that was uploaded before the move', $file->body);

        $oldPath = ltrim((string) parse_url($made['address'], PHP_URL_PATH), '/');
        $this->assertSame(200, $client->request('GET', $oldPath)->status, 'the old permalink is a page of the moved site');

        $page = '<!doctype html><html><body><div class="h-entry"><a class="u-url" href="http://93.184.216.34/moved-reply">permalink</a>'
            . '<div class="p-author h-card"><a class="p-name u-url" href="https://remote.example/">Remote Author</a></div><a class="u-in-reply-to" href="' . $made['address'] . '">a post</a>'
            . '<div class="e-content p-name">A reply that names the old address</div></div></body></html>';
        $source = $client->request('PUT', '_test/remote/moved-reply', ['Content-Type' => 'text/html'], $page);
        $this->assertSame(204, $source->status);
        $mention = $client->request('POST', 'webmention/', [], ['source' => 'http://93.184.216.34/moved-reply', 'target' => $made['address']]);
        $this->assertSame(202, $mention->status, 'a webmention that names the old address is for the post: ' . $mention->body);

        $delete = $client->request('POST', 'micropub/endpoint', ['Authorization' => 'Bearer ' . $made['token'], 'Content-Type' => 'application/json'], json_encode(['action' => 'delete', 'url' => $made['address']]));
        $this->assertSame(204, $delete->status, 'a client that knows the post by its old address can delete it: ' . $delete->body);
        $this->assertSame(410, $client->request('GET', $oldPath)->status, 'the post is gone');

        // what the moved site publishes belongs to the site's one record
        $created = $client->request('POST', 'micropub/endpoint', ['Authorization' => 'Bearer ' . $made['token']], ['h' => 'entry', 'content' => 'A note after the move']);
        $this->assertSame(201, $created->status, $created->body);
        $siteIds = [];
        foreach ($this->siteConnection()->fetchFirstColumn('select data from idno_entities') as $data) {
            $record = json_decode((string) $data, true);
            if (($record['body'] ?? null) === 'A note after the move') {
                $siteIds[] = $record['siteid'] ?? null;
            }
        }
        $this->assertSame([$made['site']], $siteIds, 'the site record the site had before the move is the one it keeps using');

        $this->assertSame(1, (int) $this->siteConnection()->fetchOne('select count(*) from idno_site'), 'the moved site is still one site');

        // a photo uploaded through the moved site is kept with the old files and served beside them
        $upload = $this->uploadAPhoto($client, $made['cookie']);
        $this->assertSame(302, $upload->status, substr($upload->body, 0, 500) . $this->serverLog());
        $this->assertSame($folders, $this->uploadFolders(), 'nothing is stored under a folder named after the new host');
        $this->assertSame($folders[0], $this->storedFilesFolder(), 'the folder the site has is kept as its setting');
    }

    /** the id of the file of the newest photo post */
    private function newestPhotoFile(): string
    {
        $id = $this->runInSite('$photos = \\IdnoPlugins\\Photo\\Photo::get([], [], 1); return (string) $photos[0]->attachments[0]["_id"];');
        $this->assertIsString($id);

        return $id;
    }

    /** Catches: a photo uploaded after the move going to a folder of its own, so that the new photo or the old ones are missing from the site. */
    public function testAPhotoUploadedAfterTheMoveIsServedAlongsideTheOldOnes(): void
    {
        $made = $this->siteWithAnUpload();
        $client = new HttpSiteClient($this->startExtraServer(['IDNO_PREVIOUS_ADDRESSES' => $made['old']], [], 'localhost'));

        $this->assertSame(302, $this->uploadAPhoto($client, $made['cookie'])->status, $this->serverLog());
        $fresh = $this->newestPhotoFile();

        $this->assertSame(200, $client->request('GET', 'file/' . $made['file'] . '/before.txt')->status, 'the old file');
        $this->assertSame(200, $client->request('GET', 'file/' . $fresh . '/tiny.png')->status, 'the new file');
        $this->assertSame([(string) parse_url($made['old'], PHP_URL_HOST)], $this->uploadFolders());
    }

    /** Catches: a moved site that loses every older file the day a folder named after its new host appears (an upload on a server that lacked the old address, a worker). */
    public function testAMovedSiteKeepsItsFilesWhenAFolderForTheNewHostAppears(): void
    {
        $made = $this->siteWithAnUpload();
        $client = new HttpSiteClient($this->startExtraServer(['IDNO_PREVIOUS_ADDRESSES' => $made['old']], [], 'localhost'));
        $this->assertSame(200, $client->request('GET', 'file/' . $made['file'] . '/before.txt')->status);

        mkdir($this->uploadDirectory() . '/localhost/0/0/0/0', 0777, true);
        file_put_contents($this->uploadDirectory() . '/localhost/0/0/0/0/00000000000000000000000000000000.file', 'a stray file');

        $this->assertSame(200, $client->request('GET', 'file/' . $made['file'] . '/before.txt')->status, 'the site still serves the folder it settled on');
        $this->assertSame((string) parse_url($made['old'], PHP_URL_HOST), $this->storedFilesFolder());
    }

    /** Catches: a site whose web server named its files folder differently from its address (a proxy's upstream name, a port, capitals) losing its files. */
    public function testASiteWhoseWebServerNamedItsFilesFolderDifferentlyKeepsItsFiles(): void
    {
        $made = $this->siteWithAnUpload();
        $this->siteConnection()->executeStatement('delete from idno_settings where name = ?', ['file_path_host']);
        rename($this->uploadDirectory() . '/' . parse_url($made['old'], PHP_URL_HOST), $this->uploadDirectory() . '/proxy-upstream');

        $file = $this->site()->request('GET', 'file/' . $made['file'] . '/before.txt');
        $this->assertSame(200, $file->status, 'the one folder of files is the site\'s');
        $this->assertSame('proxy-upstream', $this->storedFilesFolder(), 'and the site keeps it as its setting');
    }

    /** Skips the test when it runs as root, because a folder that cannot be listed cannot be made as root. */
    private function skipWhenRoot(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('A folder that cannot be listed cannot be made as root.');
        }
    }

    /** Catches: a lookup that fails (a storage outage) taken for "no folder yet" on a site that has moved, so that the next upload creates a folder named after the new host and the site splits. */
    public function testAFailingFolderLookupDoesNotSwitchAMovedSiteToAnEmptyFolder(): void
    {
        $this->skipWhenRoot();
        $made = $this->siteWithAnUpload();
        $this->siteConnection()->executeStatement('delete from idno_settings where name = ?', ['file_path_host']);
        $moved = $this->startExtraServer(['IDNO_PREVIOUS_ADDRESSES' => $made['old']], [], 'localhost');
        $client = new HttpSiteClient($moved);
        $old = $this->uploadDirectory() . '/' . parse_url($made['old'], PHP_URL_HOST);

        chmod($old, 0300); // it can be written to but not listed
        try {
            $refused = $this->uploadAPhoto($client, $made['cookie']);
        } finally {
            chmod($old, 0755);
        }

        $this->assertNotSame(302, $refused->status, 'the upload was refused');
        $this->assertStringContainsString('could not be found because the upload directory or the site\'s records could not be read', (string) file_get_contents($this->extraServerLog($moved)), 'and the log says why and what to set');
        $this->assertSame([(string) parse_url($made['old'], PHP_URL_HOST)], $this->uploadFolders(), 'no folder is made for the new host');
        $this->assertNull($this->storedFilesFolder(), 'nothing was decided');
        $this->assertSame(200, $client->request('GET', 'file/' . $made['file'] . '/before.txt')->status, 'the next request settles it and serves the files');
    }

    /** Catches: a store that cannot list its upload root (it allows reading and writing objects only) making every upload of a site with no setting fail. */
    public function testASiteThatCannotListItsUploadRootStillUploadsAndServes(): void
    {
        $this->skipWhenRoot();
        $cookie = $this->registerUser('ada');
        $this->runInSite('$record = new \\Idno\\Core\\Site(); $record->domain = "127.0.0.1"; $record->save(true); return true;');
        $directory = $this->uploadDirectory();
        // the site has a photo, kept in a folder its address does not name, so finding it needs the listing
        $this->assertSame(302, $this->uploadAPhoto($this->site(), $cookie)->status);
        $this->siteConnection()->executeStatement('delete from idno_settings where name = ?', ['file_path_host']);
        rename($directory . '/127.0.0.1', $directory . '/proxy-upstream');

        chmod($directory, 0300); // objects can be read and written, the root cannot be listed
        try {
            $upload = $this->uploadAPhoto($this->site(), $cookie);
            $this->assertSame(302, $upload->status, substr($upload->body, 0, 300) . $this->serverLog());
            $this->assertNull($this->storedFilesFolder(), 'the failed lookup decided nothing');
            $kept = glob($directory . '/127.0.0.1/*/*/*/*/*.file') ?: [];
            $this->assertCount(1, $kept, 'the upload is in the folder of the site\'s address');
            $served = $this->site()->request('GET', 'file/' . basename($kept[0], '.file') . '/tiny.png');
        } finally {
            chmod($directory, 0755);
        }

        $this->assertSame(200, $served->status, 'the upload is served');
        $this->assertContains('127.0.0.1', $this->uploadFolders(), 'the upload went to the folder of the site\'s address');
    }

    /** Catches: a new site on an upload directory it shares with another site adopting that site's folder, then serving and writing into its files. */
    public function testANewSiteBesideAnotherSitesFolderKeepsToItsOwnFolder(): void
    {
        $cookie = $this->registerUser('ada');
        $this->runInSite('$record = new \\Idno\\Core\\Site(); $record->domain = "127.0.0.1"; $record->save(true); return true;');
        $other = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
        $folder = $this->uploadDirectory() . '/other.example/a/a/a/a';
        mkdir($folder, 0777, true);
        file_put_contents($folder . '/' . $other . '.file', 'the other site\'s file');
        file_put_contents($folder . '/' . $other . '.data', json_encode(['filename' => 'theirs.txt', 'mime_type' => 'text/plain']));

        $this->assertSame(404, $this->site()->request('GET', 'file/' . $other . '/theirs.txt')->status, 'another site\'s file is not served');
        $this->assertSame(302, $this->uploadAPhoto($this->site(), $cookie)->status, $this->serverLog());

        $this->assertSame(['127.0.0.1', 'other.example'], $this->uploadFolders());
        $this->assertSame('127.0.0.1', $this->storedFilesFolder(), 'the site keeps its own folder');
        $this->assertCount(1, glob($this->uploadDirectory() . '/other.example/*/*/*/*/*.file'), 'nothing is written into the other site\'s folder');
    }

    /** Catches: a site whose files folder is named differently and whose recent posts carry no files finding no proof, so that its first upload makes the address's folder and splits the site. */
    public function testASiteWhoseRecentPostsCarryNoFilesStillFindsItsDifferentlyNamedFolder(): void
    {
        $made = $this->siteWithAnUpload();
        $this->siteConnection()->executeStatement('delete from idno_settings where name = ?', ['file_path_host']);
        rename($this->uploadDirectory() . '/' . parse_url($made['old'], PHP_URL_HOST), $this->uploadDirectory() . '/proxy-upstream');
        $this->runInSite(<<<'PHP'
        $ada = \Idno\Entities\User::getByHandle('ada');
        for ($i = 0; $i < 120; $i++) {
            $post = new \IdnoPlugins\Status\Status();
            $post->body = 'A note without a file, number ' . $i;
            $post->setOwner($ada);
            $post->setAccess('PUBLIC');
            $post->created = time() + 100 + $i;
            $post->save(true);
        }
        return true;
        PHP);

        $this->assertSame(200, $this->site()->request('GET', 'file/' . $made['file'] . '/before.txt')->status, 'the folder that holds the older photo is the site\'s');
        $this->assertSame('proxy-upstream', $this->storedFilesFolder());
    }

    /** Catches: a site whose files are in several unknown folders writing its next upload into the address's folder, and making that the folder it keeps. */
    public function testASiteWhoseFilesAreInSeveralUnknownFoldersRefusesUploads(): void
    {
        $made = $this->siteWithAnUpload();
        $second = $this->runInSite(<<<'PHP'
        $tmp = tempnam(sys_get_temp_dir(), 'idno-moved-');
        file_put_contents($tmp, 'a second file');
        $file = \Idno\Entities\File::createFromFile($tmp, 'second.txt', 'text/plain', true);
        unlink($tmp);
        $post = new \IdnoPlugins\Status\Status();
        $post->body = 'A second note with a file';
        $post->setOwner(\Idno\Entities\User::getByHandle('ada'));
        $post->setAccess('PUBLIC');
        $post->attachFile($file);
        $post->save(true);
        return (string) $post->attachments[0]['_id'];
        PHP);
        $this->siteConnection()->executeStatement('delete from idno_settings where name = ?', ['file_path_host']);
        $directory = $this->uploadDirectory();
        $home = $directory . '/' . parse_url($made['old'], PHP_URL_HOST);
        mkdir($directory . '/b-upstream/' . implode('/', str_split(substr($second, 0, 4))), 0777, true);
        foreach (['file', 'data'] as $extension) {
            $path = implode('/', str_split(substr($second, 0, 4))) . '/' . $second . '.' . $extension;
            rename($home . '/' . $path, $directory . '/b-upstream/' . $path);
        }
        rename($home, $directory . '/a-upstream');

        $refused = $this->uploadAPhoto($this->site(), $made['cookie']);

        $this->assertNotSame(302, $refused->status, 'the upload is refused');
        $this->assertSame(['a-upstream', 'b-upstream'], $this->uploadFolders(), 'no folder is made');
        $this->assertNull($this->storedFilesFolder(), 'and nothing is decided');
    }

    /** Catches: a database with several site records (1.x made one per host a request named) using a different one from request to request. */
    public function testASiteWithSeveralSiteRecordsAlwaysUsesTheSameOne(): void
    {
        $this->addUser('ada');
        $oldest = $this->runInSite(<<<'PHP'
        $ids = [];
        foreach ([['first.example', 1000000000], ['second.example', 1000000100], ['third.example', 1000000200]] as [$domain, $created]) {
            $record = new \Idno\Core\Site();
            $record->domain = $domain;
            $record->created = $created;
            $record->save(true);
            $ids[] = (string) $record->getID();
        }
        return $ids[0];
        PHP);
        $this->assertSame($oldest, $this->runInSite('return (string) \\Idno\\Core\\Idno::site()->site_details()->getID();'), 'none is named after the site\'s host: the oldest is the site\'s');
        $this->assertSame(3, (int) $this->siteConnection()->fetchOne('select count(*) from idno_site'), 'and none is made');
    }

    /** Catches: a visitor's Host header choosing the site's files folder or giving the site a second record. */
    public function testAForgedHostHeaderNeitherMakesASiteRecordNorAFilesFolder(): void
    {
        $cookie = $this->registerUser('ada');
        $this->runInSite('$record = new \\Idno\\Core\\Site(); $record->domain = "127.0.0.1"; $record->save(true); return true;');
        $this->assertSame(1, (int) $this->siteConnection()->fetchOne('select count(*) from idno_site'));
        $this->assertSame([], $this->uploadFolders());

        $forged = ['Host' => 'forged.example'];
        $this->assertSame(200, $this->site()->request('GET', '', $forged)->status);
        $response = $this->uploadAPhoto($this->site(), $cookie, $forged);
        $this->assertSame(302, $response->status, substr($response->body, 0, 500) . $this->serverLog());

        $this->assertSame(1, (int) $this->siteConnection()->fetchOne('select count(*) from idno_site'), 'no second site record');
        $this->assertSame(['127.0.0.1'], $this->uploadFolders(), 'the photo went under the folder of the site\'s own address, not the forged one');
        $this->assertSame('127.0.0.1', $this->storedFilesFolder(), 'a new site\'s first upload settles its folder');
    }
}
