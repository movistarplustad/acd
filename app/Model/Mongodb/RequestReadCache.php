<?php

namespace Acd\Model\Mongodb;

/**
 * Raw Mongo documents reused only inside an explicitly opened HTTP request.
 *
 * No hydrated ContentDo/StructureDo is shared: callers may change those objects
 * while expanding references or applying profile/date/depth rules. Snapshots
 * are serialized by this process only and never accepted from external input.
 */
final class RequestReadCache
{
    private static $enabled = false;
    private static $documents = [];
    private static $bytes = 0;
    private static $maxEntries = 2048;
    private static $maxBytes = 8388608;

    public static function begin(bool $enabled = true, int $maxEntries = 2048, int $maxBytes = 8388608): void
    {
        self::end();
        self::$maxEntries = max(0, $maxEntries);
        self::$maxBytes = max(0, $maxBytes);
        self::$enabled = $enabled && self::$maxEntries > 0 && self::$maxBytes > 0;
    }

    public static function end(): void
    {
        self::$enabled = false;
        self::$documents = [];
        self::$bytes = 0;
    }

    /** Writes turn off reuse for the rest of the request, including failed writes. */
    public static function disable(): void
    {
        self::end();
    }

    public static function isEnabled(): bool
    {
        return self::$enabled;
    }

    public static function remember(string $connectionIdentity, string $collection, $id, array $options, callable $loader)
    {
        if (!self::$enabled) {
            return $loader();
        }

        // serialize preserves the distinction between string IDs and ObjectIds.
        $key = hash('sha256', serialize([$connectionIdentity, $collection, $id, $options]));
        if (isset(self::$documents[$key])) {
            return unserialize(self::$documents[$key]);
        }

        // Do not catch loader failures or remember a missing document. Another
        // read must still be able to observe recovery or an intervening insert.
        $document = $loader();
        if ($document === null || count(self::$documents) >= self::$maxEntries) {
            return $document;
        }

        try {
            $snapshot = serialize($document);
        } catch (\Throwable $error) {
            // An unsupported serialization must not break a successful query.
            return $document;
        }

        // This bounds serialized payload plus keys, not PHP allocator overhead;
        // the separate entry cap bounds the number of string/hash-table entries.
        $size = strlen($snapshot) + strlen($key);
        if ($size <= self::$maxBytes - self::$bytes) {
            self::$documents[$key] = $snapshot;
            self::$bytes += $size;
        }

        return $document;
    }
}
