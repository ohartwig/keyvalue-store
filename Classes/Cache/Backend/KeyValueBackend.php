<?php

declare(strict_types=1);

namespace Moselwal\KeyValueStore\Cache\Backend;

use Moselwal\KeyValueStore\Connection\ConnectionFactoryInterface;
use Moselwal\KeyValueStore\Connection\ConnectionReuse;
use Moselwal\KeyValueStore\Connection\KeyValueConnectionFactory;
use TYPO3\CMS\Core\Cache\Backend\RedisBackend;
use TYPO3\CMS\Core\Cache\Exception;
use TYPO3\CMS\Core\Utility\StringUtility;

/**
 * TYPO3 cache backend that replaces the default RedisBackend connection logic
 * with KeyValueConnectionFactory to support TLS/mTLS and Redis Sentinel.
 *
 * Configure via $GLOBALS['TYPO3_CONF_VARS']['SYS']['caching']['cacheConfigurations'][<name>]:
 *
 *   'backend' => \Moselwal\KeyValueStore\Cache\Backend\KeyValueBackend::class,
 *   'options'  => [
 *       // Standard RedisBackend options (hostname, port, database, password, …) work as usual.
 *       //
 *       // TLS options:
 *       'tls'              => true,
 *       'ca_file'          => '/run/tls/ca.crt',
 *       'cert_file'        => '/run/tls/client.crt',  // mTLS only
 *       'key_file'         => '/run/tls/client.key',  // mTLS only
 *       'peer_name'        => 'redis.internal',
 *       'verify_peer'      => true,
 *       'verify_peer_name' => true,
 *       'allow_self_signed'=> false,
 *       //
 *       // Sentinel options:
 *       'sentinel'         => true,
 *       'sentinel_host'    => 'sentinel',
 *       'sentinel_port'    => 26379,
 *       'sentinel_service' => 'mymaster',
 *       'sentinel_password'=> null,
 *       //
 *       // phpredis 6.x backoff (optional):
 *       'backoff' => [
 *           'algorithm' => \Redis::BACKOFF_ALGORITHM_DECORRELATED_JITTER,
 *           'base' => 500,
 *           'cap'  => 750,
 *       ],
 *   ],
 */
final class KeyValueBackend extends RedisBackend implements ConditionalReadBackendInterface, GenerationBackendInterface
{
    private ConnectionFactoryInterface $factory;

    /**
     * All raw options passed by CacheManager, stored for use in buildFactoryOptions().
     * This includes TLS/sentinel/backoff keys that have no setter in RedisBackend.
     *
     * @var array<string, mixed> the options as configured, before core filtered them
     */
    private array $rawOptions = [];

    /**
     * Options that RedisBackend (or AbstractBackend) has setters for.
     * Only these are forwarded to parent::__construct() to avoid the
     * "Invalid cache backend option" InvalidArgumentException.
     */
    private const PARENT_OPTION_KEYS = [
        'hostname', 'port', 'database', 'username', 'password',
        'compression', 'compressionLevel', 'connectionTimeout',
        'persistentConnection', 'defaultLifetime', 'keyPrefix',
    ];

    /**
     * Capability flag: this backend honours the `keyPrefix` option (core's
     * RedisBackend::setKeyPrefix()). Up to this version the option was
     * dropped silently with the other keys outside PARENT_OPTION_KEYS, so
     * several caches configured to share one database under different
     * prefixes shared it WITHOUT them -- colliding identifiers, and a flush()
     * of one (FLUSHDB without a prefix) emptied all. Configuration code that
     * shares a database checks this constant before it does.
     */
    public const SUPPORTS_KEY_PREFIX = true;

    /**
     * Atomic write + tag-diff. Replaces TYPO3 Core's 2-3 roundtrip
     * SETEX + SMEMBERS + MULTI/PIPELINE flow with a single EVAL.
     *
     * - KEYS[1] = data key (keyPrefix + 'identData:' + identifier)
     * - KEYS[2] = identifier→tags set (keyPrefix + 'identTags:' + identifier)
     * - ARGV[1] = TTL in seconds (always > 0; caller normalises lifetime=0
     *             to FAKED_UNLIMITED_LIFETIME before invoking)
     * - ARGV[2] = data payload (already compressed if applicable)
     * - ARGV[3] = entry identifier (bare, used as the value in tag→ident sets)
     * - ARGV[4] = tag-key prefix (keyPrefix + 'tagIdents:')
     * - ARGV[5..N] = new tag names
     */
    private const SET_TAG_DIFF_SCRIPT = <<<'LUA'
        redis.call('SETEX', KEYS[1], ARGV[1], ARGV[2])
        local existing = redis.call('SMEMBERS', KEYS[2])
        local newSet = {}
        for i = 5, #ARGV do newSet[ARGV[i]] = true end
        local existingSet = {}
        for _, tag in ipairs(existing) do
            existingSet[tag] = true
            if not newSet[tag] then
                redis.call('SREM', KEYS[2], tag)
                redis.call('SREM', ARGV[4] .. tag, ARGV[3])
            end
        end
        for tag, _ in pairs(newSet) do
            if not existingSet[tag] then
                redis.call('SADD', KEYS[2], tag)
                redis.call('SADD', ARGV[4] .. tag, ARGV[3])
            end
        end
        return 1
        LUA;

