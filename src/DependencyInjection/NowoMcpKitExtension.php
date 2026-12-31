<?php

declare(strict_types=1);

namespace Nowo\McpKitBundle\DependencyInjection;

use Nowo\CorrelationContract\CorrelationIdProviderInterface;
use Nowo\McpKitBundle\Bridge\TransactionDoctrine\TransactionDoctrineWriteRunner;
use Nowo\McpKitBundle\Context\McpCallContextProvider;
use Nowo\McpKitBundle\Correlation\McpRequestCorrelation;
use Nowo\McpKitBundle\DependencyInjection\Compiler\McpRegistryPass;
use Nowo\McpKitBundle\Http\McpEndpointController;
use Nowo\McpKitBundle\Http\McpEndpointOptions;
use Nowo\McpKitBundle\Paging\McpCursorSigner;
use Nowo\McpKitBundle\Paging\McpLimits;
use Nowo\McpKitBundle\Registry\McpResourceTemplateRegistry;
use Nowo\McpKitBundle\Registry\McpToolRegistry;
use Nowo\McpKitBundle\Routing\McpRouteLoader;
use Nowo\McpKitBundle\Security\AlwaysAvailable;
use Nowo\McpKitBundle\Security\DenyingMcpRateLimiter;
use Nowo\McpKitBundle\Security\DenyingMcpToolAuthorizer;
use Nowo\McpKitBundle\Security\McpFirewallGuard;
use Nowo\McpKitBundle\Security\UserProviderPrincipalRefresher;
use Nowo\McpKitBundle\Server\McpDispatcher;
use Nowo\McpKitBundle\Server\McpResourceReader;
use Nowo\McpKitBundle\Server\McpServerInfo;
use Nowo\McpKitBundle\Server\McpToolInvoker;
use Nowo\McpKitBundle\Tool\McpResourceTemplateInterface;
use Nowo\McpKitBundle\Tool\McpToolInterface;
use Nowo\TransactionDoctrine\Symfony\Conflict\ConflictResponsePolicy;
use Nowo\TransactionDoctrine\WriteUnit\WriteUnitInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Reference;

use function array_map;
use function array_values;
use function interface_exists;
use function is_bool;
use function strtolower;

/**
 * Loads the `nowo_mcp_kit` configuration and registers the bundle services. The route loader is always registered (so a
 * host import never breaks); the endpoint and its services only with `enabled: true`.
 */
final class NowoMcpKitExtension extends Extension
{
    public const OPTIONS_ID     = 'nowo_mcp_kit.endpoint_options';
    public const SERVER_INFO_ID = 'nowo_mcp_kit.server_info';

    /**
     * Configuration alias.
     *
     * @return string `nowo_mcp_kit`
     */
    public function getAlias(): string
    {
        return Configuration::ALIAS;
    }

