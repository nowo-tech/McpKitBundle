<?php

declare(strict_types=1);

namespace Nowo\McpKitBundle\Tests\Integration\Kernel;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

/**
 * `firewall_check` written as `%env(...)%` on a real kernel: the build says that it takes a literal.
 */
final class EnvSwitchesTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{string, bool, string}>
     */
    public static function variables(): iterable
    {
        yield 'variable, debug off' => ['%env(bool:NOWO_TEST_SWITCH)%', false, '0'];
        yield 'variable, debug on' => ['%env(bool:NOWO_TEST_SWITCH)%', true, '0'];
        yield 'variable at 1' => ['%env(bool:NOWO_TEST_SWITCH)%', false, '1'];
        yield 'variable with a default' => ['%env(bool:default::NOWO_TEST_SWITCH)%', false, ''];
        yield 'parameter that holds a variable' => ['%app.switch%', false, '0'];
    }

    #[Test]
    #[DataProvider('variables')]
    public function theFirewallCheckRefusesAVariable(string $value, bool $debug, string $variable): void
    {
        self::setVariable($variable);

        try {
            $this->expectException(InvalidConfigurationException::class);
            $this->expectExceptionMessage('"nowo_mcp_kit.firewall_check" must be a literal true or false');
            $this->bootKernel(['firewall_check' => $value], debug: $debug, parameters: ['app.switch' => '%env(bool:NOWO_TEST_SWITCH)%']);
        } finally {
            self::setVariable(null);
        }
    }

    #[Test]
    public function aParameterThatHoldsALiteralWorks(): void
    {
        $kernel = $this->bootKernel(['firewall_check' => '%app.switch%'], parameters: ['app.switch' => true]);
        self::assertSame(200, $this->modern($kernel, 'server/discover')->getStatusCode());

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('firewall_check: false is for tests only');
        $this->bootKernel(['firewall_check' => '%app.switch%'], parameters: ['app.switch' => false]);
    }

    private static function setVariable(?string $value): void
    {
        $_ENV['NOWO_TEST_SWITCH'] = $value; // @phpstan-ignore frankenphp.worker.noEnvMutation
    }
}
