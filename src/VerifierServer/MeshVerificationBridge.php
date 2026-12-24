<?php declare(strict_types=1);

namespace VerifierServer;

use Closure;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use VerifierServer\Endpoints\VerifiedEndpoint;

/**
 * Opt-in loopback RM01 bridge exposing read-only, redacted verification lookup
 * and deterministic snapshot export with injectable callbacks.
 *
 * Wire framing matches rigmesh-protocol RM01:
 *   4 bytes: ASCII magic "RM01"
 *   4 bytes: big-endian uint32 header JSON length
 *   4 bytes: big-endian uint32 raw payload length
 *   N bytes: UTF-8 JSON header
 *   M bytes: raw binary payload
 *
 * Written for PHP 8.2+ compatibility to preserve the existing Verifier-server CI matrix.
 */
final class MeshVerificationBridge
{
    public const MAGIC = 'RM01';
    public const PREFIX_BYTES = 12;
    public const LOOPBACK_HOST = '127.0.0.1';
    public const DEFAULT_MAX_HEADER_BYTES = 262144; // 256 KiB
    public const DEFAULT_MAX_PAYLOAD_BYTES = 16777216; // 16 MiB
    public const SNAPSHOT_SCHEMA = 'verifier.snapshot.v1';

    private const RESERVED_WIN_NAME_PATTERN = '/^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\..*)?$/i';
    private const SENSITIVE_SEGMENT_PATTERN = '/^(?:\.git|\.env(?:\..+)?|id_rsa|id_ed25519|.*\.(?:pem|key|p12|jks|keystore))$/i';
    private const TIMESTAMP_PATTERN = '/^[0-9T: Z.+-]{1,64}$/D';

    /** @var Closure(?string, ?string): (?array) */
    private Closure $lookupCallback;

    /** @var Closure(): array */
    private Closure $snapshotCallback;

    private string $authToken;
    private ?string $snapshotJailDir;
    private int $maxHeaderBytes;
    private int $maxPayloadBytes;

    /**
     * @param callable(?string, ?string): (?array) $lookupCallback   Receives ($normalizedCkey, $discordId), returns record array or null.
     * @param callable(): array                    $snapshotCallback Returns list of verification record arrays.
     */
    public function __construct(
        string $authToken,
        callable $lookupCallback,
        callable $snapshotCallback,
        ?string $snapshotJailDir = null,
        int $maxHeaderBytes = self::DEFAULT_MAX_HEADER_BYTES,
        int $maxPayloadBytes = self::DEFAULT_MAX_PAYLOAD_BYTES
    ) {
        if ($maxHeaderBytes <= 0 || $maxPayloadBytes < 0) {
            throw new InvalidArgumentException('Invalid RM01 frame size limits.');
        }

        $this->authToken = $authToken;
        $this->lookupCallback = Closure::fromCallable($lookupCallback);
        $this->snapshotCallback = Closure::fromCallable($snapshotCallback);
        $this->snapshotJailDir = $snapshotJailDir;
        $this->maxHeaderBytes = $maxHeaderBytes;
        $this->maxPayloadBytes = $maxPayloadBytes;
    }

    /**
     * Build a read-only bridge backed by an existing PersistentState instance.
     */
    public static function fromState(
        PersistentState $state,
        ?string $authToken = null,
        ?string $snapshotJailDir = null
    ): self {
        $isSs14 = $state instanceof SS14PersistentState;
        $token = $authToken ?? $state->getToken();

        $lookup = static function (?string $ckey, ?string $discordId) use ($state, $isSs14): ?array {
            $records = $state->getVerifyList();
            foreach ($records as $record) {
                if (!is_array($record)) {
                    continue;
                }
                if ($discordId !== null && isset($record['discord']) && is_string($record['discord']) && hash_equals($discordId, $record['discord'])) {
                    return $record;
                }
                if ($ckey !== null) {
                    $accountField = $isSs14 ? 'ss14' : 'ss13';
                    $candidate = isset($record[$accountField]) && is_string($record[$accountField])
                        ? VerifiedEndpoint::normalizeCkey($record[$accountField])
                        : null;
                    if ($candidate !== null && hash_equals($ckey, $candidate)) {
                        return $record;
                    }
                }
            }
            return null;
        };

        $snapshot = static function () use ($state): array {
            return $state->getVerifyList();
        };

        return new self($token, $lookup, $snapshot, $snapshotJailDir);
    }

