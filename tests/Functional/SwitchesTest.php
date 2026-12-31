<?php

declare(strict_types=1);

namespace Nowo\HttpHardeningBundle\Tests\Functional;

use Nowo\HttpHardeningBundle\Tests\Functional\App\SwitchesKernel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

/**
 * Switches with `when@<env>` overrides on a real kernel, compiled and dumped with debug off: only the value that is
 * left after the merge counts.
 */
final class SwitchesTest extends TestCase
{
    private const POLICY = 'Content-Security-Policy';

    protected function tearDown(): void
    {
        self::setVariable(null);
    }

    public function testALiteralReplacesTheVariable(): void
    {
        self::setVariable('0');
        self::assertSame([self::POLICY], $this->policies('literal_overrides_variable', 'on'));
        self::setVariable('1');
        self::assertSame([self::POLICY.'-Report-Only'], $this->policies('literal_overrides_variable', 'on', false), 'same dump');
        self::assertSame([], $this->policies('literal_overrides_variable', 'off'));
        self::assertSame([self::POLICY], $this->policies('variable_overrides_literal', 'other'));
    }

    public function testAVariableThatIsNotReplacedStopsTheBuild(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('"nowo_http_hardening.csp.enabled" must be a literal true or false');
        $this->policies('literal_overrides_variable', 'other');
    }

    public function testAVariableThatReplacesTheLiteralStopsTheBuild(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('"nowo_http_hardening.csp.enabled" must be a literal true or false');
        $this->policies('variable_overrides_literal', 'variable');
    }

    /**
     * @return list<string> names of the policy headers of the home page
     */
    private function policies(string $file, string $environment, bool $build = true): array
    {
        $kernel = new SwitchesKernel($file, $environment);
        if ($build) {
            (new Filesystem())->remove($kernel->getCacheDir());
        }
        try {
            $headers = $kernel->handle(Request::create('/'))->headers;
        } finally {
            $kernel->shutdown();
        }

        return array_values(array_filter([self::POLICY, self::POLICY.'-Report-Only'], $headers->has(...)));
    }

    private static function setVariable(?string $value): void
    {
        $_ENV['NOWO_TEST_SWITCH'] = $value; // @phpstan-ignore frankenphp.worker.noEnvMutation
    }
}
