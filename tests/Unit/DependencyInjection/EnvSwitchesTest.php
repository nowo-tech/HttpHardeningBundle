<?php

declare(strict_types=1);

namespace Nowo\HttpHardeningBundle\Tests\Unit\DependencyInjection;

use Nowo\HttpHardeningBundle\DependencyInjection\NowoHttpHardeningExtension;
use Nowo\HttpHardeningBundle\EventSubscriber\AnonymousSessionCookieStripSubscriber;
use Nowo\HttpHardeningBundle\EventSubscriber\CanonicalHostRedirectSubscriber;
use Nowo\HttpHardeningBundle\EventSubscriber\ContentSecurityPolicySubscriber;
use Nowo\HttpHardeningBundle\EventSubscriber\NoStoreSubscriber;
use Nowo\HttpHardeningBundle\EventSubscriber\PublicCacheControlSubscriber;
use Nowo\HttpHardeningBundle\EventSubscriber\RateLimitSubscriber;
use Nowo\HttpHardeningBundle\EventSubscriber\RouteHeadersSubscriber;
use Nowo\HttpHardeningBundle\EventSubscriber\SecurityHeadersSubscriber;
use Nowo\HttpHardeningBundle\EventSubscriber\TenantExistenceMaskSubscriber;
use Nowo\HttpHardeningBundle\NowoHttpHardeningBundle;
use Nowo\HttpHardeningBundle\Twig\SafeUrlExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Exception\EnvNotFoundException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

use function array_column;
use function uniqid;

/**
 * Switches written as `%env(bool:X)%`: the container is compiled and dumped ONCE, then run with the variable at 0
 * and at 1. The value counts at run time, or the build says that the switch takes a literal.
 */
final class EnvSwitchesTest extends TestCase
{
    private const ENV = 'NOWO_TEST_SWITCH';

    private const PLACEHOLDER = '%env(bool:NOWO_TEST_SWITCH)%';

    protected function tearDown(): void
    {
        self::setVariable(null);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, class-string, string, string|null, string|null}>
     */
    public static function responseSwitches(): iterable
    {
        yield 'csp.report_only, enforced header' => [['csp' => ['enabled' => true, 'report_only' => self::PLACEHOLDER]], ContentSecurityPolicySubscriber::class, 'Content-Security-Policy', 'set', null];
        yield 'csp.report_only, report-only header' => [['csp' => ['enabled' => true, 'report_only' => self::PLACEHOLDER]], ContentSecurityPolicySubscriber::class, 'Content-Security-Policy-Report-Only', null, 'set'];
        yield 'security_headers.hsts_enabled' => [['security_headers' => ['hsts_enabled' => self::PLACEHOLDER, 'hsts_skip_loopback' => false]], SecurityHeadersSubscriber::class, 'Strict-Transport-Security', null, 'set'];
        yield 'security_headers.hsts_skip_loopback' => [['security_headers' => ['hsts_skip_loopback' => self::PLACEHOLDER]], SecurityHeadersSubscriber::class, 'Strict-Transport-Security', 'set', null];
    }

    /**
     * @param array<string, mixed> $config
     * @param class-string         $service
     */
    #[DataProvider('responseSwitches')]
    public function testAnEnvSwitchCountsAtRunTime(array $config, string $service, string $header, ?string $off, ?string $on): void
    {
        $class = $this->dump($config, $service);

        self::assertSame($off, $this->respond($class, $service)->headers->has($header) ? 'set' : null, 'variable at 0');
        self::setVariable('1');
        self::assertSame($on, $this->respond($class, $service)->headers->has($header) ? 'set' : null, 'variable at 1');
    }

    public function testStampNoncesFromTheEnvironment(): void
    {
        $class = $this->dump(['csp' => ['enabled' => true, 'stamp_nonces' => self::PLACEHOLDER]], ContentSecurityPolicySubscriber::class);

        self::assertStringNotContainsString('nonce=', (string) $this->respond($class, ContentSecurityPolicySubscriber::class)->getContent());
        self::setVariable('1');
        self::assertStringContainsString('nonce=', (string) $this->respond($class, ContentSecurityPolicySubscriber::class)->getContent());
    }