    /**
     * Encode a single RM01 frame.
     *
     * @param array<string, mixed> $header
     */
    public function encodeFrame(array $header, string $payload = ''): string
    {
        try {
            $headerJson = json_encode($header, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('RM01 frame header is not JSON-encodable.', 0, $e);
        }

        $headerLen = strlen($headerJson);
        $payloadLen = strlen($payload);

        if ($headerLen > $this->maxHeaderBytes) {
            throw new InvalidArgumentException("RM01 header exceeds max size ({$headerLen} > {$this->maxHeaderBytes}).");
        }
        if ($payloadLen > $this->maxPayloadBytes) {
            throw new InvalidArgumentException("RM01 payload exceeds max size ({$payloadLen} > {$this->maxPayloadBytes}).");
        }

        return self::MAGIC . pack('NN', $headerLen, $payloadLen) . $headerJson . $payload;
    }

    /**
     * Extract all complete RM01 frames from a streaming byte buffer, keeping any trailing partial bytes.
     *
     * @return list<array{header: array<string, mixed>, payload: string}>
     */
    public function drainFrames(string &$buffer): array
    {
        $frames = [];
        $offset = 0;
        $total = strlen($buffer);

        while ($total - $offset >= self::PREFIX_BYTES) {
            if (substr($buffer, $offset, 4) !== self::MAGIC) {
                throw new RuntimeException('Invalid RM01 frame magic.');
            }

            /** @var array{1: int, 2: int}|false $lengths */
            $lengths = unpack('N2', substr($buffer, $offset + 4, 8));
            if ($lengths === false) {
                throw new RuntimeException('Failed to unpack RM01 frame lengths.');
            }

            $headerLen = $lengths[1];
            $payloadLen = $lengths[2];

            if ($headerLen <= 0 || $headerLen > $this->maxHeaderBytes) {
                throw new RuntimeException("RM01 frame header length out of bounds: {$headerLen}.");
            }
            if ($payloadLen < 0 || $payloadLen > $this->maxPayloadBytes) {
                throw new RuntimeException("RM01 frame payload length out of bounds: {$payloadLen}.");
            }

            $frameSize = self::PREFIX_BYTES + $headerLen + $payloadLen;
            if ($total - $offset < $frameSize) {
                break;
            }

            $headerRaw = substr($buffer, $offset + self::PREFIX_BYTES, $headerLen);
            $payload = substr($buffer, $offset + self::PREFIX_BYTES + $headerLen, $payloadLen);

            $decoded = $this->decodeHeaderJson($headerRaw);
            $frames[] = ['header' => $decoded, 'payload' => $payload];
            $offset += $frameSize;
        }

        if ($offset > 0) {
            $buffer = substr($buffer, $offset);
        }

        return $frames;
    }

    /**
     * Decode exactly one complete RM01 frame.
     *
     * @return array{header: array<string, mixed>, payload: string}
     */
    public function decodeFrame(string $bytes): array
    {
        $buffer = $bytes;
        $frames = $this->drainFrames($buffer);
        if (count($frames) !== 1 || $buffer !== '') {
            throw new RuntimeException('Expected exactly one complete RM01 frame.');
        }

        return $frames[0];
    }

    /**
     * Handle a decoded RM01 request frame and return the response frame array.
     *
     * @param array<string, mixed> $header
     * @return array{header: array<string, mixed>, payload: string}
     */
    public function handleFrame(array $header, string $payload = ''): array
    {
        $requestId = isset($header['id']) && is_string($header['id']) && strlen($header['id']) <= 128 && preg_match('/^[\x21-\x7E]+$/D', $header['id']) === 1
            ? $header['id']
            : null;
        $op = isset($header['op']) && is_string($header['op']) ? $header['op'] : '';

        $providedToken = isset($header['token']) && is_string($header['token']) ? $header['token'] : null;
        if (!$this->verifyAuthToken($providedToken)) {
            return $this->errorResponse($op, 401, 'unauthorized', $requestId);
        }

        if ($payload !== '') {
            // Read-only bridge operations carry parameters in the bounded header only.
            return $this->errorResponse($op, 400, 'unexpected_payload', $requestId);
        }

        switch ($op) {
            case 'verifier.lookup':
                return $this->handleLookup($header, $requestId);
            case 'verifier.snapshot':
                return $this->handleSnapshot($header, $requestId);
            default:
                return $this->errorResponse($op, 400, 'unsupported_operation', $requestId);
        }
    }

    /**
     * Validate a raw RM01 request frame bytes buffer and return encoded RM01 response bytes.
     */
    public function handleRawFrame(string $rawFrame): string
    {
        $decoded = $this->decodeFrame($rawFrame);
        $response = $this->handleFrame($decoded['header'], $decoded['payload']);
        return $this->encodeFrame($response['header'], $response['payload']);
    }

    /**
     * Bind a loopback-only (127.0.0.1) TCP listener for RM01 requests.
     *
     * @return resource
     */
    public function createLoopbackServer(string $host = self::LOOPBACK_HOST, int $port = 0)
    {
        if ($host !== self::LOOPBACK_HOST) {
            throw new InvalidArgumentException('MeshVerificationBridge may only bind to loopback 127.0.0.1.');
        }
        if ($port < 0 || $port > 65535) {
            throw new InvalidArgumentException('Invalid TCP port.');
        }

        $server = @stream_socket_server("tcp://{$host}:{$port}", $errno, $errstr);
        if (!is_resource($server)) {
            throw new RuntimeException("Failed to bind loopback RM01 server: {$errstr} ({$errno}).");
        }

        return $server;
    }

    /**
     * Accept and serve one RM01 request on a bound loopback server socket.
     *
     * @param resource $serverSocket
     */
    public function acceptAndHandleOnce($serverSocket, float $timeoutSeconds = 5.0): bool
    {
        $client = @stream_socket_accept($serverSocket, $timeoutSeconds);
        if (!is_resource($client)) {
            return false;
        }

        try {
            stream_set_timeout($client, max(1, (int) ceil($timeoutSeconds)));
            $request = $this->readFrame($client);
            $response = $this->handleFrame($request['header'], $request['payload']);
            $this->writeFrame($client, $response['header'], $response['payload']);
            return true;
        } finally {
            fclose($client);
        }
    }

    /**
     * Send one RM01 request over a loopback TCP connection and return the decoded response frame.
     *
     * @param array<string, mixed> $header
     * @return array{header: array<string, mixed>, payload: string}
     */
    public function sendLoopbackRequest(
        string $host,
        int $port,
        array $header,
        string $payload = '',
        float $timeoutSeconds = 5.0
    ): array {
        if ($host !== self::LOOPBACK_HOST) {
            throw new InvalidArgumentException('MeshVerificationBridge client may only connect to loopback 127.0.0.1.');
        }
        if ($port <= 0 || $port > 65535) {
            throw new InvalidArgumentException('Invalid TCP port.');
        }

        $client = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, $timeoutSeconds);
        if (!is_resource($client)) {
            throw new RuntimeException("Failed to connect to loopback RM01 server: {$errstr} ({$errno}).");
        }

        try {
            stream_set_timeout($client, max(1, (int) ceil($timeoutSeconds)));
            $this->writeFrame($client, $header, $payload);
            return $this->readFrame($client);
        } finally {
            fclose($client);
        }
    }

