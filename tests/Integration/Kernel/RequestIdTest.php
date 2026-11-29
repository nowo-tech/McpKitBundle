<?php

declare(strict_types=1);

namespace Nowo\McpKitBundle\Tests\Integration\Kernel;

use Nowo\CorrelationContract\CorrelationIdProviderInterface;
use Nowo\McpKitBundle\Correlation\McpRequestCorrelation;
use Nowo\McpKitBundle\Http\McpEndpointController;
use Nowo\McpKitBundle\Server\McpToolInvoker;
use Nowo\McpKitBundle\Tests\Fixtures\AuditRecorder;
use Nowo\McpKitBundle\Tests\Fixtures\FixtureAuthorizer;
use Nowo\McpKitBundle\Tests\Fixtures\FixtureRateLimiter;
use Nowo\McpKitBundle\Tests\Fixtures\InstanceCorrelationProvider;
use Nowo\McpKitBundle\Tests\Fixtures\Tool\NoteGetTool;
use Nowo\McpKitBundle\Tests\Fixtures\Tool\RiskyWriteTool;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use stdClass;

use function json_decode;

use const JSON_THROW_ON_ERROR;

/**
 * Spec 004: tool errors carry `request_id`, and so does JSON-RPC `error.data`, read from the host's
 * `CorrelationIdProviderInterface` at the time of each answer. One kernel serves every request of a test (worker mode,
 * no reset), so a request must never see the id of the one before it.
 */
#[CoversClass(McpRequestCorrelation::class)]
#[CoversClass(McpToolInvoker::class)]
#[CoversClass(McpEndpointController::class)]
final class RequestIdTest extends KernelTestCase
{
    /** @var array<string, string> */
    private const HEADERS = [
        'Authorization'        => 'Bearer tok-ada',
        'Content-Type'         => 'application/json',
        'Accept'               => 'application/json, text/event-stream',
        'MCP-Protocol-Version' => '2026-07-28',
        'Mcp-Method'           => 'server/discover',
    ];

    private function boot(bool $withProvider = true): McpKitTestKernel
    {
        $services = [
            NoteGetTool::class       => NoteGetTool::class,
            RiskyWriteTool::class    => RiskyWriteTool::class,
            FixtureAuthorizer::class => FixtureAuthorizer::class,
            AuditRecorder::class     => AuditRecorder::class,
        ];
        if ($withProvider) {
            $services[CorrelationIdProviderInterface::class] = InstanceCorrelationProvider::class;
        }

        return $this->bootKernel(['hooks' => ['authorizer' => FixtureAuthorizer::class], 'limits' => ['max_result_bytes' => 2048]], $services);
    }

