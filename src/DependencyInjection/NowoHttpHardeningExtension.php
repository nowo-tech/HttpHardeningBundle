<?php

declare(strict_types=1);

namespace Nowo\HttpHardeningBundle\DependencyInjection;

use LogicException;
use Nowo\HttpHardeningBundle\Command\LintCspNoncesCommand;
use Nowo\HttpHardeningBundle\Csp\CspSourceContributorInterface;
use Nowo\HttpHardeningBundle\Csp\CspSourceProviderInterface;
use Nowo\HttpHardeningBundle\Csp\InlineNonceLinter;
use Nowo\HttpHardeningBundle\DependencyInjection\Compiler\WebProfilerCspHandlerPass;
use Nowo\HttpHardeningBundle\EventSubscriber\AnonymousSessionCookieStripSubscriber;
use Nowo\HttpHardeningBundle\EventSubscriber\CanonicalHostRedirectSubscriber;
use Nowo\HttpHardeningBundle\EventSubscriber\ContentSecurityPolicySubscriber;
use Nowo\HttpHardeningBundle\EventSubscriber\NoStoreSubscriber;
use Nowo\HttpHardeningBundle\EventSubscriber\PublicCacheControlSubscriber;
use Nowo\HttpHardeningBundle\EventSubscriber\RateLimitSubscriber;
use Nowo\HttpHardeningBundle\EventSubscriber\RouteHeadersSubscriber;
use Nowo\HttpHardeningBundle\EventSubscriber\SecurityHeadersSubscriber;
use Nowo\HttpHardeningBundle\EventSubscriber\TenantExistenceMaskSubscriber;
use Nowo\HttpHardeningBundle\Http\SafeInternalRedirect;
use Nowo\HttpHardeningBundle\Http\SafeInternalRedirectInterface;
use Nowo\HttpHardeningBundle\Http\TrustedHostsEnvVarProcessor;
use Nowo\HttpHardeningBundle\RateLimit\PerMinuteRateLimiter;
use Nowo\HttpHardeningBundle\RateLimit\PerMinuteRateLimiterInterface;
use Nowo\HttpHardeningBundle\Security\TenantAccessCheckerInterface;
use Nowo\HttpHardeningBundle\Twig\CspNonceExtension;
use Nowo\HttpHardeningBundle\Twig\SafeUrlExtension;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Twig\Extension\AbstractExtension;

use function is_bool;
use function is_int;
use function is_string;
use function sprintf;

/**
 * @author Héctor Franco Aceituno <hectorfranco@nowo.tech>
 * @copyright 2026 Nowo.tech
 */