    /**
     * Read one complete RM01 frame from a stream resource.
     *
     * @param resource $stream
     * @return array{header: array<string, mixed>, payload: string}
     */
    public function readFrame($stream): array
    {
        $prefix = $this->readExact($stream, self::PREFIX_BYTES);
        if (substr($prefix, 0, 4) !== self::MAGIC) {
            throw new RuntimeException('Invalid RM01 frame magic.');
        }

        /** @var array{1: int, 2: int}|false $lengths */
        $lengths = unpack('N2', substr($prefix, 4, 8));
        if ($lengths === false) {
            throw new RuntimeException('Failed to unpack RM01 frame lengths.');
        }

        $headerLen = $lengths[1];
        $payloadLen = $lengths[2];

        if ($headerLen <= 0 || $headerLen > $this->maxHeaderBytes) {
            throw new RuntimeException("RM01 frame header length out of bounds: {$headerLen}.");
        }
        if ($payloadLen < 0 || $payloadLen > $this->maxPayloadBytes) {
            throw new RuntimeException("RM01 frame payload length out of bounds: {$payloadLen}.");
        }

        $headerRaw = $this->readExact($stream, $headerLen);
        $payload = $payloadLen > 0 ? $this->readExact($stream, $payloadLen) : '';

        return [
            'header' => $this->decodeHeaderJson($headerRaw),
            'payload' => $payload,
        ];
    }