    public function testDebugRelaxationsFromTheEnvironment(): void
    {
        $class = $this->dump(['csp' => ['enabled' => true, 'debug_relaxations' => self::PLACEHOLDER]], ContentSecurityPolicySubscriber::class, true);

        self::assertStringNotContainsString("'unsafe-eval'", (string) $this->respond($class, ContentSecurityPolicySubscriber::class)->headers->get('Content-Security-Policy'));
        self::setVariable('1');
        self::assertStringContainsString("'unsafe-eval'", (string) $this->respond($class, ContentSecurityPolicySubscriber::class)->headers->get('Content-Security-Policy'));
    }

    public function testRouteHeadersNoStoreFromTheEnvironment(): void
    {
        $class = $this->dump(['route_headers' => [['match' => ['path_prefix' => '/login'], 'robots' => 'noindex', 'no_store' => self::PLACEHOLDER]]], RouteHeadersSubscriber::class);

        self::assertStringNotContainsString('no-store', (string) $this->respond($class, RouteHeadersSubscriber::class)->headers->get('Cache-Control'));
        self::setVariable('1');
        self::assertStringContainsString('no-store', (string) $this->respond($class, RouteHeadersSubscriber::class)->headers->get('Cache-Control'));
    }

    public function testRateLimitFromTheEnvironment(): void
    {
        $class = $this->dump(['rate_limit' => ['enabled' => self::PLACEHOLDER, 'rules' => ['login' => ['path_prefixes' => ['/login'], 'limit_per_minute' => 1]]]], RateLimitSubscriber::class);

        self::assertSame([null, null], $this->requestTwice($class));
        self::setVariable('1');
        self::assertSame([null, Response::HTTP_TOO_MANY_REQUESTS], $this->requestTwice($class));
    }

    public function testRateLimitLiteralsKeepTheirWiring(): void
    {
        $rules = ['login' => ['path_prefixes' => ['/login'], 'limit_per_minute' => 1]];

        self::assertFalse($this->compile(['rate_limit' => ['enabled' => false, 'rules' => $rules]])->hasDefinition(RateLimitSubscriber::class));
        self::assertSame([null, Response::HTTP_TOO_MANY_REQUESTS], $this->requestTwice($this->dump(['rate_limit' => ['enabled' => true, 'rules' => $rules]], RateLimitSubscriber::class)));
    }

    public function testRateLimitNumberFromTheEnvironment(): void
    {
        $class = $this->dump(['rate_limit' => ['enabled' => true, 'rules' => ['login' => ['path_prefixes' => ['/login'], 'limit_per_minute' => '%env(int:NOWO_TEST_SWITCH)%']]]], RateLimitSubscriber::class);

        self::assertSame([null, null], $this->requestTwice($class), 'A limit of 0 turns the rule off.');
        self::setVariable('1');
        self::assertSame([null, Response::HTTP_TOO_MANY_REQUESTS], $this->requestTwice($class));
    }

    public function testRateLimitFromTheEnvironmentNeedsRules(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('rate_limit.enabled requires at least one rules entry.');
        $this->compile(['rate_limit' => ['enabled' => self::PLACEHOLDER]]);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string, class-string|null}>
     */
    public static function literalSwitches(): iterable
    {
        yield 'security_headers.enabled' => ['security_headers', [], 'enabled', SecurityHeadersSubscriber::class];
        yield 'anonymous_session_strip.enabled' => ['anonymous_session_strip', [], 'enabled', AnonymousSessionCookieStripSubscriber::class];
        yield 'csp.enabled' => ['csp', [], 'enabled', ContentSecurityPolicySubscriber::class];
        yield 'public_cache.enabled' => ['public_cache', [], 'enabled', PublicCacheControlSubscriber::class];
        yield 'no_store.enabled' => ['no_store', [], 'enabled', NoStoreSubscriber::class];
        yield 'tenant_existence_mask.enabled' => ['tenant_existence_mask', ['path_patterns' => ['#^/p/([^/]+)#'], 'access_checker' => 'request_stack'], 'enabled', TenantExistenceMaskSubscriber::class];
        yield 'canonical_host.enabled' => ['canonical_host', ['base_url' => 'https://example.com'], 'enabled', CanonicalHostRedirectSubscriber::class];
        yield 'safe_urls.twig_functions' => ['safe_urls', [], 'twig_functions', SafeUrlExtension::class];
        yield 'web_profiler.isolate_csp_handler' => ['web_profiler', [], 'isolate_csp_handler', null];
    }

