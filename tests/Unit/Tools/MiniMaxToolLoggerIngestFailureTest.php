<?php

declare(strict_types=1);

use Mockery as M;
use Psr\Log\AbstractLogger;
use Spora\Plugins\MiniMax\Tools\MiniMaxImageTool;
use Spora\Plugins\MiniMax\Tools\MiniMaxMusicTool;
use Spora\Plugins\MiniMax\Tools\MiniMaxSpeechTool;
use Spora\Plugins\MiniMax\Tools\MiniMaxVideoTool;
use Spora\Services\AssetReference;
use Spora\Services\AssetStore;
use Spora\Services\AssetTooLargeException;
use Spora\Services\MediaArchive\MediaArchiveService;
use Spora\Services\MediaArchive\MediaArchiveUrlResolver;
use Spora\Services\MediaArchive\MediaDerivativeService;
use Spora\Services\MediaArchive\MediaIngestDecoder;
use Spora\Services\MediaArchive\MetadataExtractor;
use Spora\Services\MediaArchive\MimeSniffer;
use Spora\Services\MediaArchive\RemoteMediaFetcher;
use Spora\Services\ToolConfigService;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * In-memory PSR-3 logger that records every log() call so tests can
 * assert both the call and the message.
 */
final class CapturingLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    public array $records = [];

    public function log($level, Stringable|string $message, array $context = []): void
    {
        $this->records[] = [
            'level'   => (string) $level,
            'message' => (string) $message,
            'context' => $context,
        ];
    }
}

/**
 * Use a public IP literal so the archive mock is reached without DNS.
 * Real MediaArchiveService whose AssetStore throws on store(). The
 * URL branch swallows fetch errors and persists an `external` row, so
 * a failing remote client never reaches the tools' catch — the
 * AssetStore write is the only seam that surfaces an exception to it.
 */
function minimaxLoggerArchiveService(): MediaArchiveService
{
    $logger  = new Psr\Log\NullLogger();
    $sniffer = new MimeSniffer();

    $http = new MockHttpClient([
        new MockResponse('', [
            'response_headers' => [
                'content-type: image/png',
                'content-length: 8',
            ],
        ]),
        new MockResponse(str_repeat("\x89PNG\r\n\x1a\n", 1)),
    ]);
    $resolver = new MediaArchiveUrlResolver(
        new RemoteMediaFetcher($http, $logger, 30, 1024 * 1024),
        $sniffer,
        $logger,
        true,
        1024 * 1024,
    );

    $throwingStore = new class implements AssetStore {
        public function store(string $bytes, ?string $mime = null, ?string $filename = null): AssetReference
        {
            throw new AssetTooLargeException('forced for test');
        }
    };

    // Shared by the pipeline and the service. The container is only
    // consulted for registered derivative producers; none are registered
    // here, so the mock is never invoked. The logger that the pipeline's
    // removed converter-registry parameter used to carry now belongs to
    // `MediaDerivativeService`, which is the component that logs
    // producer failures.
    $derivatives = new MediaDerivativeService(
        $throwingStore,
        new Spora\Services\PrincipalService(new Spora\Services\PrincipalResolver()),
        M::mock(Psr\Container\ContainerInterface::class),
        null,
        $logger,
    );

    $pipeline = new Spora\Services\MediaArchive\MediaArchiveIngestPipeline(
        new MediaIngestDecoder(),
        $resolver,
        $sniffer,
        new MetadataExtractor($logger, false),
        $throwingStore,
        $derivatives,
        new Spora\Services\PrincipalService(new Spora\Services\PrincipalResolver()),
    );

    return new MediaArchiveService($pipeline, $derivatives);
}

function minimaxLoggerArchiveResponse(int $status, string $body): Symfony\Contracts\HttpClient\ResponseInterface
{
    $response = M::mock(Symfony\Contracts\HttpClient\ResponseInterface::class);
    $response->allows('getStatusCode')->andReturn($status);
    $response->allows('getContent')->andReturn($body);
    return $response;
}

it('image tool logs a warning when MediaArchive::ingest throws', function () {
    $config = M::mock(ToolConfigService::class);
    $config->allows('getEffectiveSettings')->andReturn(['api_key' => 'k']);

    $upstream = M::mock(HttpClientInterface::class);
    $upstream->allows('request')->andReturn(minimaxLoggerArchiveResponse(200, json_encode([
        'base_resp' => ['status_code' => 0, 'status_msg' => 'success'],
        'data'      => ['image_urls' => ['https://93.184.216.34/a.png']],
    ])));

    $archive = minimaxLoggerArchiveService();
    $logger  = new CapturingLogger();

    $tool = new MiniMaxImageTool($config, $upstream, null, null, $archive);
    $tool->setLogger($logger);

    $result = $tool->execute(['prompt' => 'a red fox'], 1);

    expect($result->success)->toBeTrue();

    $matching = array_values(array_filter(
        $logger->records,
        static fn(array $r): bool => $r['level'] === 'warning'
            && str_contains($r['message'], 'MediaArchive ingest failed (image)'),
    ));
    expect($matching)->not->toBeEmpty(
        'expected a warning with message "MediaArchive ingest failed (image)" to be logged on ingest failure',
    );
});