    /**
     * Write one complete RM01 frame to a stream resource.
     *
     * @param resource             $stream
     * @param array<string, mixed> $header
     */
    public function writeFrame($stream, array $header, string $payload = ''): void
    {
        $bytes = $this->encodeFrame($header, $payload);
        $total = strlen($bytes);
        $written = 0;

        while ($written < $total) {
            $chunk = fwrite($stream, substr($bytes, $written));
            if ($chunk === false || $chunk === 0) {
                throw new RuntimeException('Failed to write RM01 frame to stream.');
            }
            $written += $chunk;
        }
        fflush($stream);
    }

    /**
     * Resolve a relative virtual export path strictly inside $jailDir,
     * rejecting traversal, absolute/UNC/drive paths, sensitive names, Windows reserved names,
     * and any symlink (existing or dangling) inside $jailDir.
     */
    public static function resolveSafeExportPath(string $jailDir, string $relativePath): string
    {
        $canonicalRoot = realpath($jailDir);
        if ($canonicalRoot === false || !is_dir($canonicalRoot)) {
            throw new RuntimeException('Snapshot jail directory is unavailable.');
        }

        $normalized = self::normalizeRelativeExportPath($relativePath);
        $current = $canonicalRoot;
        $segments = explode('/', $normalized);
        $count = count($segments);

        foreach ($segments as $idx => $segment) {
            $next = $current . DIRECTORY_SEPARATOR . $segment;
            $isLast = $idx === $count - 1;

            if (is_link($next)) {
                throw new RuntimeException('Symlink traversal inside snapshot directory is denied.');
            }

            if (file_exists($next)) {
                $realNext = realpath($next);
                if ($realNext === false || !self::isWithinPrefix($realNext, $canonicalRoot)) {
                    throw new RuntimeException('Resolved snapshot path escapes jail directory.');
                }
                if ($isLast && is_dir($realNext)) {
                    throw new InvalidArgumentException('Snapshot export path must refer to a file, not a directory.');
                }
                if (!$isLast && !is_dir($realNext)) {
                    throw new RuntimeException('Snapshot parent path component is not a directory.');
                }
                $current = $realNext;
            } else {
                $current = $next;
            }
        }

        if (!self::isWithinPrefix($current, $canonicalRoot)) {
            throw new RuntimeException('Target snapshot path escapes jail directory.');
        }

        return $current;
    }

