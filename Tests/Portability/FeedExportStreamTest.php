<?php

declare(strict_types=1);

namespace Tests\Portability;

use Tests\Support\PrivateSiteTestCase;

/**
 * The feed a member downloads from their account export page is sent from a stored copy a piece at a time, so a site with years of posts can export them:
 * a feed of about 20 MB arrives whole, with its length in `Content-Length`, from a web server whose memory limit (32M) is smaller than the feed and whose PHP
 * buffers all output (`output_buffering` on, which would hold every byte of a document that was echoed).
 */
final class FeedExportStreamTest extends PrivateSiteTestCase
{
    private const POSTS = 300;

    private const BODY_BYTES = 100000;

    public function testAnAccountsFeedIsStreamedUnderASmallMemoryLimit(): void
    {
        $cookie = $this->registerUser('writer');
        $code = <<<'PHP'
        $owner = \Idno\Entities\User::getByHandle('writer');
        for ($i = 0; $i < %POSTS%; $i++) {
            $entry = new \IdnoPlugins\Text\Entry();
            $entry->title = 'A long post ' . $i;
            $entry->body = '<p>' . str_repeat('word ', %BYTES% / 5) . '</p>';
            $entry->setOwner($owner);
            $entry->setAccess('PUBLIC');
            $entry->setPublishStatus('published');
            if (!$entry->save(true)) {
                throw new \RuntimeException('post not saved');
            }
        }
        return true;
        PHP;
        $made = $this->runInSite(str_replace(['%POSTS%', '%BYTES%'], [(string) self::POSTS, (string) self::BODY_BYTES], $code));
        $this->assertTrue($made, $this->serverLog());
        $server = $this->startExtraServer([], ['memory_limit' => '32M', 'output_buffering' => 'On']);

        $page = $this->site()->request('GET', 'account/export/', ['Cookie' => $cookie]);
        $this->assertSame(200, $page->status);
        $fields = $this->formToken($page->body, 'account/export/rss');

        $received = [];
        $length = 0;
        $curl = curl_init($server . 'account/export/rss/');
        curl_setopt_array($curl, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($fields), CURLOPT_TIMEOUT => 180,
            CURLOPT_HTTPHEADER => ['Cookie: ' . $cookie],
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$received): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $received[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$length): int {
                $length += strlen($chunk);

                return strlen($chunk);
            },
        ]);
        $this->assertTrue(curl_exec($curl) !== false, 'the request was answered: ' . curl_error($curl) . $this->serverLog());
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);

        $this->assertSame(200, $status);
        // about 29 MiB of posts: far more than the 32M server could hold in memory beside its entities if it built the feed whole, and above 25 MiB with a few MB to spare
        $this->assertGreaterThan(25 * 1048576, $length, 'every post is in the feed');
        $this->assertSame((string) $length, $received['content-length'] ?? null, 'the length is the length of the body that arrived');
    }
}
