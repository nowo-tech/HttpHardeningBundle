# Upgrading

## Table of contents

- [Unreleased](#unreleased)
- [To 1.10.1](#to-1101)
- [To 1.10.0](#to-1100)
  - [Deprecations (removed in 2.0)](#deprecations-removed-in-20)
  - [Migration](#migration)
- [To 1.9.0](#to-190)
- [To 1.8.0](#to-180)
- [To 1.7.2](#to-172)
- [To 1.7.1](#to-171)
- [To 1.7.0](#to-170)
- [To 1.6.0](#to-160)
- [From 1.4.0 to 1.5.0](#from-140-to-150)
- [From 1.3.0 to 1.4.0](#from-130-to-140)
- [From 1.2.0 to 1.3.0](#from-120-to-130)
- [From 1.1.x to 1.2.0](#from-11x-to-120)
- [From 1.0.x to 1.1.0](#from-10x-to-110)
- [From 1.0.3 to 1.0.4](#from-103-to-104)
- [From 1.0.2 to 1.0.3](#from-102-to-103)
- [From 1.0.1 to 1.0.2](#from-101-to-102)
- [From 1.0.0 to 1.0.1](#from-100-to-101)
- [First install](#first-install)

## Unreleased

Nothing to do when every switch of `nowo_http_hardening` is a literal `true` or `false`. Look for `%env(` in your
configuration of the bundle:

- **`csp.report_only`, `csp.stamp_nonces`, `csp.debug_relaxations`, `security_headers.hsts_enabled`,
  `security_headers.hsts_skip_loopback`, `route_headers[].no_store`, `rate_limit.enabled`:** the variable now decides.
  Check its value in each environment before you deploy. With `CSP_REPORT_ONLY=0` the policy is enforced
  (`Content-Security-Policy` instead of `Content-Security-Policy-Report-Only`), with `rate_limit.enabled` at 1 the rules
  start to answer 429, and a header switch at 0 stops that header. `rate_limit.enabled` as an environment variable also
  needs at least one rule and `symfony/rate-limiter`, whatever the variable says.
- **`rate_limit.rules.<name>.limit_per_minute`** as `%env(int:NAME)%`: the number in the variable now applies.
- **`security_headers.enabled`, `anonymous_session_strip.enabled`, `csp.enabled`, `public_cache.enabled`,
  `no_store.enabled`, `tenant_existence_mask.enabled`, `canonical_host.enabled`, `safe_urls.twig_functions`,
  `web_profiler.isolate_csp_handler`:** the build stops with `"nowo_http_hardening.csp.enabled" must be a literal true or
  false`. Until now these switches counted as `true` whatever the variable said. Write the value you want, per
  environment if needed:

```yaml
nowo_http_hardening:
    csp:
        enabled: true

when@dev:
    nowo_http_hardening:
        csp:
            enabled: false
```

## To 1.10.1

From **1.10.0**:

```bash
composer update nowo-tech/http-hardening-bundle
```

## To 1.10.0

From **1.9.0**:

```bash
composer update nowo-tech/http-hardening-bundle
```

Target: **1.10.0**. From **1.9.0**: `composer update nowo-tech/http-hardening-bundle`. No breaking change: hosts on the
old ports keep working; the new ports are opt-in.

### Deprecations (removed in 2.0)

| Deprecated (1.10.0) | Replacement |
|---------------------|-------------|
| `Security\TenantAccessCheckerInterface::hasAnyAccess(UserInterface $user, string $tenantId)` | `Security\TenantAccessQueryInterface::hasAnyAccess(UserRef $user, string $tenantId)` |
| `RateLimit\RateLimitProviderInterface::limitPerMinute(string $rule, Request $request)` | `RateLimit\RuleLimitProviderInterface::limitPerMinute(string $rule, HttpRequestInfo $request)` |
| `Csp\CspSourceProviderInterface::getSources(Request $request)` (tag `nowo_http_hardening.csp_source_provider`) | `Csp\CspSourceContributorInterface::getSources(HttpRequestInfo $request)` (tag `nowo_http_hardening.csp_source_contributor`, autoconfigured) |

Each host service still implementing only an old port triggers one deprecation when the container is built
(`nowo-tech/http-hardening-bundle 1.10.0: Service "…" implements "…", which is removed in 2.0`).

### Migration

1. **Tenant checker.** Change the interface and the user type; read the identifier (and roles, if your rule uses an
   admin override role) from the `UserRef`:

   ```php
   // before
   public function hasAnyAccess(UserInterface $user, string $tenantId): bool
   {
       return $this->memberships->hasAny($user->getUserIdentifier(), strtolower($tenantId));
   }

   // after (implements TenantAccessQueryInterface)
   public function hasAnyAccess(UserRef $user, string $tenantId): bool
   {
       return $this->memberships->hasAny($user->identifier, strtolower($tenantId));
   }
   ```

   `UserRef::$roles` are the user's own roles (`UserInterface::getRoles()`), not the role-hierarchy expansion. If your
   old checker needed the user entity (`$user instanceof User`), load it by identifier in the adapter. Keep returning
   `false` for unknown or malformed ids. With `access_checker` unset, the bundle now picks the
   `TenantAccessQueryInterface` alias first; an explicit `access_checker` service id is used as configured.
   During the migration a class may implement both interfaces: the new one is called.
2. **Rate-limit provider.** Change the interface and read what you need from `HttpRequestInfo` (`routerPath`,
   `pathInfo`, `method`, `clientIp`, `host`, `routeName`, `routeParams`). The rule's `limit_provider` service id stays
   the same.
3. **CSP sources.** Implement `CspSourceContributorInterface` instead of `CspSourceProviderInterface`; with
   autoconfiguration nothing else changes. The constant is `CONTRIBUTOR_TAG` (not `TAG`), so a class may implement
   both during the migration.
4. **Optional:** type-hint `PerMinuteRateLimiterInterface` / `SafeInternalRedirectInterface` instead of the classes;
   `PerMinuteRateLimiterInterface::attempt()` returns a framework-free `RateLimitDecision` (`consume()` and its
   `RateLimit` stay on the class).
5. **Optional:** listen to `TenantExistenceMaskedEvent` / `RateLimitExceededEvent` for security logs.

## To 1.9.0

From **1.8.0**:

```bash
composer update nowo-tech/http-hardening-bundle
```

No breaking changes; the new `route_headers` list is empty by default. A host subscriber that rewrites
`frame-ancestors` / `X-Frame-Options` / `Referrer-Policy` / `X-Robots-Tag` for some routes can be replaced by a
`route_headers` entry (see [USAGE](USAGE.md#headers-per-route)).

`no_store.path_patterns` are now also tried on the percent-decoded path the router matches, so a percent-encoded URL
of a protected page gets `no-store` too. Patterns that matched before still match; no change is needed.

`rate_limit.rules.*.path_prefixes` / `path_patterns` are now also tried on the percent-decoded path the router matches,
so `/%6Cogin` is throttled by the `/login` rule (and shares its bucket). `tenant_existence_mask.path_patterns` are tried
on the decoded path first, so an encoded tenant URL gets the masked 404; the tenant id passed to
`TenantAccessCheckerInterface::hasAnyAccess()` is then the decoded one (what the route receives). Rules and patterns
that matched before still match; no change is needed. Review a `path_patterns` entry with a negative lookahead: an
encoded spelling of the excluded path may now be throttled too (matching more only throttles more).

A `rate_limit` rule whose `methods` list `GET` now also throttles `HEAD` requests (same bucket), like the router
sends them to the `GET` controller. Listing `HEAD` explicitly is no longer needed; nothing else changes.

`route_headers[].robots` must not contain any control character (tab, NUL, DEL… as well as CR / LF): such a value now
fails the container build. A `frame` rule now also rewrites each policy of a comma-joined `Content-Security-Policy`
value.

## To 1.8.0

From **1.7.2**:

```bash
composer update nowo-tech/http-hardening-bundle
```

## To 1.7.2

From **1.7.1**:

```bash
composer update nowo-tech/http-hardening-bundle
```

## To 1.7.1

From **1.7.0**:

```bash
composer update nowo-tech/http-hardening-bundle
```

## To 1.7.0

No breaking changes; the new `tenant_existence_mask` section is off by default.

```bash
composer update nowo-tech/http-hardening-bundle
```

If the host has its own `kernel.exception` listener that turns a 403 on tenant URLs into a 404 for users without access, replace it:

1. Implement `Nowo\HttpHardeningBundle\Security\TenantAccessCheckerInterface` (`hasAnyAccess(UserInterface $user, string $tenantId): bool`, `true` for any relationship that reveals the tenant). With autowiring and a single implementation, nothing else is needed; otherwise set `access_checker` to its service id.
2. Move the path regex to config (the tenant id in a `tenant` named group or the first capture group):

   ```yaml
   nowo_http_hardening:
       tenant_existence_mask:
           enabled: true
           path_patterns:
               - '#^/projects/(?<tenant>[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12})(?:/|$)#'
   ```

3. Delete the host listener and its unit test; keep the functional test that compares an existing and an unknown tenant (it now covers the bundle wiring).

## To 1.6.0

- Optional: replace `%env(default::SYMFONY_TRUSTED_HOSTS)%` (or a host env var processor) with `%env(nowo_trusted_hosts:SYMFONY_TRUSTED_HOSTS)%` and set `nowo_http_hardening.trusted_hosts.internal_hosts` — see CONFIGURATION.md § trusted_hosts.

## From 1.4.0 to 1.5.0

No breaking changes.

```bash
composer update nowo-tech/http-hardening-bundle
```

- **Web Profiler CSP handler (dev only).** The bundle now makes `web_profiler.csp.handler` non-shared (`web_profiler.isolate_csp_handler`, default `true`). Delete a host override like this one (in `config/packages/web_profiler.yaml` or `config/services.yaml`, `when@dev`):

  ```yaml
  web_profiler.csp.handler:
      class: Symfony\Bundle\WebProfilerBundle\Csp\ContentSecurityPolicyHandler
      shared: false
      arguments:
          - !service { class: Symfony\Bundle\WebProfilerBundle\Csp\NonceGenerator }
  ```

  Keeping it is harmless (same result). Prod containers have no profiler, so nothing changes there. Opt out with `web_profiler: { isolate_csp_handler: false }`.

- **Bounded request body.** If the host has its own capped body reader, replace it with `Nowo\HttpHardeningBundle\Http\BoundedRequestBody`. A helper that returned `null` on oversize maps to `BoundedRequestBody::tryRead($request, $maxBytes)`; `read()` throws `RequestBodyTooLargeException` (413) instead.

## From 1.3.0 to 1.4.0

No breaking changes; the new `no_store` section is off by default.

```bash
composer update nowo-tech/http-hardening-bundle
```

If the host has its own response listener that forces `no-store` on sensitive pages, move its pattern to config and delete the listener:

```yaml
nowo_http_hardening:
    no_store:
        enabled: true
        path_patterns:
            - '#^(?:/(?:admin|settings|account)(?:/|$)|/projects/[^/]+/(?:keys|settings)(?:/|$))#'
        routes: []          # optional exact route names
```

Patterns are full PCRE strings with delimiters (as passed to `preg_match`). The subscriber runs at priority -1200, later than the old host listener at -1024; the resulting headers are the same (`Cache-Control: no-store, private`, no `ETag` / `Last-Modified`).

## From 1.2.0 to 1.3.0

From **1.2.0** — listeners registered once; security token storage optional; symfony/yaml dev-only.

```bash
composer update nowo-tech/http-hardening-bundle
```

No configuration changes.

- `symfony/yaml` is no longer a runtime requirement; require it in your app if you relied on the bundle pulling it in (Symfony Flex apps already do).
- `SecurityHeadersSubscriber` / `AnonymousSessionCookieStripSubscriber` no longer carry `#[AsEventListener]`; they are registered once by the bundle extension. If you registered either class yourself as a service, add the `kernel.event_listener` tag explicitly.
- `security.token_storage` is now optional for `anonymous_session_strip` and `public_cache`.

## From 1.1.x to 1.2.0

No breaking changes; the new key defaults to `[]`.

```bash
composer update nowo-tech/http-hardening-bundle
```

If a host kept its own CSP listener only to drop the style nonce on editor routes (CKEditor 5 needs `style-src-elem 'unsafe-inline'` without a nonce), switch to the bundle CSP and list those routes:

```yaml
nowo_http_hardening:
    csp:
        enabled: true
        nonce_free_style_path_prefixes: ['/admin/legal', '/admin/pages']
```

Then delete the host listener and its `csp_nonce()` Twig function (the bundle registers both).

## From 1.0.x to 1.1.0

No breaking changes. Every new feature is **off by default**; existing configuration keeps working unchanged. Only the `SafeInternalRedirect` service, the `InlineNonceLinter` service and (with `symfony/console`) the `nowo:http-hardening:lint-csp-nonces` command are registered unconditionally — they are stateless and have no effect until used.

```bash
composer update nowo-tech/http-hardening-bundle
```

Adopt the new features one at a time:

1. **Lint first.** Run `php bin/console nowo:http-hardening:lint-csp-nonces` and add `nonce="{{ csp_nonce() }}"` to the reported blocks. Add the command to CI.
2. **CSP in report-only.** Enable `csp` with `report_only: true`, list third-party origins in the `*_extra` keys (or a `CspSourceProviderInterface` service), watch the browser console, then set `report_only: false`.
   - If your app already ships its own CSP listener / `csp_nonce()` Twig function, remove it (or keep `csp.enabled: false`): the bundle never overwrites an existing `Content-Security-Policy` header, but two Twig extensions defining `csp_nonce` would shadow each other.
   - The nonce request attribute is `csp_nonce`. If your app used another name (e.g. `_shell_csp_nonce`), switch templates to `csp_nonce()` / `app.request.attributes.get('csp_nonce')`.
   - Layouts that print CMS HTML should add `data-csp-strict-nonce` on `<html>` so injected `<script>` is not stamped.
3. **Public cache.** Enable `public_cache` with the same session cookie name and route prefixes you give `anonymous_session_strip`, plus `file_route_names` for sitemap / robots / manifest. Pages become `private, max-age=120, must-revalidate` + `Vary: Cookie` (the strip's `public` is normalised for pages).
4. **Canonical host.** Enable `canonical_host` with `base_url: '%env(SITE_PUBLIC_BASE_URL)%'` once the edge serves a valid certificate for `www`.
5. **Safe URLs.** Inject `Nowo\HttpHardeningBundle\Http\SafeInternalRedirect` for `?next=` / `_target_path` handling; set `safe_urls.twig_functions: true` for `safe_internal_path()` / `safe_href()` (remove app-level functions with the same names first).

See [CONFIGURATION.md](CONFIGURATION.md) and [USAGE.md](USAGE.md).

## From 1.0.3 to 1.0.4

No breaking changes. No application upgrade steps (dev dependency lockfile refresh only):

```bash
composer update nowo-tech/http-hardening-bundle
```

## From 1.0.2 to 1.0.3

No configuration or API changes. Spec/docs alignment only:

```bash
composer update nowo-tech/http-hardening-bundle
```

## From 1.0.1 to 1.0.2

No configuration or API changes. Documentation and Spec Kit baseline only:

```bash
composer update nowo-tech/http-hardening-bundle
```

## From 1.0.0 to 1.0.1

No configuration or API changes. Safe to upgrade in place:

```bash
composer update nowo-tech/http-hardening-bundle
```

Review [docs/SECURITY.md](SECURITY.md) if you maintain a local security checklist — the threat model and 12.4.1 release items are now complete. Behaviour of security headers and anonymous session strip is unchanged.

## First install

```bash
composer require nowo-tech/http-hardening-bundle
```

Security headers are enabled by default. Anonymous session strip is **off** until you list public routes:

```yaml
# config/packages/nowo_http_hardening.yaml
nowo_http_hardening:
    security_headers:
        enabled: true
    anonymous_session_strip:
        enabled: true
        session_cookie_name: '%env(default::APP_SESSION_COOKIE_NAME)%'
        # Prefer a parameter, e.g. '%app.session_cookie_name%'
        public_route_name_prefixes: ['site_', 'legal_']
        public_route_names:
            - nowo_seo_kit_robots
            - nowo_seo_kit_sitemap
            - nowo_pwa_manifest
            - nowo_pwa_service_worker
```

Requires `security.token_storage` in the host when strip is enabled. Do not enable strip on routes that still need an anonymous session (login CSRF, carts, multi-step forms). See [SECURITY.md](SECURITY.md).
