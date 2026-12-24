<?php declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use VerifierServer\MeshVerificationBridge;
use VerifierServer\PersistentState;

final class OfflineBridgeState extends PersistentState
{
    public static function writeJson(string $file, array $data): void
    {
    }
}

final class MeshVerificationBridgeTest extends TestCase
{
    private const TEST_TOKEN = 'unit-test-bridge-token-01';
    private const SAMPLE_DISCORD = '100000000000000123';
    private const OTHER_DISCORD = '100000000000000456';

    private string $tempDir;

    protected function setUp(): void
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'verifier-mesh-test-' . bin2hex(random_bytes(8));
        if (!mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Failed to create temporary test directory.');
        }
        $this->tempDir = $dir;
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testRm01FrameRoundTripAndStreamingDrain(): void
    {
        $bridge = $this->makeBridge();
        $header = ['op' => 'verifier.lookup', 'ckey' => 'alice', 'token' => self::TEST_TOKEN];
        $payload = 'raw-binary-' . "\x00\x01\x02" . '-bytes';

        $encoded = $bridge->encodeFrame($header, $payload);

        self::assertSame('RM01', substr($encoded, 0, 4));
        $lengths = unpack('N2', substr($encoded, 4, 8));
        self::assertIsArray($lengths);
        $expectedHeaderJson = json_encode($header, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        self::assertSame(strlen($expectedHeaderJson), $lengths[1]);
        self::assertSame(strlen($payload), $lengths[2]);

        $decoded = $bridge->decodeFrame($encoded);
        self::assertSame($header, $decoded['header']);
        self::assertSame($payload, $decoded['payload']);

        $second = $bridge->encodeFrame(['op' => 'ping', 'seq' => 2], 'ok');
        $combined = $encoded . $second;
        $buffer = substr($combined, 0, 7);
        self::assertSame([], $bridge->drainFrames($buffer));

        $buffer .= substr($combined, 7, strlen($encoded) - 7 + 5);
        $firstBatch = $bridge->drainFrames($buffer);
        self::assertCount(1, $firstBatch);
        self::assertSame($payload, $firstBatch[0]['payload']);
        self::assertSame(5, strlen($buffer));

        $buffer .= substr($combined, strlen($encoded) + 5);
        $secondBatch = $bridge->drainFrames($buffer);
        self::assertCount(1, $secondBatch);
        self::assertSame('ok', $secondBatch[0]['payload']);
        self::assertSame('', $buffer);
    }

    public function testRm01RejectsMalformedFramesAndBounds(): void
    {
        $bridge = new MeshVerificationBridge(
            self::TEST_TOKEN,
            static fn (?string $ckey, ?string $discordId): ?array => null,
            static fn (): array => [],
            $this->tempDir,
            64,
            16
        );

        $this->expectException(RuntimeException::class);
        $bridge->decodeFrame('BAD!' . pack('NN', 2, 0) . '{}');
    }

    public function testRm01RejectsOversizedHeaderAndPayload(): void
    {
        $bridge = new MeshVerificationBridge(
            self::TEST_TOKEN,
            static fn (?string $ckey, ?string $discordId): ?array => null,
            static fn (): array => [],
            $this->tempDir,
            32,
            8
        );

        try {
            $bridge->encodeFrame(['data' => str_repeat('a', 64)]);
            self::fail('Expected oversized header to throw.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        try {
            $bridge->encodeFrame(['ok' => true], '123456789');
            self::fail('Expected oversized payload to throw.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        $this->expectException(RuntimeException::class);
        $bridge->decodeFrame('RM01' . pack('NN', 2, 9999) . '{}');
    }

    public function testLoopbackSocketRoundTripAndNonLoopbackRefusal(): void
    {
        $bridge = $this->makeBridge([
            [
                'ss13' => 'alice',
                'discord' => self::SAMPLE_DISCORD,
                'create_time' => '2026-12-24 12:00:00',
                'token' => 'must-not-leak',
            ],
        ]);

        try {
            $bridge->createLoopbackServer('0.0.0.0', 0);
            self::fail('Expected non-loopback bind to fail.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        try {
            $bridge->sendLoopbackRequest('0.0.0.0', 12345, ['op' => 'verifier.snapshot']);
            self::fail('Expected non-loopback client connect to fail.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        $server = $bridge->createLoopbackServer('127.0.0.1', 0);
        try {
            $address = stream_socket_get_name($server, false);
            self::assertIsString($address);
            $parts = explode(':', $address);
            $port = (int) end($parts);
            self::assertGreaterThan(0, $port);

            $client = stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 2.0);
            self::assertIsResource($client, "Loopback client connect failed: {$errstr} ({$errno})");

            try {
                $bridge->writeFrame($client, [
                    'op' => 'verifier.lookup',
                    'id' => 'req-loopback-1',
                    'token' => self::TEST_TOKEN,
                    'ckey' => 'Al.ice',
                ]);

                self::assertTrue($bridge->acceptAndHandleOnce($server, 2.0));
                $response = $bridge->readFrame($client);

                self::assertTrue($response['header']['ok']);
                self::assertSame('req-loopback-1', $response['header']['id']);
                self::assertSame(200, $response['header']['status']);
                self::assertTrue($response['header']['verified']);
                self::assertStringNotContainsString('must-not-leak', $response['payload']);
                self::assertStringNotContainsString(self::TEST_TOKEN, json_encode($response, JSON_THROW_ON_ERROR));

                $decoded = json_decode($response['payload'], true, 64, JSON_THROW_ON_ERROR);
                self::assertSame('alice', $decoded['ckey']);
                self::assertSame(self::SAMPLE_DISCORD, $decoded['discord_id']);
            } finally {
                fclose($client);
            }
        } finally {
            fclose($server);
        }
    }

    public function testLookupRedactsSensitiveFieldsAndNormalizesCkey(): void
    {
        $fakeIp = implode('.', ['203', '0', '113', '10']);
        $bridge = $this->makeBridge([
            [
                'ss13' => 'Alice_One',
                'discord' => self::SAMPLE_DISCORD,
                'create_time' => '2026-12-24 12:34:56',
                'token' => 'secret-auth-token-value',
                'access_token' => 'secret-oauth-access-token',
                'refresh_token' => 'secret-oauth-refresh-token',
                'client_secret' => 'secret-oauth-client-secret',
                'cookie' => 'verifier_session=deadbeefdeadbeefdeadbeefdeadbeef',
                'session_id' => 'session-secret-id',
                'ip' => $fakeIp,
                'remote_addr' => $fakeIp,
                'email' => 'player@example.invalid',
            ],
        ]);

        $response = $bridge->handleFrame([
            'op' => 'verifier.lookup',
            'token' => self::TEST_TOKEN,
            'ckey' => 'Al.ice-One',
        ]);

        self::assertTrue($response['header']['ok']);
        self::assertSame(200, $response['header']['status']);
        $serialized = json_encode($response, JSON_THROW_ON_ERROR);
        foreach ([
            self::TEST_TOKEN,
            'secret-auth-token-value',
            'secret-oauth-access-token',
            'secret-oauth-refresh-token',
            'secret-oauth-client-secret',
            'verifier_session',
            'deadbeefdeadbeefdeadbeefdeadbeef',
            'session-secret-id',
            $fakeIp,
            'player@example.invalid',
        ] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $serialized);
        }

        $body = json_decode($response['payload'], true, 64, JSON_THROW_ON_ERROR);
        self::assertSame([
            'verified' => true,
            'platform' => 'ss13',
            'ckey' => 'aliceone',
            'discord_id' => self::SAMPLE_DISCORD,
            'created_at' => '2026-12-24 12:34:56',
        ], $body);

        $miss = $bridge->handleFrame([
            'op' => 'verifier.lookup',
            'token' => self::TEST_TOKEN,
            'discord_id' => self::OTHER_DISCORD,
        ]);
        self::assertTrue($miss['header']['ok']);
        self::assertFalse($miss['header']['verified']);
        $missBody = json_decode($miss['payload'], true, 64, JSON_THROW_ON_ERROR);
        self::assertFalse($missBody['verified']);
        self::assertSame(self::OTHER_DISCORD, $missBody['discord_id']);
    }

    public function testLookupValidatesInputsAndRejectsInvalidOps(): void
    {
        $bridge = $this->makeBridge();

        $cases = [
            [['op' => 'verifier.lookup', 'token' => self::TEST_TOKEN], 'missing_lookup_key'],
            [['op' => 'verifier.lookup', 'token' => self::TEST_TOKEN, 'ckey' => '!!!'], 'invalid_ckey'],
            [['op' => 'verifier.lookup', 'token' => self::TEST_TOKEN, 'ckey' => "alice\0"], 'invalid_ckey'],
            [['op' => 'verifier.lookup', 'token' => self::TEST_TOKEN, 'discord_id' => '12345'], 'invalid_discord_id'],
            [['op' => 'verifier.lookup', 'token' => self::TEST_TOKEN, 'discord_id' => '10000000000000012a'], 'invalid_discord_id'],
            [['op' => 'verifier.lookup', 'token' => self::TEST_TOKEN, 'discord_id' => 123456], 'invalid_discord_id'],
            [['op' => 'verifier.delete', 'token' => self::TEST_TOKEN], 'unsupported_operation'],
        ];

        foreach ($cases as [$header, $expectedError]) {
            $resp = $bridge->handleFrame($header);
            self::assertFalse($resp['header']['ok']);
            self::assertSame(400, $resp['header']['status']);
            self::assertSame($expectedError, $resp['header']['error']);
        }

        $withPayload = $bridge->handleFrame(
            ['op' => 'verifier.lookup', 'token' => self::TEST_TOKEN, 'ckey' => 'alice'],
            'unexpected'
        );
        self::assertFalse($withPayload['header']['ok']);
        self::assertSame('unexpected_payload', $withPayload['header']['error']);
    }

    public function testAuthRejectionFailsClosed(): void
    {
        $bridge = $this->makeBridge([
            ['ss13' => 'alice', 'discord' => self::SAMPLE_DISCORD],
        ]);

        foreach ([
            ['op' => 'verifier.lookup', 'ckey' => 'alice'],
            ['op' => 'verifier.lookup', 'token' => '', 'ckey' => 'alice'],
            ['op' => 'verifier.lookup', 'token' => 'wrong-token', 'ckey' => 'alice'],
            ['op' => 'verifier.lookup', 'token' => ['array'], 'ckey' => 'alice'],
            ['op' => 'verifier.snapshot', 'token' => 'wrong-token'],
        ] as $header) {
            $resp = $bridge->handleFrame($header);
            self::assertFalse($resp['header']['ok']);
            self::assertSame(401, $resp['header']['status']);
            self::assertSame('unauthorized', $resp['header']['error']);
            self::assertSame('', $resp['payload']);
        }

        foreach (['', 'changeme'] as $weakToken) {
            $weakBridge = new MeshVerificationBridge(
                $weakToken,
                static fn (?string $ckey, ?string $discordId): ?array => ['ss13' => 'alice', 'discord' => self::SAMPLE_DISCORD],
                static fn (): array => [],
                $this->tempDir
            );
            $resp = $weakBridge->handleFrame([
                'op' => 'verifier.lookup',
                'token' => $weakToken,
                'ckey' => 'alice',
            ]);
            self::assertFalse($resp['header']['ok']);
            self::assertSame(401, $resp['header']['status']);
        }
    }

    public function testSnapshotDeterministicSha256AndSafeExport(): void
    {
        $recordA = [
            'ss13' => 'alice',
            'discord' => self::SAMPLE_DISCORD,
            'create_time' => '2026-12-24 10:00:00',
            'token' => 'secret-token-a',
            'ip' => implode('.', ['198', '51', '100', '1']),
        ];
        $recordB = [
            'ss14' => 'BobUser',
            'discord' => self::OTHER_DISCORD,
            'create_time' => '2026-12-24 11:00:00',
            'cookie' => 'verifier_session=cafebabecafebabecafebabecafebabe',
        ];

        $bridgeOne = $this->makeBridge([$recordA, $recordB]);
        $bridgeTwo = $this->makeBridge([$recordB, $recordA]);

        $respOne = $bridgeOne->handleFrame([
            'op' => 'verifier.snapshot',
            'token' => self::TEST_TOKEN,
            'export_path' => 'snapshots/verified.json',
        ]);
        $respTwo = $bridgeTwo->handleFrame([
            'op' => 'verifier.snapshot',
            'token' => self::TEST_TOKEN,
        ]);

        self::assertTrue($respOne['header']['ok']);
        self::assertTrue($respTwo['header']['ok']);
        self::assertSame($respOne['payload'], $respTwo['payload']);

        $manifestOne = $respOne['header']['manifest'];
        $manifestTwo = $respTwo['header']['manifest'];
        self::assertSame('verifier.snapshot.v1', $manifestOne['schema']);
        self::assertSame(2, $manifestOne['record_count']);
        self::assertTrue($manifestOne['redacted']);
        self::assertTrue($manifestOne['exported']);
        self::assertSame('snapshots/verified.json', $manifestOne['export_path']);
        self::assertSame($manifestOne['records_sha256'], $manifestTwo['records_sha256']);
        self::assertSame($manifestOne['snapshot_sha256'], $manifestTwo['snapshot_sha256']);
        self::assertSame(hash('sha256', $respOne['payload']), $manifestOne['snapshot_sha256']);
        self::assertStringNotContainsString($this->tempDir, json_encode($respOne, JSON_THROW_ON_ERROR));

        $exportedFile = $this->tempDir . DIRECTORY_SEPARATOR . 'snapshots' . DIRECTORY_SEPARATOR . 'verified.json';
        self::assertFileExists($exportedFile);
        self::assertSame($manifestOne['snapshot_sha256'], hash_file('sha256', $exportedFile));
        $contents = (string) file_get_contents($exportedFile);
        self::assertStringNotContainsString('secret-token-a', $contents);
        self::assertStringNotContainsString('cafebabe', $contents);
        self::assertStringNotContainsString(implode('.', ['198', '51', '100', '1']), $contents);
    }

    public function testSnapshotRejectsInvalidAndSymlinkExportPaths(): void
    {
        $outsideDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'verifier-mesh-outside-' . bin2hex(random_bytes(8));
        mkdir($outsideDir, 0700, true);
        $outsideFile = $outsideDir . DIRECTORY_SEPARATOR . 'target.json';
        file_put_contents($outsideFile, 'do-not-overwrite');

        try {
            $symlinkFile = $this->tempDir . DIRECTORY_SEPARATOR . 'link.json';
            $symlinkDir = $this->tempDir . DIRECTORY_SEPARATOR . 'linkdir';
            $danglingLink = $this->tempDir . DIRECTORY_SEPARATOR . 'dangling.json';

            $symlinksCreated = @symlink($outsideFile, $symlinkFile)
                && @symlink($outsideDir, $symlinkDir)
                && @symlink($outsideDir . DIRECTORY_SEPARATOR . 'missing.json', $danglingLink);

            $bridge = $this->makeBridge([
                ['ss13' => 'alice', 'discord' => self::SAMPLE_DISCORD],
            ]);

            $badPaths = [
                '',
                '../escape.json',
                'sub/../../escape.json',
                '/etc/passwd',
                'C:\\evil.json',
                '\\\\server\\share\\evil.json',
                "bad\0name.json",
                'snapshots/CON.json',
                'snapshots/foo.json:stream',
                'snapshots/trailing.',
                '.env',
                'keys/server.key',
                'dir/',
            ];
            if ($symlinksCreated) {
                $badPaths[] = 'link.json';
                $badPaths[] = 'linkdir/exported.json';
                $badPaths[] = 'dangling.json';
            }

            foreach ($badPaths as $badPath) {
                $resp = $bridge->handleFrame([
                    'op' => 'verifier.snapshot',
                    'token' => self::TEST_TOKEN,
                    'export_path' => $badPath,
                ]);
                self::assertFalse($resp['header']['ok'], "Expected export path rejection for: {$badPath}");
                self::assertSame(400, $resp['header']['status']);
                self::assertSame('invalid_export_path', $resp['header']['error']);
            }

            self::assertSame('do-not-overwrite', file_get_contents($outsideFile));

            $noJailBridge = new MeshVerificationBridge(
                self::TEST_TOKEN,
                static fn (?string $ckey, ?string $discordId): ?array => null,
                static fn (): array => [],
                null
            );
            $disabled = $noJailBridge->handleFrame([
                'op' => 'verifier.snapshot',
                'token' => self::TEST_TOKEN,
                'export_path' => 'snapshots/verified.json',
            ]);
            self::assertFalse($disabled['header']['ok']);
            self::assertSame('snapshot_export_disabled', $disabled['header']['error']);
        } finally {
            $this->removeDirectory($outsideDir);
        }
    }

    public function testFromStateAdapterReadsOfflinePersistentState(): void
    {
        $state = new OfflineBridgeState(self::TEST_TOKEN);
        $state->setVerifyList([
            ['discord' => self::SAMPLE_DISCORD, 'ss13' => 'Alice_Test', 'create_time' => '2026-12-24 09:00:00'],
        ], false);

        $bridge = MeshVerificationBridge::fromState($state, null, $this->tempDir);
        $resp = $bridge->handleFrame([
            'op' => 'verifier.lookup',
            'token' => self::TEST_TOKEN,
            'ckey' => 'alice test',
        ]);
        self::assertTrue($resp['header']['ok']);
        self::assertTrue($resp['header']['verified']);
        $body = json_decode($resp['payload'], true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('alicetest', $body['ckey']);
        self::assertSame(self::SAMPLE_DISCORD, $body['discord_id']);
    }

    /**
     * @param list<array<string, mixed>> $records
     */
    private function makeBridge(array $records = []): MeshVerificationBridge
    {
        $lookup = static function (?string $ckey, ?string $discordId) use ($records): ?array {
            foreach ($records as $record) {
                if ($discordId !== null && ($record['discord'] ?? null) === $discordId) {
                    return $record;
                }
                if ($ckey !== null) {
                    $raw = $record['ss13'] ?? $record['ckey'] ?? null;
                    if (is_string($raw) && strtolower(str_replace(['.', '_', '-', '+', ' '], '', $raw)) === $ckey) {
                        return $record;
                    }
                }
            }
            return null;
        };

        $snapshot = static fn (): array => $records;

        return new MeshVerificationBridge(self::TEST_TOKEN, $lookup, $snapshot, $this->tempDir);
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item->isLink() || $item->isFile()) {
                @unlink($item->getPathname());
            } else {
                @rmdir($item->getPathname());
            }
        }
        @rmdir($dir);
    }
}