final class NowoHttpHardeningExtension extends Extension
{
    /**
     * @param array<int, array<string, mixed>> $configs
     */
    public function load(array $configs, ContainerBuilder $container): void
    {
        $config = $this->processConfiguration(new Configuration(), $configs);
        // Every other boolean ends up in a service argument without a cast, so an environment variable counts.
        self::assertLiteralBooleans([
            'security_headers.enabled' => $config['security_headers']['enabled'],
            'anonymous_session_strip.enabled' => $config['anonymous_session_strip']['enabled'],
            'csp.enabled' => $config['csp']['enabled'],
            'public_cache.enabled' => $config['public_cache']['enabled'],
            'no_store.enabled' => $config['no_store']['enabled'],
            'tenant_existence_mask.enabled' => $config['tenant_existence_mask']['enabled'],
            'canonical_host.enabled' => $config['canonical_host']['enabled'],
            'safe_urls.twig_functions' => $config['safe_urls']['twig_functions'],
            'web_profiler.isolate_csp_handler' => $config['web_profiler']['isolate_csp_handler'],
        ]);
        // Read by the build too, but only when their feature is on.
        self::assertLiteralIntegers(array_filter([
            'tenant_existence_mask.priority' => false !== $config['tenant_existence_mask']['enabled'] ? $config['tenant_existence_mask']['priority'] : null,
            'canonical_host.status_code' => false !== $config['canonical_host']['enabled'] ? $config['canonical_host']['status_code'] : null,
            'rate_limit.priority' => false !== $config['rate_limit']['enabled'] ? $config['rate_limit']['priority'] : null,
        ], static fn (mixed $value): bool => null !== $value));

        $headers = $config['security_headers'];
        if ($headers['enabled']) {
            $definition = new Definition(SecurityHeadersSubscriber::class);
            $definition->setArgument('$xContentTypeOptions', (string) $headers['x_content_type_options']);
            $definition->setArgument('$xFrameOptions', (string) $headers['x_frame_options']);
            $definition->setArgument('$referrerPolicy', (string) $headers['referrer_policy']);
            $definition->setArgument('$permissionsPolicy', (string) $headers['permissions_policy']);
            $definition->setArgument('$crossOriginResourcePolicy', (string) $headers['cross_origin_resource_policy']);
            $definition->setArgument('$hstsEnabled', $headers['hsts_enabled']);
            $definition->setArgument('$hsts', (string) $headers['hsts']);
            $definition->setArgument('$hstsSkipLoopback', $headers['hsts_skip_loopback']);
            $definition->addTag('kernel.event_listener', [
                'event' => 'kernel.response',
                'method' => '__invoke',
                'priority' => -80,
            ]);
            $container->setDefinition(SecurityHeadersSubscriber::class, $definition);
        }

        $strip = $config['anonymous_session_strip'];
        if ($strip['enabled']) {
            $definition = new Definition(AnonymousSessionCookieStripSubscriber::class);
            $definition->setArgument('$tokenStorage', new Reference('security.token_storage', ContainerBuilder::NULL_ON_INVALID_REFERENCE));
            $definition->setArgument('$sessionCookieName', (string) $strip['session_cookie_name']);
            $definition->setArgument('$publicRouteNamePrefixes', array_values($strip['public_route_name_prefixes']));
            $definition->setArgument('$publicRouteNames', array_values($strip['public_route_names']));
            $definition->setArgument('$cacheControl', (string) $strip['cache_control']);
            $definition->addTag('kernel.event_listener', [
                'event' => 'kernel.response',
                'method' => '__invoke',
                'priority' => -1024,
            ]);
            $container->setDefinition(AnonymousSessionCookieStripSubscriber::class, $definition);
        }

        $this->loadCsp($config['csp'], $container);
        $this->loadPublicCache($config['public_cache'], $container);
        $this->loadNoStore($config['no_store'], $container);
        $this->loadRouteHeaders($config['route_headers'], $container);
        $this->loadTenantExistenceMask($config['tenant_existence_mask'], $container);
        $this->loadCanonicalHost($config['canonical_host'], $container);
        $this->loadTrustedHosts($config['trusted_hosts'], $container);
        $this->loadSafeUrls($config['safe_urls'], $container);
        $this->loadRateLimit($config['rate_limit'], $container);

        $container->setParameter(WebProfilerCspHandlerPass::ENABLED_PARAMETER, $config['web_profiler']['isolate_csp_handler']);
    }

    /**
     * @param array<string, mixed> $csp
     */
    private function loadCsp(array $csp, ContainerBuilder $container): void
    {
        $container->registerForAutoconfiguration(CspSourceProviderInterface::class)
            ->addTag(CspSourceProviderInterface::TAG);
        $container->registerForAutoconfiguration(CspSourceContributorInterface::class)
            ->addTag(CspSourceContributorInterface::CONTRIBUTOR_TAG);

        // The linter needs no runtime config: available even while the CSP header is disabled.
        $container->setDefinition(InlineNonceLinter::class, new Definition(InlineNonceLinter::class));
        if ($this->classAvailable(Command::class)) {
            $command = new Definition(LintCspNoncesCommand::class);
            $command->setArgument('$linter', new Reference(InlineNonceLinter::class));
            $command->setArgument('$projectDir', '%kernel.project_dir%');
            $command->addTag('console.command', ['command' => LintCspNoncesCommand::NAME]);
            $container->setDefinition(LintCspNoncesCommand::class, $command);
        }

        if (!$csp['enabled']) {
            return;
        }

        $directives = [];
        $extras = [];
        foreach (array_keys(ContentSecurityPolicySubscriber::DEFAULT_DIRECTIVES) as $directive) {
            $key = Configuration::cspKey($directive);
            $directives[$directive] = array_values(array_map(strval(...), (array) $csp[$key]));
            $extras[$directive] = array_values(array_map(strval(...), (array) $csp[$key.'_extra']));
        }

        $definition = new Definition(ContentSecurityPolicySubscriber::class);
        $definition->setArgument('$kernelDebug', '%kernel.debug%');
        $definition->setArgument('$directives', $directives);
        $definition->setArgument('$extraSources', $extras);
        $definition->setArgument('$sourceProviders', new TaggedIteratorArgument(CspSourceProviderInterface::TAG));
        $definition->setArgument('$excludedPathPrefixes', array_values(array_map(strval(...), (array) $csp['excluded_path_prefixes'])));
        $definition->setArgument('$stampNonces', $csp['stamp_nonces']);
        $definition->setArgument('$debugRelaxations', $csp['debug_relaxations']);
        $definition->setArgument('$reportOnly', $csp['report_only']);
        $definition->setArgument('$nonceFreeStylePathPrefixes', array_values(array_map(strval(...), (array) $csp['nonce_free_style_path_prefixes'])));
        $definition->setArgument('$sourceContributors', new TaggedIteratorArgument(CspSourceContributorInterface::CONTRIBUTOR_TAG));
        $definition->addTag('kernel.event_listener', [
            'event' => 'kernel.request',
            'method' => 'onRequest',
            'priority' => 1024,
        ]);
        $definition->addTag('kernel.event_listener', [
            'event' => 'kernel.response',
            'method' => 'onResponse',
            'priority' => -100,
        ]);
        $container->setDefinition(ContentSecurityPolicySubscriber::class, $definition);

        if ($this->classAvailable(AbstractExtension::class)) {
            $twig = new Definition(CspNonceExtension::class);
            $twig->setArgument('$requestStack', new Reference('request_stack'));
            $twig->addTag('twig.extension');
            $container->setDefinition(CspNonceExtension::class, $twig);
        }
    }

