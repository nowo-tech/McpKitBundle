<?php

declare(strict_types=1);

namespace Nowo\McpKitBundle\Correlation;

use Nowo\CorrelationContract\CorrelationIdProviderInterface;
use Nowo\CorrelationContract\NullCorrelationIdProvider;
use Throwable;

/**
 * The id of the request an MCP error answers, for the `request_id` field of tool errors and of JSON-RPC `error.data`
 * (spec 004). It is the current id of the host's `CorrelationIdProviderInterface` service (nowo-tech/correlation-contract),
 * or none when the host registers no provider ({@see NullCorrelationIdProvider}), the provider has no id, or it fails:
 * the field is then left out, never null and never made up. An inbound header is never read or echoed.
 *
 * Stateless (worker safe): the provider is asked at every call and nothing is kept between requests.
 */
final readonly class McpRequestCorrelation
{
    /** The field name in a tool error body and in `error.data`. */
    public const FIELD = 'request_id';

    private CorrelationIdProviderInterface $provider;

    /**
     * Creates the reader.
     *
     * @param CorrelationIdProviderInterface|null $provider the host's provider; null: the contract's null provider
     */
    public function __construct(?CorrelationIdProviderInterface $provider = null)
    {
        $this->provider = $provider ?? new NullCorrelationIdProvider();
    }

    /**
     * The id of the request being answered.
     *
     * @return string|null the id, or null when there is none (or the provider fails)
     */
    public function requestId(): ?string
    {
        try {
            return $this->provider->current()?->value;
        } catch (Throwable) {
            return null; // a failing host provider never turns an error answer into another failure
        }
    }

    /**
     * The body with the current `request_id` set (replacing any value it already holds), or without the field when
     * there is no id.
     *
     * @param array<string, mixed> $body the error body or `error.data`
     *
     * @return array<string, mixed> the body
     */
    public function stamp(array $body): array
    {
        unset($body[self::FIELD]);
        $id = $this->requestId();

        return $id === null ? $body : $body + [self::FIELD => $id];
    }
}