    /** Sets what the host's provider says for the next request (null: no id) or makes it fail. */
    private function provider(McpKitTestKernel $kernel, ?string $id, bool $failing = false): void
    {
        $provider = $this->service($kernel, CorrelationIdProviderInterface::class);
        self::assertInstanceOf(InstanceCorrelationProvider::class, $provider);
        $provider->id      = $id;
        $provider->failing = $failing;
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function toolError(McpKitTestKernel $kernel, string $name, array $arguments, string $token = 'tok-grace'): array
    {
        $response = $this->modern($kernel, 'tools/call', ['name' => $name, 'arguments' => $arguments === [] ? new stdClass() : $arguments], [], $token);
        self::assertSame(200, $response->getStatusCode());
        $result = $this->json($response)['result'];
        self::assertTrue($result['isError']);
        $body = json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }

    #[Test]
    public function aToolErrorCarriesTheHostsRequestId(): void
    {
        $kernel = $this->boot();
        $this->provider($kernel, 'req-0001');
        self::assertSame(['ECODE' => 'ACCESS_001', 'err' => 'Not found', 'request_id' => 'req-0001'], $this->toolError($kernel, 'note_get', ['id' => '0b8f3c5e-6a1d-4c7e-9f2a-1b3c5d7e9f02']));
        self::assertSame('req-0001', $this->toolError($kernel, 'note_get', ['nope' => 1])['request_id'], 'INPUT_001');
        self::assertSame('req-0001', $this->toolError($kernel, 'risky_write', ['mode' => 'schema'])['request_id'], 'SAVED_001 (a committed write)');
    }

    #[Test]
    public function aToolErrorWithoutAnIdHasNoField(): void
    {
        $kernel = $this->boot();
        $body   = $this->toolError($kernel, 'note_get', ['id' => '0b8f3c5e-6a1d-4c7e-9f2a-1b3c5d7e9f02']);

        self::assertSame(['ECODE' => 'ACCESS_001', 'err' => 'Not found'], $body);
    }

    #[Test]
    public function withoutAProviderTheBodiesAreTheOnesOf12(): void
    {
        $kernel = $this->boot(false);
        self::assertSame(['ECODE' => 'ACCESS_001', 'err' => 'Not found'], $this->toolError($kernel, 'note_get', ['id' => '0b8f3c5e-6a1d-4c7e-9f2a-1b3c5d7e9f02']));
        $unknown = $this->json($this->modern($kernel, 'nope/nothing'));
        self::assertArrayNotHasKey('data', $unknown['error']);
    }

    #[Test]
    public function aFailingProviderNeverBreaksTheAnswer(): void
    {
        $kernel = $this->boot();
        $this->provider($kernel, 'req-0001', true);

        self::assertSame(['ECODE' => 'ACCESS_001', 'err' => 'Not found'], $this->toolError($kernel, 'note_get', ['id' => '0b8f3c5e-6a1d-4c7e-9f2a-1b3c5d7e9f02']));
        self::assertArrayNotHasKey('data', $this->json($this->modern($kernel, 'nope/nothing'))['error']);
    }

    #[Test]
    public function aJsonRpcErrorCarriesTheIdInItsData(): void
    {
        $kernel = $this->boot();
        $this->provider($kernel, 'req-0002');
        $unknownMethod = $this->modern($kernel, 'nope/nothing');
        $this->assertRpcError($unknownMethod, 404, -32601);
        self::assertSame(['request_id' => 'req-0002'], $this->json($unknownMethod)['error']['data']);

        // An error that already has data keeps it, and gains the id.
        $this->service($kernel, FixtureRateLimiter::class)->refuseRequests = true;
        $limited                                                           = $this->send($kernel, 'POST', 'not json', self::HEADERS);
        $this->assertRpcError($limited, 429, -31001, false);
        self::assertSame(['request_id' => 'req-0002', 'limit' => 'requests'], $this->json($limited)['error']['data']);
    }

    #[Test]
    public function anEmptyAnswerHasNoBodyToCarryTheId(): void
    {
        $kernel = $this->boot();
        $this->provider($kernel, 'req-0003');
        $response = $this->send($kernel, 'GET', '');
        self::assertSame(405, $response->getStatusCode());
        self::assertSame('', (string) $response->getContent());
    }

    #[Test]
    public function twoRequestsInOneKernelNeverShareAnId(): void
    {
        $kernel  = $this->boot();
        $missing = ['id' => '0b8f3c5e-6a1d-4c7e-9f2a-1b3c5d7e9f02'];

        $this->provider($kernel, 'req-aaaa');
        $first    = $this->toolError($kernel, 'note_get', $missing);
        $firstRpc = $this->json($this->modern($kernel, 'nope/nothing'))['error']['data'];

        $this->provider($kernel, 'req-bbbb');
        $second = $this->toolError($kernel, 'note_get', $missing);

        $this->provider($kernel, null);
        $third    = $this->toolError($kernel, 'note_get', $missing);
        $thirdRpc = $this->json($this->modern($kernel, 'nope/nothing'))['error'];

        self::assertSame('req-aaaa', $first['request_id']);
        self::assertSame(['request_id' => 'req-aaaa'], $firstRpc);
        self::assertSame('req-bbbb', $second['request_id']);
        self::assertArrayNotHasKey('request_id', $third, 'the id of the request before is not kept');
        self::assertArrayNotHasKey('data', $thirdRpc);
    }

    #[Test]
    public function anInboundHeaderIsNeverEchoed(): void
    {
        $kernel  = $this->boot();
        $headers = ['X-Request-Id' => 'client-chosen', 'X-Correlation-Id' => 'client-chosen', 'Traceparent' => '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01'];

        $without = $this->modern($kernel, 'nope/nothing', [], $headers);
        self::assertStringNotContainsString('client-chosen', (string) $without->getContent());
        self::assertArrayNotHasKey('data', $this->json($without)['error']);

        $this->provider($kernel, 'req-host');
        $with = $this->modern($kernel, 'nope/nothing', [], $headers);
        self::assertSame(['request_id' => 'req-host'], $this->json($with)['error']['data']);
    }

    #[Test]
    public function aSuccessIsUnchanged(): void
    {
        $kernel = $this->boot();
        $this->provider($kernel, 'req-0004');
        $response = $this->modern($kernel, 'tools/call', ['name' => 'note_get', 'arguments' => ['id' => NoteGetTool::ID]]);
        self::assertStringNotContainsString('request_id', (string) $response->getContent());
    }
}