    /**
     * Strictly normalize a relative virtual export path to forward-slash segments.
     */
    public static function normalizeRelativeExportPath(string $relativePath): string
    {
        if ($relativePath === '') {
            throw new InvalidArgumentException('Snapshot export path must not be empty.');
        }
        if (str_contains($relativePath, "\0") || preg_match('/[\x01-\x1F\x7F]/', $relativePath) === 1) {
            throw new InvalidArgumentException('Snapshot export path contains disallowed control characters.');
        }
        if (str_starts_with($relativePath, '/') || str_starts_with($relativePath, '\\')) {
            throw new InvalidArgumentException('Absolute and UNC snapshot export paths are not allowed.');
        }
        if (preg_match('/^[A-Za-z]:/', $relativePath) === 1) {
            throw new InvalidArgumentException('Drive-qualified snapshot export paths are not allowed.');
        }

        $replaced = str_replace('\\', '/', $relativePath);
        if (str_ends_with($replaced, '/')) {
            throw new InvalidArgumentException('Snapshot export path must refer to a file, not a directory.');
        }

        $segments = explode('/', $replaced);
        $clean = [];
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new InvalidArgumentException('Snapshot export path contains disallowed relative segment.');
            }
            if (str_contains($segment, ':')) {
                throw new InvalidArgumentException('Snapshot export path contains disallowed colon/ADS delimiter.');
            }
            if (str_ends_with($segment, '.') || str_ends_with($segment, ' ')) {
                throw new InvalidArgumentException('Snapshot export path segment must not end with a dot or space.');
            }
            if (preg_match(self::RESERVED_WIN_NAME_PATTERN, $segment) === 1) {
                throw new InvalidArgumentException('Snapshot export path uses a reserved Windows device name.');
            }
            if (preg_match(self::SENSITIVE_SEGMENT_PATTERN, $segment) === 1) {
                throw new InvalidArgumentException('Snapshot export path targets a sensitive file or directory.');
            }
            $clean[] = $segment;
        }

        return implode('/', $clean);
    }

    /**
     * Strip all non-allowlisted fields so tokens, cookies, OAuth secrets, session IDs,
     * emails, and IP addresses can never leave the verifier boundary.
     *
     * @param array<mixed, mixed> $record
     * @return array<string, mixed>
     */
    public static function sanitizeRecord(array $record): array
    {
        $platform = 'ss13';
        if (isset($record['platform']) && ($record['platform'] === 'ss13' || $record['platform'] === 'ss14')) {
            $platform = $record['platform'];
        } elseif (isset($record['ss14']) && !isset($record['ss13'])) {
            $platform = 'ss14';
        }

        $ckey = null;
        $rawCkey = $record['ckey'] ?? $record['ss13'] ?? null;
        if (is_string($rawCkey) && preg_match('/[\x00-\x1F\x7F]/', $rawCkey) !== 1) {
            $normalized = VerifiedEndpoint::normalizeCkey($rawCkey);
            if (preg_match(VerifiedEndpoint::CKEY_PATTERN, $normalized) === 1) {
                $ckey = $normalized;
            }
        }

        $ss14 = null;
        if (isset($record['ss14']) && is_string($record['ss14'])) {
            $trimmed = trim($record['ss14']);
            if ($trimmed !== '' && strlen($trimmed) <= 256 && preg_match('/[\x00-\x1F\x7F]/', $trimmed) !== 1) {
                $ss14 = $trimmed;
            }
        }

        $discordId = null;
        $rawDiscord = $record['discord_id'] ?? $record['discord'] ?? null;
        if (is_string($rawDiscord) && preg_match(VerifiedEndpoint::DISCORD_ID_PATTERN, $rawDiscord) === 1) {
            $discordId = $rawDiscord;
        }

        $createdAt = null;
        $rawCreated = $record['created_at'] ?? $record['create_time'] ?? null;
        if (is_string($rawCreated) && preg_match(self::TIMESTAMP_PATTERN, $rawCreated) === 1) {
            $createdAt = $rawCreated;
        }

        $sanitized = [
            'verified' => array_key_exists('verified', $record) ? (bool) $record['verified'] : true,
            'platform' => $platform,
            'ckey' => $ckey,
            'discord_id' => $discordId,
            'created_at' => $createdAt,
        ];

        if ($ss14 !== null) {
            $sanitized['ss14'] = $ss14;
        }

        return $sanitized;
    }

    /**
     * @param array<string, mixed> $header
     * @return array{header: array<string, mixed>, payload: string}
     */
    private function handleLookup(array $header, ?string $requestId): array
    {
        $hasCkey = array_key_exists('ckey', $header) && $header['ckey'] !== null;
        $hasDiscord = array_key_exists('discord_id', $header) && $header['discord_id'] !== null;

        if (!$hasCkey && !$hasDiscord) {
            return $this->errorResponse('verifier.lookup', 400, 'missing_lookup_key', $requestId);
        }

        $normalizedCkey = null;
        if ($hasCkey) {
            if (!is_string($header['ckey']) || preg_match('/[\x00-\x1F\x7F]/', $header['ckey']) === 1) {
                return $this->errorResponse('verifier.lookup', 400, 'invalid_ckey', $requestId);
            }
            $normalizedCkey = VerifiedEndpoint::normalizeCkey($header['ckey']);
            if (preg_match(VerifiedEndpoint::CKEY_PATTERN, $normalizedCkey) !== 1) {
                return $this->errorResponse('verifier.lookup', 400, 'invalid_ckey', $requestId);
            }
        }

        $discordId = null;
        if ($hasDiscord) {
            if (!is_string($header['discord_id']) || preg_match(VerifiedEndpoint::DISCORD_ID_PATTERN, $header['discord_id']) !== 1) {
                return $this->errorResponse('verifier.lookup', 400, 'invalid_discord_id', $requestId);
            }
            $discordId = $header['discord_id'];
        }

        $raw = ($this->lookupCallback)($normalizedCkey, $discordId);
        if ($raw === null) {
            $result = [
                'verified' => false,
                'platform' => null,
                'ckey' => $normalizedCkey,
                'discord_id' => $discordId,
                'created_at' => null,
            ];
        } elseif (is_array($raw)) {
            $result = self::sanitizeRecord($raw);
        } else {
            return $this->errorResponse('verifier.lookup', 500, 'invalid_lookup_result', $requestId);
        }

        $payload = json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $responseHeader = [
            'ok' => true,
            'op' => 'verifier.lookup',
            'status' => 200,
            'verified' => $result['verified'],
            'content_type' => 'application/json',
        ];
        if ($requestId !== null) {
            $responseHeader['id'] = $requestId;
        }

        return ['header' => $responseHeader, 'payload' => $payload];
    }

    /**
     * @param array<string, mixed> $header
     * @return array{header: array<string, mixed>, payload: string}
     */
    private function handleSnapshot(array $header, ?string $requestId): array
    {
        $exportPath = null;
        $normalizedVirtualPath = null;
        if (array_key_exists('export_path', $header) && $header['export_path'] !== null) {
            if (!is_string($header['export_path'])) {
                return $this->errorResponse('verifier.snapshot', 400, 'invalid_export_path', $requestId);
            }
            if ($this->snapshotJailDir === null) {
                return $this->errorResponse('verifier.snapshot', 400, 'snapshot_export_disabled', $requestId);
            }
            try {
                $normalizedVirtualPath = self::normalizeRelativeExportPath($header['export_path']);
                $exportPath = self::resolveSafeExportPath($this->snapshotJailDir, $normalizedVirtualPath);
            } catch (InvalidArgumentException|RuntimeException $e) {
                return $this->errorResponse('verifier.snapshot', 400, 'invalid_export_path', $requestId);
            }
        }

        $rawRecords = ($this->snapshotCallback)();
        if (!is_array($rawRecords)) {
            return $this->errorResponse('verifier.snapshot', 500, 'invalid_snapshot_result', $requestId);
        }

        $sanitizedRecords = [];
        foreach ($rawRecords as $record) {
            if (!is_array($record)) {
                continue;
            }
            $sanitizedRecords[] = self::sanitizeRecord($record);
        }

        usort($sanitizedRecords, static function (array $a, array $b): int {
            $fields = ['platform', 'discord_id', 'ckey', 'ss14', 'created_at'];
            foreach ($fields as $field) {
                $cmp = strcmp((string) ($a[$field] ?? ''), (string) ($b[$field] ?? ''));
                if ($cmp !== 0) {
                    return $cmp;
                }
            }
            return ((int) $a['verified']) <=> ((int) $b['verified']);
        });

        $recordsJson = json_encode($sanitizedRecords, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $recordsSha256 = hash('sha256', $recordsJson);
        $snapshotDocument = [
            'schema' => self::SNAPSHOT_SCHEMA,
            'record_count' => count($sanitizedRecords),
            'records_bytes' => strlen($recordsJson),
            'records_sha256' => $recordsSha256,
            'redacted' => true,
            'records' => $sanitizedRecords,
        ];
        $snapshotJson = json_encode($snapshotDocument, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        $snapshotSha256 = hash('sha256', $snapshotJson);

        if ($exportPath !== null && $this->snapshotJailDir !== null && $normalizedVirtualPath !== null) {
            try {
                $this->writeSnapshotAtomically($this->snapshotJailDir, $normalizedVirtualPath, $snapshotJson);
            } catch (RuntimeException $e) {
                return $this->errorResponse('verifier.snapshot', 500, 'snapshot_export_failed', $requestId);
            }
        }

        $manifest = [
            'schema' => self::SNAPSHOT_SCHEMA,
            'record_count' => count($sanitizedRecords),
            'records_bytes' => strlen($recordsJson),
            'records_sha256' => $recordsSha256,
            'snapshot_bytes' => strlen($snapshotJson),
            'snapshot_sha256' => $snapshotSha256,
            'redacted' => true,
            'exported' => $exportPath !== null,
        ];
        if ($normalizedVirtualPath !== null) {
            $manifest['export_path'] = $normalizedVirtualPath;
        }

        $responseHeader = [
            'ok' => true,
            'op' => 'verifier.snapshot',
            'status' => 200,
            'content_type' => 'application/json',
            'manifest' => $manifest,
        ];
        if ($requestId !== null) {
            $responseHeader['id'] = $requestId;
        }

        return ['header' => $responseHeader, 'payload' => $snapshotJson];
    }

    private function writeSnapshotAtomically(string $jailDir, string $normalizedVirtualPath, string $contents): void
    {
        $canonicalRoot = realpath($jailDir);
        if ($canonicalRoot === false || !is_dir($canonicalRoot)) {
            throw new RuntimeException('Snapshot jail directory is unavailable.');
        }

        $segments = explode('/', $normalizedVirtualPath);
        $fileName = array_pop($segments);
        $currentDir = $canonicalRoot;

        foreach ($segments as $segment) {
            $nextDir = $currentDir . DIRECTORY_SEPARATOR . $segment;
            if (is_link($nextDir)) {
                throw new RuntimeException('Symlink directory denied.');
            }
            if (!file_exists($nextDir)) {
                if (!mkdir($nextDir, 0700) && !is_dir($nextDir)) {
                    throw new RuntimeException('Failed to create snapshot subdirectory.');
                }
            }
            if (is_link($nextDir)) {
                throw new RuntimeException('Symlink directory denied.');
            }
            $realNext = realpath($nextDir);
            if ($realNext === false || !is_dir($realNext) || !self::isWithinPrefix($realNext, $canonicalRoot)) {
                throw new RuntimeException('Snapshot subdirectory escapes jail.');
            }
            $currentDir = $realNext;
        }

        $targetPath = $currentDir . DIRECTORY_SEPARATOR . $fileName;
        if (is_link($targetPath)) {
            throw new RuntimeException('Symlink export target denied.');
        }
        if (is_dir($targetPath)) {
            throw new RuntimeException('Export target is a directory.');
        }

        $temporary = tempnam($currentDir, '.snapshot.');
        if ($temporary === false) {
            throw new RuntimeException('Failed to create temporary snapshot file.');
        }

        if (file_put_contents($temporary, $contents) !== strlen($contents) || is_link($targetPath) || !rename($temporary, $targetPath)) {
            @unlink($temporary);
            throw new RuntimeException('Failed to write snapshot atomically.');
        }
    }

    private function verifyAuthToken(?string $providedToken): bool
    {
        if ($this->authToken === '' || $this->authToken === 'changeme' || $providedToken === null || $providedToken === '') {
            return false;
        }

        return hash_equals($this->authToken, $providedToken);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeHeaderJson(string $headerRaw): array
    {
        try {
            $decoded = json_decode($headerRaw, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('Malformed JSON RM01 frame header.', 0, $e);
        }

        if (!is_array($decoded)) {
            throw new RuntimeException('RM01 frame header must decode to a JSON object/array.');
        }

        return $decoded;
    }

    /**
     * @param resource $stream
     */
    private function readExact($stream, int $length): string
    {
        $buffer = '';
        while (strlen($buffer) < $length) {
            $chunk = fread($stream, $length - strlen($buffer));
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($stream);
                if (!empty($meta['timed_out'])) {
                    throw new RuntimeException('Timed out reading RM01 frame from stream.');
                }
                throw new RuntimeException('Unexpected EOF while reading RM01 frame.');
            }
            $buffer .= $chunk;
        }

        return $buffer;
    }

    /**
     * @return array{header: array<string, mixed>, payload: string}
     */
    private function errorResponse(string $op, int $status, string $error, ?string $requestId): array
    {
        $header = [
            'ok' => false,
            'op' => $op,
            'status' => $status,
            'error' => $error,
        ];
        if ($requestId !== null) {
            $header['id'] = $requestId;
        }

        return ['header' => $header, 'payload' => ''];
    }

    private static function isWithinPrefix(string $candidate, string $root): bool
    {
        $normRoot = rtrim($root, "\\/") . DIRECTORY_SEPARATOR;
        if (PHP_OS_FAMILY === 'Windows') {
            return strcasecmp($candidate, $root) === 0
                || strncasecmp($candidate, $normRoot, strlen($normRoot)) === 0;
        }

        return $candidate === $root || str_starts_with($candidate, $normRoot);
    }
}
