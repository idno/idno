<?php

declare(strict_types=1);

namespace Tests\Support;

use Tests\Characterisation\SiteResponse;

/**
 * Posting a multipart form with files to a private site as a signed-in member, the way a browser does (the form token is the one
 * the settings page prints). Used by PrivateSiteTestCase subclasses.
 */
trait PostsFiles
{
    /**
     * Posts a multipart form with the fields and files to the path, with the form token of the settings page added, and returns the answer.
     *
     * @param string $cookie The session cookie of the signed-in member.
     * @param string $path The address to post to.
     * @param array<string, string> $fields The plain form fields, by name.
     * @param array<string, array{name: string, type: string, content: string, field?: string}> $files the key is the field name (`photo[]` for a list); `field` names it when two files share a field
     */
    protected function postFiles(string $cookie, string $path, array $fields, array $files): SiteResponse
    {
        $boundary = '----idno-files-boundary';
        $form = $this->site()->request('GET', 'account/settings/', ['Cookie' => $cookie]);
        $this->assertSame(200, $form->status, $this->serverLog());
        $this->assertSame(1, preg_match('/name="__bTk" value="([0-9a-f]{64})"/', $form->body, $m), 'the settings form carries the token');

        $body = '';
        foreach (['__bTk' => $m[1]] + $fields as $name => $value) {
            $body .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"" . $name . "\"\r\n\r\n" . $value . "\r\n";
        }
        foreach ($files as $name => $file) {
            $name = $file['field'] ?? $name;
            $body .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"" . $name . '"; filename="' . $file['name'] . "\"\r\nContent-Type: " . $file['type'] . "\r\n\r\n" . $file['content'] . "\r\n";
        }

        return $this->site()->request('POST', $path, ['Cookie' => $cookie, 'Content-Type' => 'multipart/form-data; boundary=' . $boundary], $body . '--' . $boundary . "--\r\n");
    }

    /**
     * The page a redirect leads to, as the signed-in member (where the message of a refused form is shown).
     */
    protected function followRedirect(string $cookie, SiteResponse $response): SiteResponse
    {
        return $this->site()->request('GET', (string) parse_url((string) $response->header('Location'), PHP_URL_PATH), ['Cookie' => $cookie]);
    }
}
