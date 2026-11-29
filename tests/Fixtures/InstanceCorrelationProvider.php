<?php

declare(strict_types=1);

namespace Nowo\McpKitBundle\Tests\Fixtures;

use Nowo\CorrelationContract\CorrelationId;
use Nowo\CorrelationContract\CorrelationIdProviderInterface;
use RuntimeException;

/**
 * A provider whose id (or failure) the unit test changes.
 */
final class InstanceCorrelationProvider implements CorrelationIdProviderInterface
{
    public function __construct(public ?string $id = null, public bool $failing = false)
    {
    }

    public function current(): ?CorrelationId
    {
        if ($this->failing) {
            throw new RuntimeException('provider down');
        }

        return $this->id === null ? null : new CorrelationId($this->id);
    }

    public function currentOrGenerate(): CorrelationId
    {
        return $this->current() ?? CorrelationId::generate();
    }
}