    /**
     * Loads the configuration.
     *
     * @param array<array<string, mixed>> $configs raw configuration blocks
     * @param ContainerBuilder $container container being built
     */
    public function load(array $configs, ContainerBuilder $container): void
    {
        /** @var array{enabled: bool, path: string, server_info: array{name: string, title: string|null, version: string}, allowed_origins: list<string>, legacy: array{enabled: bool, versions: list<string>}, cache: array{discover_ttl_ms: int, tools_list_ttl_ms: int, templates_list_ttl_ms: int, resources_list_ttl_ms: int}, limits: array{max_body_bytes: int, max_json_depth: int, max_text_chars: int, max_list_rows: int, max_result_bytes: int, slow_call_ms: int}, maintenance_retry_after: int, firewall_check: bool|string, write_unit: array{enabled: bool}, hooks: array{authenticator: string|null, authorizer: string|null, rate_limiter: string|null, availability: string|null, principal_refresher: string|null}} $config */
        $config = $this->processConfiguration(new Configuration(), $configs);

        $container->setParameter('nowo_mcp_kit.enabled', $config['enabled']);
        $container->setParameter('nowo_mcp_kit.path', $config['path']);
        $container->setParameter('nowo_mcp_kit.limits', $config['limits']);

        $container->register(McpRouteLoader::class, McpRouteLoader::class)
            ->setArguments([$config['enabled'], $config['path']])
            ->addTag('routing.loader');

        if (!$config['enabled']) {
            return;
        }
        if ($config['hooks']['authenticator'] === null) {
            throw new InvalidConfigurationException('nowo_mcp_kit.hooks.authenticator is required when nowo_mcp_kit.enabled is true (the bundle stores no tokens).');
        }

        // An environment variable is a placeholder string here: the next rule could not see its value.
        if (!is_bool($config['firewall_check'])) {
            throw new InvalidConfigurationException('"nowo_mcp_kit.firewall_check" must be a literal true or false (or a %parameter% that holds one): it is checked while the container is built, so an environment variable such as "%env(bool:NAME)%" is refused. To set it per environment, use when@<env> or config/packages/<env>/.');
        }
        if (!$config['firewall_check'] && (!$container->hasParameter('kernel.debug') || $container->getParameter('kernel.debug') !== true)) {
            throw new InvalidConfigurationException('nowo_mcp_kit.firewall_check: false is for tests only and is refused unless kernel.debug is true (it removes the check that ties the token to the firewall user).');
        }

        $container->register(self::OPTIONS_ID, McpEndpointOptions::class)->setArguments([
            array_values(array_map(strtolower(...), $config['allowed_origins'])),
            $config['legacy']['enabled'],
            $config['legacy']['versions'],
            $config['limits']['max_body_bytes'],
            $config['limits']['max_json_depth'],
            $config['maintenance_retry_after'],
        ]);
        $container->register(self::SERVER_INFO_ID, McpServerInfo::class)->setArguments([
            $config['server_info']['name'],
            $config['server_info']['title'],
            $config['server_info']['version'],
        ]);

        $container->register(DenyingMcpRateLimiter::class, DenyingMcpRateLimiter::class);
        $container->register(AlwaysAvailable::class, AlwaysAvailable::class);
        $container->register('nowo_mcp_kit.clock', NativeClock::class);

        $container->register(McpFirewallGuard::class, McpFirewallGuard::class)->setArguments([
            $config['firewall_check'],
            new Reference('security.token_storage', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('security.helper', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]);

        if ($config['hooks']['principal_refresher'] !== null && !$config['write_unit']['enabled']) {
            throw new InvalidConfigurationException('nowo_mcp_kit.hooks.principal_refresher is only used with nowo_mcp_kit.write_unit.enabled: true; enable write units or remove the hook.');
        }

        $writeRunner        = null;
        $principalRefresher = null;
        if ($config['write_unit']['enabled']) {
            $this->requireWriteUnit(WriteUnitInterface::class);
            $container->register(TransactionDoctrineWriteRunner::class, TransactionDoctrineWriteRunner::class)->setArguments([
                new Reference(WriteUnitInterface::class),
                new Reference(ConflictResponsePolicy::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ]);
            $writeRunner = new Reference(TransactionDoctrineWriteRunner::class);
            if ($config['hooks']['principal_refresher'] === null) {
                $container->register(UserProviderPrincipalRefresher::class, UserProviderPrincipalRefresher::class)->setArguments([
                    new Reference('security.user_providers', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    new Reference('logger', ContainerInterface::IGNORE_ON_INVALID_REFERENCE),
                ]);
            }
            $principalRefresher = new Reference($config['hooks']['principal_refresher'] ?? UserProviderPrincipalRefresher::class);
        }

        // 1.3 (spec 004): `request_id` of tool errors and JSON-RPC `error.data`. The host's CorrelationIdProviderInterface
        // service (an alias it registers) when there is one; otherwise the contract's null provider (no field).
        $container->register(McpRequestCorrelation::class, McpRequestCorrelation::class)->setArguments([
            new Reference(CorrelationIdProviderInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]);

        $container->registerForAutoconfiguration(McpToolInterface::class)->addTag(McpRegistryPass::TOOL_TAG);
        $container->register(DenyingMcpToolAuthorizer::class, DenyingMcpToolAuthorizer::class);
        $container->register(McpToolRegistry::class, McpToolRegistry::class)->setArguments([[], new ServiceLocatorArgument([])]);
        $container->register(McpToolInvoker::class, McpToolInvoker::class)->setArguments([
            new Reference(McpToolRegistry::class),
            new Reference($config['hooks']['authorizer'] ?? DenyingMcpToolAuthorizer::class),
            new Reference($config['hooks']['rate_limiter'] ?? DenyingMcpRateLimiter::class),
            new Reference('event_dispatcher'),
            new Reference('nowo_mcp_kit.clock'),
            $config['limits']['max_result_bytes'],
            $config['limits']['slow_call_ms'],
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            $writeRunner,
            $principalRefresher,
            new Reference(McpRequestCorrelation::class),
        ]);

        $container->registerForAutoconfiguration(McpResourceTemplateInterface::class)->addTag(McpRegistryPass::TEMPLATE_TAG);
        $container->register(McpResourceTemplateRegistry::class, McpResourceTemplateRegistry::class)->setArguments([[], new ServiceLocatorArgument([])]);
        $container->register(McpResourceReader::class, McpResourceReader::class)->setArguments([
            new Reference(McpResourceTemplateRegistry::class),
            new Reference($config['hooks']['authorizer'] ?? DenyingMcpToolAuthorizer::class),
            new Reference('event_dispatcher'),
            $config['limits']['max_result_bytes'],
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]);
        $container->register(McpCursorSigner::class, McpCursorSigner::class)
            ->setArguments(['%kernel.secret%'])
            ->setPublic(true);
        $container->register(McpLimits::class, McpLimits::class)
            ->setArguments([$config['limits']['max_text_chars'], $config['limits']['max_list_rows']])
            ->setPublic(true);

        $container->register(McpDispatcher::class, McpDispatcher::class)->setArguments([
            new Reference(self::SERVER_INFO_ID),
            new Reference(self::OPTIONS_ID),
            new Reference(McpToolInvoker::class),
            new Reference(McpResourceReader::class),
            $config['cache']['discover_ttl_ms'],
            $config['cache']['tools_list_ttl_ms'],
            $config['cache']['templates_list_ttl_ms'],
            $config['cache']['resources_list_ttl_ms'],
        ]);

        $container->register(McpCallContextProvider::class, McpCallContextProvider::class)
            ->setArguments([new Reference('request_stack')])
            ->setPublic(true);

        $container->setDefinition(McpEndpointController::class, (new Definition(McpEndpointController::class))
            ->setArguments([
                new Reference($config['hooks']['authenticator']),
                new Reference($config['hooks']['rate_limiter'] ?? DenyingMcpRateLimiter::class),
                new Reference($config['hooks']['availability'] ?? AlwaysAvailable::class),
                new Reference(McpFirewallGuard::class),
                new Reference(McpDispatcher::class),
                new Reference(self::OPTIONS_ID),
                new Reference('nowo_mcp_kit.clock'),
                new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                new Reference(McpRequestCorrelation::class),
            ])
            ->setPublic(true)
            ->addTag('controller.service_arguments'));
    }

    /**
     * Refuses `write_unit.enabled` without nowo-tech/transaction-doctrine ^1.3 (its write unit port appeared in 1.3.0).
     *
     * @param string $interface the write unit port
     *
     * @throws InvalidConfigurationException when the package is missing
     */
    private function requireWriteUnit(string $interface): void
    {
        if (!interface_exists($interface)) {
            throw new InvalidConfigurationException('nowo_mcp_kit.write_unit.enabled needs nowo-tech/transaction-doctrine ^1.3 and its bundle (composer require nowo-tech/transaction-doctrine).');
        }
    }
}
