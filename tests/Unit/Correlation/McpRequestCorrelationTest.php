<?php

declare(strict_types=1);

namespace Nowo\McpKitBundle\Tests\Unit\Correlation;

use Nowo\CorrelationContract\NullCorrelationIdProvider;
use Nowo\McpKitBundle\Correlation\McpRequestCorrelation;
use Nowo\McpKitBundle\Tests\Fixtures\InstanceCorrelationProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Spec 004: the id of an error answer comes from the host's provider, asked at every call and kept nowhere.
 */
#[CoversClass(McpRequestCorrelation::class)]
final class McpRequestCorrelationTest extends TestCase
{
    #[Test]
    public function theProvidersCurrentIdIsUsed(): void
    {
        $correlation = new McpRequestCorrelation(new InstanceCorrelationProvider('req-1'));

        self::assertSame('req-1', $correlation->requestId());
        self::assertSame(['ECODE' => 'X_001', 'request_id' => 'req-1'], $correlation->stamp(['ECODE' => 'X_001']));
    }

    #[Test]
    public function noProviderOrNoIdMeansNoField(): void
    {
        foreach ([new McpRequestCorrelation(), new McpRequestCorrelation(new NullCorrelationIdProvider()), new McpRequestCorrelation(new InstanceCorrelationProvider())] as $correlation) {
            self::assertNull($correlation->requestId());
            self::assertSame(['ECODE' => 'X_001'], $correlation->stamp(['ECODE' => 'X_001']));
        }
    }

    #[Test]
    public function aFailingProviderGivesNoId(): void
    {
        $correlation = new McpRequestCorrelation(new InstanceCorrelationProvider('req-1', true));

        self::assertNull($correlation->requestId());
        self::assertSame(['ECODE' => 'X_001'], $correlation->stamp(['ECODE' => 'X_001']));
    }

    #[Test]
    public function aValueAlreadyInTheBodyIsReplacedOrDropped(): void
    {
        self::assertSame(['a' => 1, 'request_id' => 'req-new'], (new McpRequestCorrelation(new InstanceCorrelationProvider('req-new')))->stamp(['request_id' => 'req-old', 'a' => 1]));
        self::assertSame(['a' => 1], (new McpRequestCorrelation())->stamp(['request_id' => 'req-old', 'a' => 1]));
    }

    /** Worker mode (kernel reset false): nothing is kept between two requests of one kernel. */
    #[Test]
    public function theIdOfOneRequestNeverLeaksIntoTheNext(): void
    {
        $provider    = new InstanceCorrelationProvider('req-a');
        $correlation = new McpRequestCorrelation($provider);
        self::assertSame('req-a', $correlation->requestId());

        $provider->id = 'req-b';
        self::assertSame('req-b', $correlation->requestId());

        $provider->id = null;
        self::assertNull($correlation->requestId());
    }
}