    /**
     * @param array<string, mixed> $cache
     */
    private function loadPublicCache(array $cache, ContainerBuilder $container): void
    {
        if (!$cache['enabled']) {
            return;
        }

        $definition = new Definition(PublicCacheControlSubscriber::class);
        $definition->setArgument('$tokenStorage', new Reference('security.token_storage', ContainerBuilder::NULL_ON_INVALID_REFERENCE));
        $definition->setArgument('$pageRouteNamePrefixes', array_values((array) $cache['page_route_name_prefixes']));
        $definition->setArgument('$pageRouteNames', array_values((array) $cache['page_route_names']));
        $definition->setArgument('$pageCacheControl', (string) $cache['page_cache_control']);
        $definition->setArgument('$fileRouteNames', array_values((array) $cache['file_route_names']));
        $definition->setArgument('$fileCacheControl', (string) $cache['file_cache_control']);
        $definition->setArgument('$sessionCookieName', (string) $cache['session_cookie_name']);
        $definition->setArgument('$rememberMeCookieName', (string) $cache['remember_me_cookie_name']);
        // After the session listener (-1000) and the anonymous session strip (-1024).
        $definition->addTag('kernel.event_listener', [
            'event' => 'kernel.response',
            'method' => '__invoke',
            'priority' => -1100,
        ]);
        $container->setDefinition(PublicCacheControlSubscriber::class, $definition);
    }

    /**
     * @param array<string, mixed> $noStore
     */
    private function loadNoStore(array $noStore, ContainerBuilder $container): void
    {
        if (!$noStore['enabled']) {
            return;
        }

        $definition = new Definition(NoStoreSubscriber::class);
        $definition->setArgument('$pathPatterns', array_values(array_map(strval(...), (array) $noStore['path_patterns'])));
        $definition->setArgument('$routes', array_values(array_map(strval(...), (array) $noStore['routes'])));
        // Last word on caching: after the session listener (-1000), the strip (-1024) and public cache (-1100).
        $definition->addTag('kernel.event_listener', [
            'event' => 'kernel.response',
            'method' => '__invoke',
            'priority' => NoStoreSubscriber::PRIORITY,
        ]);
        $container->setDefinition(NoStoreSubscriber::class, $definition);
    }

    /**
     * @param list<array<string, mixed>> $rules
     */
    private function loadRouteHeaders(array $rules, ContainerBuilder $container): void
    {
        if ([] === $rules) {
            return;
        }

        $normalized = [];
        foreach ($rules as $rule) {
            $match = (array) $rule['match'];
            $normalized[] = [
                'route' => array_values(array_map(strval(...), (array) $match['route'])),
                'route_prefix' => array_values(array_map(strval(...), (array) $match['route_prefix'])),
                'path_prefix' => array_values(array_map(strval(...), (array) $match['path_prefix'])),
                'frame' => null === $rule['frame'] ? null : (string) $rule['frame'],
                'referrer' => null === $rule['referrer'] ? null : (string) $rule['referrer'],
                'robots' => null === $rule['robots'] ? null : (string) $rule['robots'],
                'no_store' => $rule['no_store'],
            ];
        }

        $definition = new Definition(RouteHeadersSubscriber::class);
        $definition->setArgument('$rules', $normalized);
        // After the CSP (-100), the toolbar nonces (-128) and no_store (-1200): the last word on these headers.
        $definition->addTag('kernel.event_listener', [
            'event' => 'kernel.response',
            'method' => '__invoke',
            'priority' => RouteHeadersSubscriber::PRIORITY,
        ]);
        $container->setDefinition(RouteHeadersSubscriber::class, $definition);
    }