    /**
     * @param array<string, mixed> $options
     * @param class-string|null    $service registered only with `true` (null: the switch registers no service)
     */
    #[DataProvider('literalSwitches')]
    public function testASwitchReadByTheBuildTakesALiteral(string $section, array $options, string $switch, ?string $service): void
    {
        foreach ([true, false] as $literal) {
            $container = $this->compile([$section => [$switch => $literal] + $options]);
            self::assertSame(null !== $service && $literal, null !== $service && $container->hasDefinition($service));
        }

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('"nowo_http_hardening.'.$section.'.'.$switch.'" must be a literal true or false');
        $this->compile([$section => [$switch => self::PLACEHOLDER] + $options]);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string, int, class-string}>
     */
    public static function literalNumbers(): iterable
    {
        yield 'tenant_existence_mask.priority' => ['tenant_existence_mask', ['path_patterns' => ['#^/p/([^/]+)#'], 'access_checker' => 'request_stack'], 'priority', 20, TenantExistenceMaskSubscriber::class];
        yield 'canonical_host.status_code' => ['canonical_host', ['base_url' => 'https://example.com'], 'status_code', 308, CanonicalHostRedirectSubscriber::class];
        yield 'rate_limit.priority' => ['rate_limit', ['rules' => ['login' => ['path_prefixes' => ['/login'], 'limit_per_minute' => 1]]], 'priority', 40, RateLimitSubscriber::class];
    }

    /**
     * @param array<string, mixed> $options
     * @param class-string         $service
     */
    #[DataProvider('literalNumbers')]
    public function testANumberReadByTheBuildTakesALiteral(string $section, array $options, string $key, int $literal, string $service): void
    {
        $definition = $this->compile([$section => ['enabled' => true, $key => $literal] + $options])->getDefinition($service);
        self::assertContains($literal, [...$definition->getArguments(), ...array_column($definition->getTag('kernel.event_listener'), 'priority')]);
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('"nowo_http_hardening.'.$section.'.'.$key.'" must be a literal integer');
        $this->compile([$section => ['enabled' => true, $key => '%env(int:NOWO_TEST_SWITCH)%'] + $options]);
    }

    public function testAPriorityWithoutEffectIsNotRefused(): void
    {
        $container = $this->compile([
            'tenant_existence_mask' => ['enabled' => false, 'priority' => '%env(int:NOWO_TEST_SWITCH)%'],
            'rate_limit' => ['enabled' => false, 'priority' => '%env(int:NOWO_TEST_SWITCH)%'],
        ]);

        self::assertFalse($container->hasDefinition(TenantExistenceMaskSubscriber::class));
        self::assertFalse($container->hasDefinition(RateLimitSubscriber::class));
    }

    public function testAParameterThatHoldsALiteralCounts(): void
    {
        self::assertTrue($this->compile(['csp' => ['enabled' => '%app.on%']])->hasDefinition(ContentSecurityPolicySubscriber::class));
    }

    /**
     * `%app.switch%` holds `%env(bool:…)%`: the same as writing the variable in the key.
     */
    public function testAParameterThatHoldsAVariableCountsAsTheVariable(): void
    {
        $class = $this->dump(['csp' => ['enabled' => true, 'report_only' => '%app.switch%']], ContentSecurityPolicySubscriber::class);
        self::assertTrue($this->respond($class, ContentSecurityPolicySubscriber::class)->headers->has('Content-Security-Policy'));
        self::setVariable('1');
        self::assertTrue($this->respond($class, ContentSecurityPolicySubscriber::class)->headers->has('Content-Security-Policy-Report-Only'));

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('"nowo_http_hardening.csp.enabled" must be a literal true or false');
        $this->compile(['csp' => ['enabled' => '%app.switch%']]);
    }

    public function testAnUndefinedVariableFailsWhenTheListenerIsBuilt(): void
    {
        $class = $this->dump(['csp' => ['enabled' => true, 'report_only' => self::PLACEHOLDER]], ContentSecurityPolicySubscriber::class);
        self::setVariable(null);

        $this->expectException(EnvNotFoundException::class);
        $this->respond($class, ContentSecurityPolicySubscriber::class);
    }