    /**
     * flushByTags() in one round trip and atomically, on the server.
     *
     * The released path took three round trips (SUNION of the tags, SUNION
     * of the entries' tag sets, then a pipeline) and pruned every other tag
     * set an entry belonged to with SDIFFSTORE, which is O(size of that set):
     * a flush of ten entries that also carry a tag of 20,000 members kept the
     * single-threaded server busy for 3.7 ms. And a set() landing between the
     * first and the last round trip survived the flush with its tag set
     * already gone, so a second flush of the same tag no longer found it.
     *
     * This script takes each flushed entry out of its other tag sets with
     * SREM (O(members removed)), unlinks the entries, their tag sets and the
     * flushed tags' sets, and does all of it without another client in
     * between. It refuses (returns -1, nothing changed) above ARGV[4]
     * entries: one script blocks the server for its whole run, so a very
     * large flush keeps the released, spread-out path.
     *
     * - KEYS[1..N] = the flushed tags' tag→identifier sets
     * - ARGV[1] = data key prefix     (keyPrefix + 'identData:')
     * - ARGV[2] = entry→tags prefix   (keyPrefix + 'identTags:')
     * - ARGV[3] = tag→entries prefix  (keyPrefix + 'tagIdents:')
     * - ARGV[4] = most entries to flush in the script
     * - ARGV[5..] = the flushed tag names
     *
     * Commands take at most 1000 arguments at a time (Lua's unpack() limit
     * is far above, the batching keeps each command's argument list bounded).
     */
    private const FLUSH_TAGS_SCRIPT = <<<'LUA'
        local dataPrefix, identTagsPrefix, tagPrefix = ARGV[1], ARGV[2], ARGV[3]
        local limit = tonumber(ARGV[4])
        local flushed = {}
        for i = 5, #ARGV do flushed[ARGV[i]] = true end
        local ids = redis.call('SUNION', unpack(KEYS))
        if #ids > limit then return -1 end
        local perTag = {}
        local del = {}
        for _, id in ipairs(ids) do
            local tags = redis.call('SMEMBERS', identTagsPrefix .. id)
            for _, tag in ipairs(tags) do
                if not flushed[tag] then
                    local list = perTag[tag]
                    if not list then list = {}; perTag[tag] = list end
                    list[#list + 1] = id
                end
            end
            del[#del + 1] = dataPrefix .. id
            del[#del + 1] = identTagsPrefix .. id
        end
        for tag, list in pairs(perTag) do
            for i = 1, #list, 1000 do
                redis.call('SREM', tagPrefix .. tag, unpack(list, i, math.min(i + 999, #list)))
            end
        end
        for i = 1, #del, 1000 do
            redis.call('UNLINK', unpack(del, i, math.min(i + 999, #del)))
        end
        redis.call('UNLINK', unpack(KEYS))
        return #ids
        LUA;

    /** Entries one flush script may take; above, the released path runs. */
    private const FLUSH_SCRIPT_MAX_ENTRIES = 1000;

    /** Tags one flush script may take (each is one KEYS argument). */
    private const FLUSH_SCRIPT_MAX_TAGS = 1000;

    /**
     * remove() in one round trip: whether the entry existed, its relations
     * taken out of its tag sets, data and entry→tags set unlinked. Core's
     * remove() is EXISTS + SMEMBERS + a pipeline, three round trips.
     *
     * Unlike core it also clears a leftover entry→tags set whose data key had
     * already expired; the return value is the same: whether the data key
     * existed.
     *
     * - KEYS[1] = data key, KEYS[2] = entry→tags set
     * - ARGV[1] = entry identifier, ARGV[2] = tag→entries prefix
     */
    private const REMOVE_SCRIPT = <<<'LUA'
        local existed = redis.call('EXISTS', KEYS[1])
        local tags = redis.call('SMEMBERS', KEYS[2])
        for _, tag in ipairs(tags) do redis.call('SREM', ARGV[2] .. tag, ARGV[1]) end
        redis.call('UNLINK', KEYS[1], KEYS[2])
        return existed
        LUA;

    /**
     * getUnlessUnchanged() in one round trip: 1 when the stored value has the
     * length and the closing bytes the reader's validator names, otherwise
     * the value itself, or 0 when there is none. One script, so the answer
     * describes one moment, and a changed entry costs no second round trip.
     *
     * Never returns nil: phpredis reports a script error as false, and that
     * must not read as "no entry".
     *
     * - KEYS[1] = data key
     * - ARGV[1] = stored length, ARGV[2] = the last bytes of the stored value
     */
    private const UNLESS_UNCHANGED_SCRIPT = <<<'LUA'
        local length = redis.call('STRLEN', KEYS[1])
        if length > 0 and length == tonumber(ARGV[1])
            and redis.call('GETRANGE', KEYS[1], -#ARGV[2], -1) == ARGV[2] then
            return 1
        end
        local value = redis.call('GET', KEYS[1])
        if value then return value end
        return 0
        LUA;

    /**
     * Closing bytes of the stored value a validator carries. TYPO3 14's
     * VariableFrontend ends every payload in the 96 hex digits of an
     * HMAC-SHA3-384 over everything before them, so for an uncompressed
     * cache these bytes are that HMAC.
     */
    private const VALIDATOR_TAIL_BYTES = 96;

    /**
     * The same for a cache with `compression`: the stored value is a zlib
     * stream, which ends in the deflate coding of the payload's end and the
     * Adler-32 of the whole payload. Deflate spends at most 16 bits on a
     * digit, so 200 bytes always reach back over the whole coded HMAC.
     */
    private const VALIDATOR_TAIL_BYTES_COMPRESSED = 200;

    /** Set once a conditional read failed as a script: this instance stops offering them. */
    private bool $conditionalReadFailed = false;

    /**
     * set() and a generation write as one step (see
     * {@see GenerationBackendInterface::setWithGeneration()}).
     *
     * The entry part is SET_TAG_DIFF_SCRIPT with the tags moved two
     * arguments back. The generation is written before the entry: should the
     * server abort the script half-way (out of memory at a later command),
     * a generation that moved without its entry only costs readers a
     * refill, whereas an entry that changed under an unchanged generation
     * would be served stale.
     *
     * - KEYS[1] = data key, KEYS[2] = entry→tags set
     * - KEYS[3] = generation key
     * - KEYS[4] = guard entry's data key (optional)
     * - ARGV[1] = TTL in seconds (> 0), ARGV[2] = payload
     * - ARGV[3] = entry identifier, ARGV[4] = tag→entries prefix
     * - ARGV[5] = new generation, ARGV[6] = in-flight marker prefix
     * - ARGV[7..N] = new tag names
     *
     * Returns {guard entry exists, generation written, stored generation}.
     */
    private const SET_WITH_GENERATION_SCRIPT = <<<'LUA'
        local current = redis.call('GET', KEYS[3])
        if KEYS[4] and redis.call('EXISTS', KEYS[4]) == 1 then
            return {1, 0, current}
        end
        local written = 0
        if not current or string.sub(current, 1, #ARGV[6]) ~= ARGV[6] then
            redis.call('SET', KEYS[3], ARGV[5])
            written = 1
            current = ARGV[5]
        end
        redis.call('SETEX', KEYS[1], ARGV[1], ARGV[2])
        local existing = redis.call('SMEMBERS', KEYS[2])
        local newSet = {}
        for i = 7, #ARGV do newSet[ARGV[i]] = true end
        local existingSet = {}
        for _, tag in ipairs(existing) do
            existingSet[tag] = true
            if not newSet[tag] then
                redis.call('SREM', KEYS[2], tag)
                redis.call('SREM', ARGV[4] .. tag, ARGV[3])
            end
        end
        for tag, _ in pairs(newSet) do
            if not existingSet[tag] then
                redis.call('SADD', KEYS[2], tag)
                redis.call('SADD', ARGV[4] .. tag, ARGV[3])
            end
        end
        return {0, written, current}
        LUA;

    /**
     * Reads a generation and, in the same round trip, whether the guard
     * entry exists.
     *
     * - KEYS[1] = generation key, KEYS[2] = guard entry's data key (optional)
     *
     * Returns {guard entry exists, 0, stored generation}.
     */
    private const GENERATION_READ_SCRIPT = <<<'LUA'
        local guard = 0
        if KEYS[2] then guard = redis.call('EXISTS', KEYS[2]) end
        return {guard, 0, redis.call('GET', KEYS[1])}
        LUA;

    /**
     * Writes a generation: unconditionally (ARGV[2] empty), or unless an
     * in-flight marker other than ARGV[2] is stored.
     *
     * - KEYS[1] = generation key, KEYS[2] = guard entry's data key (optional)
     * - ARGV[1] = new generation
     * - ARGV[2] = the caller's own in-flight marker, or ''
     * - ARGV[3] = in-flight marker prefix
     *
     * Returns {guard entry exists, generation written, stored generation}.
     */
    private const GENERATION_WRITE_SCRIPT = <<<'LUA'
        local guard = 0
        if KEYS[2] then guard = redis.call('EXISTS', KEYS[2]) end
        if ARGV[2] ~= '' then
            local current = redis.call('GET', KEYS[1])
            if current and current ~= ARGV[2] and string.sub(current, 1, #ARGV[3]) == ARGV[3] then
                return {guard, 0, current}
            end
        end
        redis.call('SET', KEYS[1], ARGV[1])
        return {guard, 1, ARGV[1]}
        LUA;

    /**
     * Key prefix of generation values: `<keyPrefix>generation:<name>`. Next
     * to core's `identData:`, `identTags:` and `tagIdents:`, and like them
     * under the key prefix, so that flush() takes it along.
     */
    private const GENERATION_PREFIX = 'generation:';

    /**
     * The generation write the next set() carries, while
     * setWithGeneration() runs its closure.
     *
     * @var array{key: string, guardKey: string|null, generation: string}|null
     */
    private ?array $pendingGeneration = null;

    private ?GenerationResult $pendingGenerationResult = null;

    /**
     * TYPO3 14 constructor: CacheManager passes the options array directly.
     * Earlier TYPO3 versions are no longer supported (composer.json: ^14.0).
     *
     * @param array<string, mixed> $options
     */
    public function __construct(array $options = [])
    {
        $this->rawOptions = $options;
        $filteredOptions = array_intersect_key($options, array_flip(self::PARENT_OPTION_KEYS));
        parent::__construct(self::coerceScalarOptions($filteredOptions));
        $this->factory = new KeyValueConnectionFactory();
    }

    /**
     * Brings numeric options to the type core's setters demand.
     *
     * These options arrive from site configuration, environment variables and
     * secret placeholders, where every value is a string — `port: '6380'` is
     * ordinary YAML, not a mistake. Core's setters are typed (`setPort(int)`),
     * so an unconverted string reaches them as a TypeError and the cache cannot
     * be constructed at all. Converting here, before handing the options up, is
     * the only place that can still do it.
     *
     * Only well-formed numerics are converted. Anything else is passed through
     * untouched so core still rejects it — silently turning "six thousand" into
     * 0 would be worse than the error.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private static function coerceScalarOptions(array $options): array
    {
        foreach (['port', 'database', 'compressionLevel', 'defaultLifetime'] as $key) {
            if (isset($options[$key]) && is_string($options[$key]) && 1 === preg_match('/^-?\d+$/', $options[$key])) {
                $options[$key] = (int) $options[$key];
            }
        }

        // Core keeps the connection timeout as whole seconds (setConnectionTimeout(int)),
        // so a fractional value has to be rounded before it goes up. The precise
        // value is not lost: the factory reads connectTimeout from the unfiltered
        // options, where 2.5 stays 2.5.
        if (isset($options['connectionTimeout']) && is_numeric($options['connectionTimeout'])) {
            $options['connectionTimeout'] = (int) round((float) $options['connectionTimeout']);
        }

        foreach (['compression', 'persistentConnection'] as $key) {
            if (isset($options[$key]) && is_string($options[$key])) {
                $bool = filter_var($options[$key], FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
                if (null !== $bool) {
                    $options[$key] = $bool;
                }
            }
        }

        return $options;
    }

    /**
     * Override RedisBackend::initializeObject() to use our factory instead of
     * the built-in phpredis connect() call.
     *
     * @throws Exception if the connection cannot be established
     */
    public function initializeObject(): void
    {
        try {
            $this->redis = $this->factory->create($this->buildFactoryOptions());
            // Make SCAN loops resilient: SCAN_RETRY tells phpredis to keep
            // hitting the server until either keys are returned or the
            // cursor is exhausted. Without this, an empty SCAN page returns
            // `false` and the caller has to spin its own retry loop.
            $this->redis->setOption(\Redis::OPT_SCAN, \Redis::SCAN_RETRY);
            $this->applySerializerOption();
            $this->connected = true;
        } catch (\RedisException|\InvalidArgumentException $e) {
            // Typed and uninitialised until create() returned.
            if (isset($this->redis)) {
                ConnectionReuse::forget($this->redis);
            }
            $this->connected = false;
            throw new Exception('KeyValueBackend could not connect to Redis: ' . $e->getMessage(), 1700100001, $e);
        }
    }

    /**
     * Configure `OPT_SERIALIZER` based on the `serializer` option.
     *
     * **Default is "no phpredis-side serialisation"** — TYPO3's
     * VariableFrontend already calls `serialize()` / `unserialize()`
     * before/after invoking the backend. Activating phpredis's
     * OPT_SERIALIZER on top would double-encode on write (Lua-EVAL
     * paths skip OPT_SERIALIZER for ARGV, but inherited get() honours
     * it) and double-decode on read, breaking the cache with
     * `unserialize(): Argument #1 ($data) must be of type string, array given`.
     *
     * Operators only need to set `serializer` when they want phpredis
     * to handle the serialisation layer itself (e.g. for igbinary's
     * compact binary format on caches with deeply nested arrays).
     *
     * **Switching the serializer is destructive** — existing payloads
     * stay in the previous format and will fail to deserialize on read.
     * The operator must `FLUSHDB` the affected cache databases when
     * changing this value. See README "Serializer" section.
     *
     * Supported values when set:
     *   - (default, unset) — `Redis::SERIALIZER_NONE`. TYPO3 owns
     *     serialisation. **BC-safe; identical to v4.2.0 wire behaviour.**
     *   - 'none' — alias for the default (explicit form).
     *   - 'php' — `Redis::SERIALIZER_PHP`. Lets phpredis do the
     *     serialisation. Only safe when the calling frontend does NOT
     *     also serialise (rare; advanced setups).
     *   - 'igbinary' — `Redis::SERIALIZER_IGBINARY` if ext-igbinary is
     *     loaded; otherwise emits a notice and falls back to NONE so
     *     the cache keeps working.
     *   - 'auto' — igbinary if loaded, otherwise NONE. **Not the default**
     *     because an image update that ships ext-igbinary would otherwise
     *     silently switch the on-disk format and break existing payloads.
     */
    private function applySerializerOption(): void
    {
        $requested = $this->rawOptions['serializer'] ?? null;
        if (null === $requested) {
            // No explicit option set → leave phpredis at SERIALIZER_NONE
            // (its default). TYPO3 handles encoding above us.
            return;
        }
        $serializer = match ((string) $requested) {
            'none' => \Redis::SERIALIZER_NONE,
            'php' => \Redis::SERIALIZER_PHP,
            'igbinary' => $this->resolveIgbinaryOrFallback((string) $requested),
            'auto' => extension_loaded('igbinary') && \defined('Redis::SERIALIZER_IGBINARY')
                ? \Redis::SERIALIZER_IGBINARY
                : \Redis::SERIALIZER_NONE,
            default => throw new \InvalidArgumentException(sprintf('Unknown serializer "%s"; expected one of php|igbinary|none|auto', $requested), 1700100002),
        };
        $this->redis->setOption(\Redis::OPT_SERIALIZER, $serializer);
    }

    private function resolveIgbinaryOrFallback(string $requested): int
    {
        if (extension_loaded('igbinary') && \defined('Redis::SERIALIZER_IGBINARY')) {
            return \Redis::SERIALIZER_IGBINARY;
        }
        // The caller explicitly asked for igbinary but the extension is
        // not loaded — fall back to SERIALIZER_NONE so TYPO3 keeps owning
        // the serialisation layer (same wire format as v4.2.0). Operators
        // should treat the missing extension as a deployment bug; we do
        // not throw because a single missing extension should not take
        // the site down.
        trigger_error(
            sprintf(
                'KeyValueBackend: serializer "%s" requested but ext-igbinary is not loaded — falling back to SERIALIZER_NONE',
                $requested,
            ),
            E_USER_NOTICE,
        );

        return \Redis::SERIALIZER_NONE;
    }

    /**
     * Atomic write + tag-diff via a single EVAL.
     *
     * TYPO3 Core's set() flow is SETEX + SMEMBERS + (sometimes) a tag-diff
     * MULTI/PIPELINE — two to three roundtrips depending on whether tag
     * membership changed. Our override collapses the whole operation
     * into a single EVAL so the data write, tag membership check, and
     * tag-set updates happen in one server-side step.
     *
     * Bench (Valkey/mTLS, phpredis 6.3): saves 60–160 µs per set() across
     * 1–20 tag counts, scaling with tag count (1 tag ≈ 1.2× faster,
     * 20 tags ≈ 1.7× faster).
     *
     * `lifetime=0` is normalised to `FAKED_UNLIMITED_LIFETIME` (one year)
     * **before** invoking Lua — bit-by-bit identical to TYPO3 Core's
     * behaviour (RedisBackend.php:254). The Lua script therefore always
     * receives a positive TTL and uses SETEX, never SET-without-TTL.
     *
     * @param array<array-key, mixed> $tags core declares a plain array here; narrowing it would
     *                                      break contravariance
     */
    public function set(string $entryIdentifier, string $data, array $tags = [], ?int $lifetime = null): void
    {
        $lifetime ??= $this->defaultLifetime;
        if ($lifetime < 0) {
            throw new \InvalidArgumentException('The specified lifetime "' . $lifetime . '" must be greater or equal than zero.', 1279487573);
        }
        if (!$this->connected) {
            return;
        }
        if ($this->compression) {
            $data = gzcompress($data, $this->compressionLevel);
        }
        $expiration = 0 === $lifetime ? self::FAKED_UNLIMITED_LIFETIME : $lifetime;
        if (null !== $this->pendingGeneration) {
            if (!\is_string($data)) {
                // Nothing was sent: neither entry nor generation.
                throw new Exception('KeyValueBackend could not compress the entry.', 1700100018);
            }
            $this->setCarryingGeneration($entryIdentifier, $data, $tags, $expiration);

            return;
        }

        // Build a fully-prefixed tag-key prefix so Lua can synthesise the
        // tag→identifier set keys (keyPrefix + 'tagIdents:' + tagname)
        // without re-implementing getTagIdentifier() in Lua.
        $tagKeyPrefix = $this->keyPrefix . self::TAG_IDENTIFIERS_PREFIX;

        $argv = array_merge(
            [$expiration, $data, $entryIdentifier, $tagKeyPrefix],
            $tags,
        );

        $this->redis->eval(
            self::SET_TAG_DIFF_SCRIPT,
            array_merge(
                [$this->getDataIdentifier($entryIdentifier), $this->getTagsIdentifier($entryIdentifier)],
                $argv,
            ),
            2,
        );
    }

    /**
     * Override TYPO3 Core's `flush()`:
     * - Replaces `KEYS prefix*` with a `SCAN` loop. `KEYS` blocks the
     *   Redis event loop server-side for every other client while it
     *   walks the keyspace — at millions of keys that is hundreds of ms
     *   of stop-the-world.
     * - Replaces `DEL` with `UNLINK`. UNLINK marks the keys as gone and
     *   reclaims memory in a background thread, so the caller's pipeline
     *   does not wait for value teardown.
     *
     * For the no-prefix case we keep `FLUSHDB` — single command, atomic,
     * already non-blocking-by-design.
     */
    public function flush(): void
    {
        if (!$this->connected) {
            return;
        }
        if ('' === $this->keyPrefix) {
            $this->redis->flushDB();

            return;
        }
        $this->unlinkByPattern($this->keyPrefix . '*');
    }

    /**
     * Override TYPO3 Core's `flushByTags()` so we issue **one** pipeline
     * for all tags instead of replaying the full flushByTag() flow N
     * times. We also UNLINK instead of DEL for non-blocking server-side
     * cleanup.
     */
    public function flushByTags(array $tags): void
    {
        if (!$this->connected || [] === $tags) {
            return;
        }
        $tagIdentifiers = array_map($this->getTagIdentifier(...), $tags);
        if (\count($tagIdentifiers) <= self::FLUSH_SCRIPT_MAX_TAGS) {
            $flushed = $this->redis->eval(
                self::FLUSH_TAGS_SCRIPT,
                array_merge(
                    $tagIdentifiers,
                    [
                        $this->keyPrefix . self::IDENTIFIER_DATA_PREFIX,
                        $this->keyPrefix . self::IDENTIFIER_TAGS_PREFIX,
                        $this->keyPrefix . self::TAG_IDENTIFIERS_PREFIX,
                        self::FLUSH_SCRIPT_MAX_ENTRIES,
                    ],
                    array_values($tags),
                ),
                \count($tagIdentifiers),
            );
            // An int >= 0 is done. -1 (too many entries for one script) and a
            // script error (false) leave everything as it was: take the
            // released path below.
            if (\is_int($flushed) && $flushed >= 0) {
                return;
            }
        }
        $identifierSets = $this->redis->sUnion(...$tagIdentifiers);
        if (!is_array($identifierSets) || [] === $identifierSets) {
            // No entries reference these tags — only the tag sets need
            // to disappear.
            $this->redis->unlink(...$tagIdentifiers);

            return;
        }
        $this->removeIdentifierEntriesAndRelationsBatched($identifierSets, $tags);
    }

    /**
     * One script instead of core's EXISTS + SMEMBERS + pipeline (see
     * REMOVE_SCRIPT). Returns whether the entry existed, as core does.
     */
    public function remove(string $entryIdentifier): bool
    {
        if (!$this->connected) {
            return false;
        }
        $existed = $this->redis->eval(
            self::REMOVE_SCRIPT,
            [
                $this->getDataIdentifier($entryIdentifier),
                $this->getTagsIdentifier($entryIdentifier),
                $entryIdentifier,
                $this->keyPrefix . self::TAG_IDENTIFIERS_PREFIX,
            ],
            2,
        );
        if (false === $existed) {
            // Script error: the core path, which needs no scripting.
            return parent::remove($entryIdentifier);
        }

        return 1 === $existed;
    }

    /**
     * Override TYPO3 Core's `flushByTag()` to route through the same
     * batched pipeline path as `flushByTags([$tag])`. Keeps a single
     * implementation, single optimisation surface.
     */
    public function flushByTag(string $tag): void
    {
        $this->flushByTags([$tag]);
    }

    /**
     * Override TYPO3 Core's `collectGarbage()`. Same root cause as
     * `flush()`: Core uses `KEYS` which blocks the server. SCAN-loop
     * instead, plus UNLINK for cleanup.
     *
     * The N×EXISTS probe per orphan candidate is left sequential — it is
     * a scheduler-side workload and pipelining the entire keyspace would
     * mean buffering one EXISTS-result per cache entry in PHP memory.
     */
    public function collectGarbage(): void
    {
        if (!$this->connected) {
            return;
        }
        $pattern = $this->getTagsIdentifier('*');
        $tagsPrefixLength = strlen($this->keyPrefix . self::IDENTIFIER_TAGS_PREFIX);
        foreach ($this->scanIterator($pattern) as $identifierToTagsKey) {
            // The key shape is `<keyPrefix>identTags:<identifier>`. Stripping
            // the known prefix is more robust than searching with strpos —
            // strpos can theoretically return false on a malformed entry
            // and would crash the GC loop.
            $identifier = substr($identifierToTagsKey, $tagsPrefixLength);
            if ($this->redis->exists($this->getDataIdentifier($identifier))) {
                continue;
            }
            $tagsToRemoveIdentifierFrom = $this->redis->sMembers($identifierToTagsKey);
            $queue = $this->redis->multi(\Redis::PIPELINE);
            $queue->unlink($identifierToTagsKey);
            foreach ($tagsToRemoveIdentifierFrom as $tag) {
                $queue->srem($this->getTagIdentifier($tag), $identifier);
            }
            $queue->exec();
        }
    }

    public function readGeneration(string $name, ?string $guardEntryIdentifier = null): GenerationResult
    {
        return $this->runGenerationScript(
            self::GENERATION_READ_SCRIPT,
            $this->generationKeys($name, $guardEntryIdentifier),
            [],
        );
    }

    public function writeGeneration(string $name, string $generation, ?string $guardEntryIdentifier = null): GenerationResult
    {
        if ('' === $generation) {
            throw new \InvalidArgumentException('A generation must not be empty.', 1700100010);
        }

        return $this->runGenerationScript(
            self::GENERATION_WRITE_SCRIPT,
            $this->generationKeys($name, $guardEntryIdentifier),
            [$generation, '', self::DIRTY_PREFIX],
        );
    }

    public function publishGeneration(string $name, string $generation, string $ownMarker, ?string $guardEntryIdentifier = null): GenerationResult
    {
        self::assertCleanGeneration($generation);
        if ('' === $ownMarker) {
            throw new \InvalidArgumentException('publishGeneration() needs the marker its caller wrote.', 1700100011);
        }

        return $this->runGenerationScript(
            self::GENERATION_WRITE_SCRIPT,
            $this->generationKeys($name, $guardEntryIdentifier),
            [$generation, $ownMarker, self::DIRTY_PREFIX],
        );
    }

    public function setWithGeneration(string $name, string $generation, \Closure $write, ?string $guardEntryIdentifier = null): GenerationResult
    {
        self::assertCleanGeneration($generation);
        $keys = $this->generationKeys($name, $guardEntryIdentifier);
        if (!$this->connected) {
            // set() would return without a word and the closure would look
            // like it never called it.
            throw new Exception('KeyValueBackend is not connected; generations need the server.', 1700100014);
        }
        if (null !== $this->pendingGeneration) {
            throw new \LogicException('setWithGeneration() cannot be nested.', 1700100012);
        }
        $this->pendingGeneration = ['key' => $keys[0], 'guardKey' => $keys[1] ?? null, 'generation' => $generation];
        $this->pendingGenerationResult = null;
        try {
            $write();
            $result = $this->pendingGenerationResult;
        } finally {
            // Also after an exception: the next set() is an ordinary one.
            $this->pendingGeneration = null;
            $this->pendingGenerationResult = null;
        }
        if (null === $result) {
            throw new \LogicException('The closure given to setWithGeneration() issued no set() on this backend.', 1700100013);
        }

        return $result;
    }

    /**
     * The set() issued inside setWithGeneration(): same arguments as the
     * plain script, plus the generation.
     *
     * @param array<array-key, mixed> $tags
     */
    private function setCarryingGeneration(string $entryIdentifier, string $data, array $tags, int $expiration): void
    {
        $pending = $this->pendingGeneration;
        // One set() per setWithGeneration(): a second one is an ordinary set.
        $this->pendingGeneration = null;
        if (null === $pending) {
            return;
        }
        $keys = [$this->getDataIdentifier($entryIdentifier), $this->getTagsIdentifier($entryIdentifier), $pending['key']];
        if (null !== $pending['guardKey']) {
            $keys[] = $pending['guardKey'];
        }
        $this->pendingGenerationResult = $this->runGenerationScript(
            self::SET_WITH_GENERATION_SCRIPT,
            $keys,
            array_merge(
                [$expiration, $data, $entryIdentifier, $this->keyPrefix . self::TAG_IDENTIFIERS_PREFIX, $pending['generation'], self::DIRTY_PREFIX],
                array_values($tags),
            ),
        );
    }

    /**
     * @param list<string> $keys
     * @param list<mixed>  $arguments
     *
     * @throws Exception when the backend is not connected or the server refused the script
     */
    private function runGenerationScript(string $script, array $keys, array $arguments): GenerationResult
    {
        if (!$this->connected) {
            throw new Exception('KeyValueBackend is not connected; generations need the server.', 1700100014);
        }
        $reply = $this->redis->eval($script, array_merge($keys, $arguments), \count($keys));
        if (!\is_array($reply) || 3 !== \count($reply)) {
            // No fallback: a writer that cannot move the generation must not
            // change entries, and a reader that cannot read it must not trust
            // its memory. Both follow from the exception.
            $error = $this->redis->getLastError();
            throw new Exception('KeyValueBackend generation script failed' . (\is_string($error) ? ': ' . $error : '.'), 1700100015);
        }

        return new GenerationResult(
            generation: \is_string($reply[2]) && '' !== $reply[2] ? $reply[2] : null,
            written: 1 === (int) $reply[1],
            guardEntryExists: 1 === (int) $reply[0],
        );
    }

    /**
     * @return list<string> the generation key and, when a guard entry is named, its data key
     */
    private function generationKeys(string $name, ?string $guardEntryIdentifier): array
    {
        if (1 !== preg_match('/^[a-zA-Z0-9_%\-&]{1,250}$/', $name)) {
            throw new \InvalidArgumentException('"' . $name . '" is not a valid generation name.', 1700100016);
        }
        $keys = [$this->keyPrefix . self::GENERATION_PREFIX . $name];
        if (null !== $guardEntryIdentifier) {
            $keys[] = $this->getDataIdentifier($guardEntryIdentifier);
        }

        return $keys;
    }

    private static function assertCleanGeneration(string $generation): void
    {
        if ('' === $generation || str_starts_with($generation, self::DIRTY_PREFIX)) {
            throw new \InvalidArgumentException('A published generation must be non-empty and must not be an in-flight marker.', 1700100017);
        }
    }

    /**
     * get() with a validator for the stored bytes (see
     * {@see ConditionalReadBackendInterface}): their length and their last
     * bytes, taken before decompression, so it names what the server holds.
     *
     * That pair identifies a payload only if the payload ends in a MAC over
     * everything before it, as TYPO3 14's VariableFrontend writes it: two
     * different payloads then differ in their closing bytes. A reader may
     * use the validator only for payloads whose MAC it has checked.
     *
     * No validator (and the plain get()) when phpredis serialises values
     * itself (`serializer` option), since the stored bytes are then not what
     * a script returns, and after a conditional read failed as a script.
     */
    public function getWithValidator(string $entryIdentifier): ConditionalRead
    {
        if (!$this->offersConditionalReads()) {
            return new ConditionalRead($this->get($entryIdentifier), null);
        }

        return $this->conditionalRead($this->redis->get($this->getDataIdentifier($entryIdentifier)));
    }

    /**
     * One script: unchanged (null), or the current entry. A validator this
     * backend did not issue, and a script error, end in a full read.
     */
    public function getUnlessUnchanged(string $entryIdentifier, string $validator): ?ConditionalRead
    {
        $separator = strpos($validator, ':');
        if (
            !$this->offersConditionalReads()
            || false === $separator
            || 1 !== preg_match('/^[1-9][0-9]*$/D', substr($validator, 0, $separator))
            || '' === substr($validator, $separator + 1)
        ) {
            return $this->getWithValidator($entryIdentifier);
        }
        $reply = $this->redis->eval(
            self::UNLESS_UNCHANGED_SCRIPT,
            [
                $this->getDataIdentifier($entryIdentifier),
                substr($validator, 0, $separator),
                substr($validator, $separator + 1),
            ],
            1,
        );
        if (1 === $reply) {
            return null;
        }
        if (0 === $reply) {
            return new ConditionalRead(false, null);
        }
        if (!\is_string($reply)) {
            // Script error (scripting forbidden for this user, for one): the
            // plain read, and no further attempts on this instance.
            $this->conditionalReadFailed = true;

            return $this->getWithValidator($entryIdentifier);
        }

        return $this->conditionalRead($reply);
    }

    private function offersConditionalReads(): bool
    {
        return $this->connected
            && !$this->conditionalReadFailed
            && \Redis::SERIALIZER_NONE === $this->redis->getOption(\Redis::OPT_SERIALIZER);
    }

    /**
     * The payload as core's get() returns it for these stored bytes, and
     * their validator.
     */
    private function conditionalRead(mixed $stored): ConditionalRead
    {
        if (!\is_string($stored) || '' === $stored) {
            return new ConditionalRead($stored, null);
        }
        $tailBytes = $this->compression ? self::VALIDATOR_TAIL_BYTES_COMPRESSED : self::VALIDATOR_TAIL_BYTES;
        $validator = \strlen($stored) . ':' . substr($stored, -$tailBytes);

        return new ConditionalRead($this->compression ? gzuncompress($stored) : $stored, $validator);
    }

    /**
     * SCAN+UNLINK helper used by flush(). UNLINK is called per SCAN page
     * (max 500 keys at a time) so the argument list is bounded.
     */
    private function unlinkByPattern(string $pattern): void
    {
        foreach ($this->scanChunks($pattern, 500) as $batch) {
            if ([] !== $batch) {
                $this->redis->unlink(...$batch);
            }
        }
    }

    /**
     * Pipeline-friendly cleanup for flushByTag/flushByTags. Matches the
     * shape of TYPO3 Core's `removeIdentifierEntriesAndRelations()` —
     * same Redis-set algebra (sUnion + sDiffStore + DEL) — but issues
     * `UNLINK` for the final cleanup so the server-side memory teardown
     * happens asynchronously.
     *
     * @param array<int, string> $identifiers cache-entry identifiers to flush
     * @param array<int, string> $tags        tags whose sets disappear entirely
     */
    private function removeIdentifierEntriesAndRelationsBatched(array $identifiers, array $tags): void
    {
        $uniqueTempKey = 'temp:' . StringUtility::getUniqueId();
        $prefixedKeysToDelete = [$uniqueTempKey];
        $prefixedIdentifierToTagsKeysToDelete = [];
        foreach ($identifiers as $identifier) {
            $prefixedKeysToDelete[] = $this->getDataIdentifier($identifier);
            $prefixedIdentifierToTagsKeysToDelete[] = $this->getTagsIdentifier($identifier);
        }
        foreach ($tags as $tag) {
            $prefixedKeysToDelete[] = $this->getTagIdentifier($tag);
        }
        $tagToIdentifiersSetsToRemoveIdentifiersFrom = $this->redis->sUnion(...$prefixedIdentifierToTagsKeysToDelete);
        $tagToIdentifiersSetsToRemoveIdentifiersFrom = array_diff(
            $tagToIdentifiersSetsToRemoveIdentifiersFrom,
            $tags,
        );

        $queue = $this->redis->multi(\Redis::PIPELINE);
        foreach ($identifiers as $identifier) {
            $queue->sAdd($uniqueTempKey, $identifier);
        }
        foreach ($tagToIdentifiersSetsToRemoveIdentifiersFrom as $tagToIdentifiersSet) {
            $queue->sDiffStore(
                $this->getTagIdentifier($tagToIdentifiersSet),
                $this->getTagIdentifier($tagToIdentifiersSet),
                $uniqueTempKey,
            );
        }
        // UNLINK accepts variadic keys; UNLINK is non-blocking server-side.
        $queue->unlink(...array_merge($prefixedKeysToDelete, $prefixedIdentifierToTagsKeysToDelete));
        $queue->exec();
    }

    /**
     * Yield each matching key one at a time via SCAN. Used by GC, which
     * processes keys individually.
     *
     * @return \Generator<int, string>
     */
    private function scanIterator(string $pattern, int $chunk = 100): \Generator
    {
        $cursor = null;
        do {
            $keys = $this->redis->scan($cursor, $pattern, $chunk);
            if (false === $keys) {
                continue;
            }
            foreach ($keys as $key) {
                yield $key;
            }
        } while (0 !== (int) $cursor);
    }

    /**
     * Yield matching keys as chunked arrays via SCAN. Used by flush
     * paths that benefit from batched UNLINK.
     *
     * @return \Generator<int, array<int, string>>
     */
    private function scanChunks(string $pattern, int $chunk = 500): \Generator
    {
        $cursor = null;
        do {
            $keys = $this->redis->scan($cursor, $pattern, $chunk);
            if (false === $keys || [] === $keys) {
                continue;
            }
            yield $keys;
        } while (0 !== (int) $cursor);
    }

    /**
     * Map RedisBackend's TYPO3-style properties plus rawOptions into the
     * KeyValueConnectionFactory option schema.
     *
     * Standard options (hostname, port, database, password, …) are read from
     * the RedisBackend properties set by parent::__construct() via setters.
     * TLS, Sentinel, backoff and any other extra keys come from $this->rawOptions
     * and are merged on top, overriding the defaults where needed.
     *
     * @return array<string, mixed>
     */
    private function buildFactoryOptions(): array
    {
        $opts = [
            'host' => $this->hostname,
            'port' => $this->port,
            // Read the configured value, not core's copy of it: core stores whole
            // seconds, so a deliberate 2.5 would arrive here as 3. The socket can
            // honour the fraction even though core's property cannot.
            'connectTimeout' => (float) ($this->rawOptions['connectTimeout']
                ?? $this->rawOptions['connectionTimeout']
                ?? $this->connectionTimeout),
            'readTimeout' => (float) ($this->rawOptions['readTimeout'] ?? $this->rawOptions['read_timeout'] ?? 0.0),
            'retryInterval' => (int) ($this->rawOptions['retryInterval'] ?? $this->rawOptions['retry_interval'] ?? 0),
            'database' => $this->database,
            // Persistent: use the database-specific ID so that different databases
            // get distinct persistent connections.
            'persistent' => $this->persistentConnection
                ? ('typo3-cache-' . (string) $this->database)
                : false,
            // Defer the TCP/TLS handshake to the first command. TYPO3 boots
            // every configured cache backend eagerly, but most requests only
            // touch a handful of them — paying 11× ping-roundtrips at
            // bootstrap (and the full TLS handshake on the first warm
            // request after a worker reload) is pure overhead. phpredis
            // applies AUTH/SELECT on first connect, so correctness is
            // unaffected; only the timing of the network IO moves.
            'lazy' => true,
        ];

        // An empty password means "none configured", not "authenticate with the
        // empty string". Core disagrees — setPassword('') stores '' rather than
        // null, so getAuthentication() hands back '' and core would send
        // AUTH ''. Against a server without requirepass that is refused, which
        // turns an unset environment variable into a dead cache connection
        // instead of a working one. The distinction matters here because the
        // options are assembled from site configuration, where an unresolved
        // placeholder arrives as exactly that empty string.
        $authentication = $this->getAuthentication();
        if (null !== $authentication && '' !== $authentication) {
            $opts['auth'] = $authentication;
        }

        // Merge all raw options (TLS, sentinel, backoff, and any extra keys).
        // rawOptions may also contain standard keys like hostname/port that were
        // already applied via parent setters — they are harmless extras for the
        // factory, except that they arrive as configuration strings and would
        // overwrite the typed values assembled above. Type the result, not the
        // inputs, so every path into this method ends up the same shape.
        $merged = array_replace($opts, $this->rawOptions);

        foreach (['port', 'database', 'retryInterval'] as $key) {
            if (isset($merged[$key]) && is_numeric($merged[$key])) {
                $merged[$key] = (int) $merged[$key];
            }
        }

        foreach (['connectTimeout', 'readTimeout'] as $key) {
            if (isset($merged[$key]) && is_numeric($merged[$key])) {
                $merged[$key] = (float) $merged[$key];
            }
        }

        return $merged;
    }
}
