<?php

declare(strict_types=1);

namespace IdnoPlugins\Atmosphere\Service;

use IdnoPlugins\Atmosphere\ATProtoClient;
use IdnoPlugins\Atmosphere\Record\PostRecord;
use IdnoPlugins\Atmosphere\XrpcException;

/**
 * Puts a record under its key without undoing what the member did on their own PDS.
 */
final class RecordWriter
{
    /**
     * Create a record, or replace the version this site wrote last.
     *
     * An edit is written with a swap: the PDS refuses it (status 400 `InvalidSwap`, or 409) when the record under the key is no longer the version
     * this site wrote, which means the member changed it, or deleted it, on their PDS. A record that is gone is not put back (the member deleted it
     * there); one that was changed there is replaced by this site's version, because the post on this site is the original. Any other refusal is
     * passed on, and the caller notes it.
     *
     * @param string|null $known The CID of the version this site wrote last, when it wrote one
     *
     * @return string|null The CID of the record; null when the record this site wrote is no longer on the PDS, in which case nothing is written
     */
    public static function put(ATProtoClient $client, string $collection, string $rkey, array $record, ?string $known): ?string
    {
        if ($known === null) {
            $result = $client->putRecord($collection, $rkey, $record);
        } else {
            try {
                $result = $client->putRecord($collection, $rkey, $record, $known);
            } catch (XrpcException $e) {
                if ($e->getStatus() !== 409 && !($e->getStatus() === 400 && $e->getErrorName() === 'InvalidSwap')) {
                    throw $e;
                }
                if ($client->getRecord($collection, $rkey) === null) {
                    return null;
                }
                $result = $client->putRecord($collection, $rkey, $record);
            }
        }

        $cid = $result['cid'] ?? null;
        if (!is_string($cid) || preg_match(PostRecord::CID_PATTERN, $cid) !== 1) {
            throw new \Idno\Exceptions\TechnicalException('The PDS did not answer a write with the CID of the record');
        }

        return $cid;
    }
}