it('speech tool logs a warning when MediaArchive::ingest throws', function () {
    $config = M::mock(ToolConfigService::class);
    $config->allows('getEffectiveSettings')->andReturn(['api_key' => 'k']);

    $upstream = M::mock(HttpClientInterface::class);
    $upstream->allows('request')->andReturn(minimaxLoggerArchiveResponse(200, json_encode([
        'base_resp'  => ['status_code' => 0, 'status_msg' => 'success'],
        'data'       => ['audio_url' => 'https://93.184.216.34/speech.mp3'],
        'extra_info' => ['audio_size' => 12_345],
    ])));

    $archive = minimaxLoggerArchiveService();
    $logger  = new CapturingLogger();

    $assetStore = M::mock(AssetStore::class);
    $assetStore->shouldNotReceive('store');

    $tool = new MiniMaxSpeechTool($config, $upstream, $assetStore, null, null, $archive);
    $tool->setLogger($logger);

    $result = $tool->execute(['text' => 'hello', 'voice_id' => 'English_PassionateWarrior'], 7);

    expect($result->success)->toBeTrue();

    $matching = array_values(array_filter(
        $logger->records,
        static fn(array $r): bool => $r['level'] === 'warning'
            && str_contains($r['message'], 'MediaArchive ingest failed (speech)'),
    ));
    expect($matching)->not->toBeEmpty();
});

it('music tool logs a warning when MediaArchive::ingest throws', function () {
    $config = M::mock(ToolConfigService::class);
    $config->allows('getEffectiveSettings')->andReturn(['api_key' => 'k']);

    $upstream = M::mock(HttpClientInterface::class);
    $upstream->allows('request')->andReturn(minimaxLoggerArchiveResponse(200, json_encode([
        'base_resp' => ['status_code' => 0, 'status_msg' => 'success'],
        'data'      => ['audio' => str_repeat('00', 24)],
    ])));

    $archive = minimaxLoggerArchiveService();
    $logger  = new CapturingLogger();

    $assetStore = M::mock(AssetStore::class);
    $assetStore->shouldNotReceive('store');

    $tool = new MiniMaxMusicTool($config, $upstream, $assetStore, null, null, $archive);
    $tool->setLogger($logger);

    $tmp = sys_get_temp_dir() . '/minimax-logger-music-' . bin2hex(random_bytes(4));
    $tool->setLocalAssetStore(new Spora\Services\LocalAssetStore(
        new Spora\Core\Paths($tmp),
        new Spora\Core\SecurityManager(str_repeat("\0", SODIUM_CRYPTO_SECRETBOX_KEYBYTES)),
        50 * 1024 * 1024,
    ));

    $result = $tool->execute([
        'action'        => 'compose',
        'prompt'        => 'lofi piano',
        'output_format' => 'hex',
    ], 99);

    expect($result->success)->toBeTrue();

    $matching = array_values(array_filter(
        $logger->records,
        static fn(array $r): bool => $r['level'] === 'warning'
            && str_contains($r['message'], 'MediaArchive ingest failed (music)'),
    ));
    expect($matching)->not->toBeEmpty();
});

it('video tool logs a warning when MediaArchive::ingest throws', function () {
    $config = M::mock(ToolConfigService::class);
    $config->allows('getEffectiveSettings')->andReturn([
        'api_key'                => 'k',
        'poll_interval_seconds'  => '1',
        'poll_timeout_seconds'   => '5',
        'submit_timeout_seconds' => '30',
    ]);

    $upstream = M::mock(HttpClientInterface::class);
    $upstream->allows('request')
        ->with('POST', 'https://api.minimax.io/v2/video_generation', M::any())
        ->andReturn(minimaxLoggerArchiveResponse(200, json_encode(['task_id' => 'task-xyz'])));
    $upstream->allows('request')
        ->with('GET', M::pattern('#^https://api\\.minimax\\.io/v2/query/video_generation/.+$#'), M::any())
        ->andReturn(minimaxLoggerArchiveResponse(200, json_encode([
            'task' => [
                'id'        => 'task-xyz',
                'status'    => 'succeeded',
                'task_type' => 'generation',
                'modality'  => 'video',
                'content'   => ['url' => 'https://93.184.216.34/output.mp4'],
            ],
        ])));

    $archive = minimaxLoggerArchiveService();
    $logger  = new CapturingLogger();

    $tool = new MiniMaxVideoTool($config, $upstream, null, null, $archive);
    $tool->setLogger($logger);

    $result = $tool->execute(['prompt' => '[Push in] a forest', 'duration_seconds' => 6], 11);

    expect($result->success)->toBeTrue();

    $matching = array_values(array_filter(
        $logger->records,
        static fn(array $r): bool => $r['level'] === 'warning'
            && str_contains($r['message'], 'MediaArchive ingest failed (video)'),
    ));
    expect($matching)->not->toBeEmpty();
});