    public function testUnrecognisedTextInAVariableCountsAsFalse(): void
    {
        $class = $this->dump(['security_headers' => ['hsts_enabled' => self::PLACEHOLDER, 'hsts_skip_loopback' => false]], SecurityHeadersSubscriber::class);
        self::setVariable('ture');

        self::assertFalse($this->respond($class, SecurityHeadersSubscriber::class)->headers->has('Strict-Transport-Security'));
    }

    public function testANegativeLimitFromTheEnvironmentTurnsTheRuleOff(): void
    {
        $class = $this->dump(['rate_limit' => ['enabled' => true, 'rules' => ['login' => ['path_prefixes' => ['/login'], 'limit_per_minute' => '%env(int:NOWO_TEST_SWITCH)%']]]], RateLimitSubscriber::class);
        self::setVariable('-1');

        self::assertSame([null, null], $this->requestTwice($class));
    }

    /**
     * The form documented in USAGE.md, with the variable used by this option only (Symfony refuses to dump a container
     * that holds an environment variable nothing uses).
     */
    public function testReportOnlyAsDocumentedDumpsOnItsOwn(): void
    {
        $container = $this->compile(['csp' => ['enabled' => true, 'report_only' => self::PLACEHOLDER]], ContentSecurityPolicySubscriber::class, shared: false);

        self::assertStringContainsString("getEnv('bool:NOWO_TEST_SWITCH')", $this->code($container));
    }

    /**
     * @param array<string, mixed> $config
     * @param class-string|null    $public
     */
    private function compile(array $config, ?string $public = null, bool $debug = false, bool $shared = true): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', $debug);
        $container->setParameter('kernel.environment', 'prod');
        $container->setParameter('kernel.project_dir', __DIR__);
        if ($shared) {
            // The same expression used by the host application: without a second use, Symfony's dumper stops on a
            // variable that a cast dropped; with one, the build goes through.
            $container->setParameter('app.switch', self::PLACEHOLDER);
            $container->setParameter('app.number', '%env(int:NOWO_TEST_SWITCH)%');
        }
        $container->setParameter('app.on', true);
        $container->register('request_stack', RequestStack::class);
        $container->register('cache.app', ArrayAdapter::class);
        $container->registerExtension(new NowoHttpHardeningExtension());
        (new NowoHttpHardeningBundle())->build($container);
        $container->loadFromExtension('nowo_http_hardening', $config);
        $container->getCompilerPassConfig()->setRemovingPasses([]);
        $container->compile();
        if (null !== $public) {
            $container->getDefinition($public)->setPublic(true);
        }

        return $container;
    }

    /**
     * @param array<string, mixed> $config
     * @param class-string         $service
     *
     * @return class-string<Container>
     */
    private function dump(array $config, string $service, bool $debug = false): string
    {
        /** @var class-string<Container> $class */
        $class = uniqid('NowoEnvSwitches');
        eval('?>'.$this->code($this->compile($config, $service, $debug), $class));
        self::setVariable('0');

        return $class;
    }

    private static function setVariable(?string $value): void
    {
        $_ENV[self::ENV] = $value; // @phpstan-ignore frankenphp.worker.noEnvMutation
    }

    private function code(ContainerBuilder $container, string $class = 'NowoEnvSwitches'): string
    {
        $code = (new PhpDumper($container))->dump(['class' => $class]);
        self::assertIsString($code);

        return $code;
    }

    /**
     * @param class-string<Container> $class
     * @param class-string            $service
     */
    private function respond(string $class, string $service): Response
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('https://localhost/login');
        $request->attributes->set(ContentSecurityPolicySubscriber::REQUEST_ATTRIBUTE_NONCE, 'abc');
        $response = new Response('<html><script>1</script></html>', 200, ['Content-Type' => 'text/html']);
        $subscriber = (new $class())->get($service);
        self::assertIsCallable($subscriber);
        $subscriber(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));

        return $response;
    }

    /**
     * @param class-string<Container> $class
     *
     * @return list<int|null>
     */
    private function requestTwice(string $class): array
    {
        $subscriber = (new $class())->get(RateLimitSubscriber::class);
        self::assertIsCallable($subscriber);
        $statuses = [];
        for ($i = 0; $i < 2; ++$i) {
            $event = new RequestEvent($this->createStub(HttpKernelInterface::class), Request::create('/login'), HttpKernelInterface::MAIN_REQUEST);
            $subscriber($event);
            $statuses[] = $event->getResponse()?->getStatusCode();
        }

        return $statuses;
    }
}