    /**
     * @param array<string, mixed> $mask
     */
    private function loadTenantExistenceMask(array $mask, ContainerBuilder $container): void
    {
        if (!$mask['enabled']) {
            return;
        }

        // Unset: the interface alias. TenantAccessCheckerPass switches it to the framework-free
        // TenantAccessQueryInterface when the host registered that port.
        $checker = is_string($mask['access_checker']) && '' !== $mask['access_checker']
            ? $mask['access_checker']
            : TenantAccessCheckerInterface::class;

        $definition = new Definition(TenantExistenceMaskSubscriber::class);
        $definition->setArgument('$tokenStorage', new Reference('security.token_storage', ContainerBuilder::NULL_ON_INVALID_REFERENCE));
        $definition->setArgument('$accessChecker', new Reference($checker));
        $definition->setArgument('$pathPatterns', array_values(array_map(strval(...), (array) $mask['path_patterns'])));
        $definition->setArgument('$eventDispatcher', new Reference('event_dispatcher', ContainerBuilder::NULL_ON_INVALID_REFERENCE));
        // Before the firewall ExceptionListener (priority 1) turns an AccessDeniedException into a 403.
        $definition->addTag('kernel.event_listener', [
            'event' => 'kernel.exception',
            'method' => 'onException',
            'priority' => $mask['priority'],
        ]);
        $container->setDefinition(TenantExistenceMaskSubscriber::class, $definition);
    }

    /**
     * @param array<string, mixed> $trustedHosts
     */
    private function loadTrustedHosts(array $trustedHosts, ContainerBuilder $container): void
    {
        $definition = new Definition(TrustedHostsEnvVarProcessor::class);
        // Bare containers (tests, tools) without the kernel parameters fall back to the strict side.
        $definition->setArgument('$environment', $container->hasParameter('kernel.environment') ? '%kernel.environment%' : 'prod');
        $definition->setArgument('$fallbackEnv', (string) $trustedHosts['fallback_env']);
        $definition->setArgument('$publicUrlEnv', (string) $trustedHosts['public_url_env']);
        $definition->setArgument('$internalHosts', array_values($trustedHosts['internal_hosts']));
        $definition->setArgument('$localEnvironments', array_values($trustedHosts['local_environments']));
        $definition->addTag('container.env_var_processor');
        $container->setDefinition(TrustedHostsEnvVarProcessor::class, $definition);
    }

    /**
     * @param array<string, mixed> $canonical
     */
    private function loadCanonicalHost(array $canonical, ContainerBuilder $container): void
    {
        if (!$canonical['enabled']) {
            return;
        }

        $definition = new Definition(CanonicalHostRedirectSubscriber::class);
        $definition->setArgument('$publicBaseUrl', (string) $canonical['base_url']);
        $definition->setArgument('$statusCode', $canonical['status_code']);
        $definition->addTag('kernel.event_listener', [
            'event' => 'kernel.request',
            'method' => '__invoke',
            'priority' => 2048,
        ]);
        $container->setDefinition(CanonicalHostRedirectSubscriber::class, $definition);
    }

    /**
     * @param array<string, mixed> $safeUrls
     */
    private function loadSafeUrls(array $safeUrls, ContainerBuilder $container): void
    {
        $definition = new Definition(SafeInternalRedirect::class);
        $definition->setArgument('$requestStack', new Reference('request_stack', ContainerBuilder::NULL_ON_INVALID_REFERENCE));
        $container->setDefinition(SafeInternalRedirect::class, $definition);
        $container->setAlias(SafeInternalRedirectInterface::class, SafeInternalRedirect::class);

        if (!$safeUrls['twig_functions'] || !$this->classAvailable(AbstractExtension::class)) {
            return;
        }

        $twig = new Definition(SafeUrlExtension::class);
        $twig->setArgument('$safeInternalRedirect', new Reference(SafeInternalRedirect::class));
        $twig->addTag('twig.extension');
        $container->setDefinition(SafeUrlExtension::class, $twig);
    }

    /**
     * The PerMinuteRateLimiter service (whenever symfony/rate-limiter is installed) and, when enabled, the
     * kernel.request subscriber answering 429 on the configured rules.
     *
     * @param array<string, mixed> $rateLimit
     */
    private function loadRateLimit(array $rateLimit, ContainerBuilder $container): void
    {
        // The test suite always has symfony/rate-limiter.
        // @codeCoverageIgnoreStart
        if (!$this->classAvailable(RateLimiterFactory::class)) {
            if (false !== $rateLimit['enabled']) {
                throw new LogicException('nowo_http_hardening.rate_limit.enabled requires symfony/rate-limiter (composer require symfony/rate-limiter).');
            }

            return;
        }
        // @codeCoverageIgnoreEnd

        $limiter = new Definition(PerMinuteRateLimiter::class);
        $limiter->setArgument('$cache', new Reference((string) $rateLimit['cache_pool']));
        $container->setDefinition(PerMinuteRateLimiter::class, $limiter);
        $container->setAlias(PerMinuteRateLimiterInterface::class, PerMinuteRateLimiter::class);

        // An environment variable is only known at run time: the subscriber is registered and reads it there.
        if (false === $rateLimit['enabled']) {
            return;
        }

        $rules = [];
        $providers = [];
        foreach ((array) $rateLimit['rules'] as $name => $rule) {
            $rules[(string) $name] = [
                'path_prefixes' => array_values(array_map(strval(...), (array) $rule['path_prefixes'])),
                'path_patterns' => array_values(array_map(strval(...), (array) $rule['path_patterns'])),
                'methods' => array_values(array_map(strval(...), (array) $rule['methods'])),
                'limit_per_minute' => $rule['limit_per_minute'],
            ];
            if (is_string($rule['limit_provider']) && '' !== $rule['limit_provider']) {
                $providers[(string) $name] = new Reference($rule['limit_provider']);
            }
        }

        $definition = new Definition(RateLimitSubscriber::class);
        $definition->setArgument('$limiter', new Reference(PerMinuteRateLimiterInterface::class));
        $definition->setArgument('$rules', $rules);
        $definition->setArgument('$limitProviders', $providers);
        $definition->setArgument('$eventDispatcher', new Reference('event_dispatcher', ContainerBuilder::NULL_ON_INVALID_REFERENCE));
        $definition->setArgument('$enabled', $rateLimit['enabled']);
        $definition->addTag('kernel.event_listener', [
            'event' => 'kernel.request',
            'method' => '__invoke',
            'priority' => $rateLimit['priority'],
        ]);
        $container->setDefinition(RateLimitSubscriber::class, $definition);
    }

    /**
     * Refuses an environment placeholder in a switch that decides what is registered: while the container is built the
     * placeholder is a non-empty string, never the value of the variable. Not a `validate()` rule of the tree: Symfony
     * skips those for placeholders.
     *
     * @param array<string, mixed> $switches path below the root key => processed value
     *
     * @throws InvalidConfigurationException
     */
    private static function assertLiteralBooleans(array $switches): void
    {
        foreach ($switches as $path => $value) {
            if (!is_bool($value)) {
                throw new InvalidConfigurationException(sprintf('"%s.%s" must be a literal true or false (or a %%parameter%% that holds one): it is read while the container is built, so an environment variable such as "%%env(bool:NAME)%%" cannot change it. To set it per environment, use when@<env> or config/packages/<env>/.', Configuration::ALIAS, $path));
            }
        }
    }

    /**
     * The same for numbers: an environment placeholder would count as 0, and Symfony skips the range rules of the tree.
     *
     * @param array<string, mixed> $numbers path below the root key => processed value
     *
     * @throws InvalidConfigurationException
     */
    private static function assertLiteralIntegers(array $numbers): void
    {
        foreach ($numbers as $path => $value) {
            if (!is_int($value)) {
                throw new InvalidConfigurationException(sprintf('"%s.%s" must be a literal integer (or a %%parameter%% that holds one), not an environment variable such as "%%env(int:NAME)%%": it is checked and used while the container is built. To set it per environment, use when@<env> or config/packages/<env>/.', Configuration::ALIAS, $path));
            }
        }
    }

    /**
     * Optional integrations (symfony/console, twig/twig) are only wired when installed.
     */
    private function classAvailable(string $class): bool
    {
        return class_exists($class);
    }

    public function getAlias(): string
    {
        return Configuration::ALIAS;
    }
}
