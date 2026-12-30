# Configuration

Root key: `nowo_http_hardening`.

## Table of contents

- [security_headers](#security_headers)
- [anonymous_session_strip](#anonymous_session_strip)
- [csp](#csp)
- [public_cache](#public_cache)
- [no_store](#no_store)
- [route_headers](#route_headers)
- [tenant_existence_mask](#tenant_existence_mask)
- [trusted_hosts](#trusted_hosts)
- [canonical_host](#canonical_host)
- [safe_urls](#safe_urls)
- [web_profiler](#web_profiler)
- [rate_limit](#rate_limit)
- [Switches and environment variables](#switches-and-environment-variables)
- [Runtime settings (REQ-RUNTIME-004)](#runtime-settings-req-runtime-004)

## security_headers

| Key | Default | Notes |
|-----|---------|-------|
| `enabled` | `true` | Register the response subscriber |
| `x_content_type_options` | `nosniff` | Empty string skips the header |
| `x_frame_options` | `SAMEORIGIN` | |
| `referrer_policy` | `strict-origin-when-cross-origin` | |
| `permissions_policy` | `camera=(), microphone=(), geolocation=()` | |
| `cross_origin_resource_policy` | `same-origin` | |
| `hsts_enabled` | `true` | |
| `hsts` | `max-age=31536000; includeSubDomains` | Do not add `preload` until the checklist is complete |
| `hsts_skip_loopback` | `true` | Skip HSTS on localhost / 127.0.0.1 / ::1 / `*.localhost` |

Existing response headers are never overwritten.

## anonymous_session_strip

| Key | Default | Notes |
|-----|---------|-------|
| `enabled` | `false` | Uses `security.token_storage` when present (optional; without it every visitor is anonymous) |
| `session_cookie_name` | `PHPSESSID` | Match the host session cookie |
| `public_route_name_prefixes` | `[]` | e.g. `site_`, `legal_` |
| `public_route_names` | `[]` | Exact route names |
| `cache_control` | `public, max-age=120, must-revalidate` | Applied when the session cookie was stripped and `public` is absent |

Authenticated users (`UserInterface`) always keep the session cookie. Other cookies (consent, etc.) are preserved.

Do not enable strip on routes that still need an anonymous session. See [SECURITY.md](SECURITY.md).

## csp

Content-Security-Policy on HTML main responses. Off by default.

| Key | Default | Notes |
|-----|---------|-------|
| `enabled` | `false` | Registers `ContentSecurityPolicySubscriber` (request 1024 / response -100) and, with `twig/twig`, the `csp_nonce()` / `\|csp_stamp` Twig helpers |
| `report_only` | `false` | Send `Content-Security-Policy-Report-Only` instead (recommended for the first rollout) |
| `stamp_nonces` | `true` | Add the nonce to inline `<script>` / `<style>` without one, unless `<html>` carries `data-csp-strict-nonce` |
| `debug_relaxations` | `true` | With `kernel.debug`: `'unsafe-eval'` on `script-src`, `'unsafe-inline'` on `style-src-elem`, `ws: wss:` on `connect-src` |
| `excluded_path_prefixes` | `['/_wdt', '/_profiler']` | Paths that never receive the header |
| `nonce_free_style_path_prefixes` | `[]` | (v1.2+) Paths whose `style-src-elem` gets `'unsafe-inline'` **instead of** the nonce — routes that mount editors injecting `<style>` at runtime (CKEditor 5). Segment-aware prefix (`/admin/legal` matches `/admin/legal/…`, not `/admin/legalese`); `script-src` keeps its nonce |

Directive sources (each is a list; setting it **replaces** the default; `[]` omits the directive). Every directive also has a `<key>_extra` list (default `[]`) that is **appended** — use it for env-driven origins (Sentry, CDNs) without restating the defaults.

| Key | Directive | Default |
|-----|-----------|---------|
| `default_src` | `default-src` | `'self'` |
| `base_uri` | `base-uri` | `'self'` |
| `object_src` | `object-src` | `'none'` |
| `frame_ancestors` | `frame-ancestors` | `'self'` |
| `form_action` | `form-action` | `'self'` |
| `font_src` | `font-src` | `'self' data:` |
| `img_src` | `img-src` | `'self' data: blob:` |
| `frame_src` | `frame-src` | `'self'` |
| `style_src_elem` | `style-src-elem` | `'self'` + nonce |
| `style_src_attr` | `style-src-attr` | `'unsafe-inline'` (CSSOM / `style=""`) |
| `script_src` | `script-src` | `'self'` + nonce |
| `connect_src` | `connect-src` | `'self'` |
| `worker_src` | `worker-src` | `'self' blob:` |
| `manifest_src` | `manifest-src` | `'self'` |

Keyword sources must keep their single quotes in YAML: `["'self'"]`.

An existing header of the same name (set by a controller or another listener) is never overwritten. Services implementing `Nowo\HttpHardeningBundle\Csp\CspSourceProviderInterface` are autoconfigured (tag `nowo_http_hardening.csp_source_provider`) and may add sources per request.

## public_cache

Cacheable `Cache-Control` for anonymous GET/HEAD 200 responses on listed routes (priority -1100, after the session listener and `anonymous_session_strip`). Off by default; uses `security.token_storage` when present (optional).

| Key | Default | Notes |
|-----|---------|-------|
| `enabled` | `false` | |
| `page_route_name_prefixes` | `[]` | HTML pages, e.g. `site_`, `legal_` |
| `page_route_names` | `[]` | Exact page route names |
| `page_cache_control` | `private, max-age=120, must-revalidate` | Pages also get `Vary: Cookie`; an upstream `public` (strip) is normalised to this |
| `file_route_names` | `[]` | Crawler / PWA files (sitemap, robots, llms.txt, manifest) |
| `file_cache_control` | `public, max-age=3600, must-revalidate` | Only for cookie-less requests |
| `session_cookie_name` | `PHPSESSID` | A request carrying it opts out (flashes) |
| `remember_me_cookie_name` | `REMEMBERME` | A request carrying it opts out; `''` disables |

Signed-in users, responses that set cookies, non-200 responses and `no-store` are left alone. Pages lose their ETag when a CSP nonce was issued (a 304 would reuse an old nonce under a new header). An empty policy string disables that kind.

## no_store

`Cache-Control: no-store, private` on sensitive pages (credentials, API keys, exports). Off by default. Registers `NoStoreSubscriber` (`kernel.response` priority -1200) only when enabled.

| Key | Default | Notes |
|-----|---------|-------|
| `enabled` | `false` | |
| `path_patterns` | `[]` | PCRE patterns with delimiters, e.g. `'#^/admin(?:/\|$)#'`, tried on the percent-decoded path the router matches (`rawurldecode(getPathInfo())`, so `/%61dmin` matches like `/admin`) and on the raw `getPathInfo()`. Validated at container build: an invalid pattern throws `InvalidConfigurationException` |
| `routes` | `[]` | Exact route names (`_route` attribute) |

On a matching **main** request `Cache-Control` is replaced with `no-store, private` and `ETag` / `Last-Modified` are removed. Sub-requests are ignored. It runs after the session listener (-1000), `anonymous_session_strip` (-1024) and `public_cache` (-1100), so `no-store` always wins.

## route_headers

Security headers per route (framing, referrer, robots, no-store). Empty by default; registers
`RouteHeadersSubscriber` (`kernel.response` priority -1250) only when at least one rule is configured. Each entry:

| Key | Default | Notes |
|-----|---------|-------|
| `match.route` | `[]` | Exact route names (string or list) |
| `match.route_prefix` | `[]` | Route name prefixes, e.g. `secret_` (string or list) |
| `match.path_prefix` | `[]` | Must start with `/`. Segment-aware prefixes of the percent-decoded path the router matches (`rawurldecode(getPathInfo())`, decoded once like `UrlMatcher`): `/secrets` matches `/secrets`, `/secrets/…`, `/%73ecrets/…` and `/secrets%2F…`, not `/secretsauce` |
| `frame` | `null` | `deny`: `X-Frame-Options: DENY` + CSP `frame-ancestors 'none'`; `sameorigin`: `SAMEORIGIN` + `frame-ancestors 'self'` |
| `referrer` | `null` | `Referrer-Policy` value (validated against the standard tokens) |
| `robots` | `null` | `X-Robots-Tag` value; `noindex` is short for `noindex, nofollow`. Control characters fail the container build |
| `no_store` | `false` | `Cache-Control: no-store, private`, no `ETag` / `Last-Modified` |

A rule needs at least one `match` list and at least one header option; anything else fails the container build. A
request matches when any of its lists matches. Matching rules apply in order (a later rule wins on the same header) on
every response of the main request, errors and redirects included. `frame` replaces only the `frame-ancestors`
directive of the policy already built (nonces and every other directive are kept), in `Content-Security-Policy` and,
when present, `Content-Security-Policy-Report-Only`; without an enforced policy it adds `Content-Security-Policy:
frame-ancestors '…'`. Every value of a repeated `Content-Security-Policy` (or Report-Only) header is rewritten and
kept. The `frame-ancestors` directive is recognised whatever its case and whatever ASCII whitespace (space, tab, …)
follows its name.

A rule **replaces** the global or host value of each header it sets, even when the global one is stricter: `frame:
sameorigin` over a global `X-Frame-Options: DENY` / `frame-ancestors 'none'`, `referrer: unsafe-url` over the default
`strict-origin-when-cross-origin` or `robots: all` over a host `X-Robots-Tag: noindex` all loosen the route. Only
`no_store: false` never undoes an earlier `no_store: true`. Rules are matched on the **main** request: a controller that
`forward()`s to a protected route does not get that route's headers (match the forwarding route too).

## tenant_existence_mask

No existence oracle on tenant URLs. Off by default. Registers `TenantExistenceMaskSubscriber` (`kernel.exception`, priority 16 — before the firewall `ExceptionListener` at 1) only when enabled.

| Key | Default | Notes |
|-----|---------|-------|
| `enabled` | `false` | `true` requires at least one `path_patterns` entry |
| `path_patterns` | `[]` | PCRE patterns with delimiters, tried on the percent-decoded path the router matches (`rawurldecode(getPathInfo())`, so `/projects/%61bc…` is masked like `/projects/abc…`), then on the raw `getPathInfo()`. The tenant id is the `tenant` named group, else the first capture group, e.g. `'#^/projects/(?<tenant>[0-9a-f-]{36})(?:/\|$)#i'`. Validated at container build: an invalid pattern or one without a capture group throws `InvalidConfigurationException` |
| `access_checker` | `null` | Service id implementing `Nowo\HttpHardeningBundle\Security\TenantAccessQueryInterface` (or the deprecated `TenantAccessCheckerInterface`). `null` uses the service named after `TenantAccessQueryInterface` when it exists, else the one named after `TenantAccessCheckerInterface` (the autowiring alias Symfony creates when the host has exactly one implementation); with neither, the container build fails |
| `priority` | `16` | `kernel.exception` priority; minimum `2` so it always runs before the firewall `ExceptionListener` (1) |

On an `AccessDeniedException` (voter / `denyAccessUnlessGranted()` / `#[IsGranted]`) or `AccessDeniedHttpException` (access guard) whose path matches, for a signed-in user (`UserInterface` token) for whom `hasAnyAccess($user, $tenantId)` is `false`, the throwable becomes a plain `NotFoundHttpException` with no message and **no previous exception**. Anonymous visitors, other exceptions and non-matching paths are untouched. Without SecurityBundle (`security.token_storage` missing) every visitor is anonymous and nothing is masked.

## trusted_hosts

Env var processor `%env(nowo_trusted_hosts:SYMFONY_TRUSTED_HOSTS)%` so production never runs without a Host allowlist:

```yaml
# config/packages/framework.yaml
framework:
    trusted_hosts: '%env(nowo_trusted_hosts:SYMFONY_TRUSTED_HOSTS)%'

# config/packages/nowo_http_hardening.yaml
nowo_http_hardening:
    trusted_hosts:
        fallback_env: TRUSTED_HOSTS          # devops-written regex, used when SYMFONY_TRUSTED_HOSTS is empty
        public_url_env: DEFAULT_URI          # host derived from this URL outside local_environments
        internal_hosts: [app-php, localhost, 127.0.0.1]   # container alias + loopback probes (plain names)
        local_environments: [dev, test]      # keep the list empty (any Host) here when nothing is set
```

Resolution: the named variable → `fallback_env` → (outside `local_environments`) `^(?:<public host>|<internal hosts>)$` → empty. A request with any other `Host` answers 400 (Symfony). Prefer this over `%env(default::SYMFONY_TRUSTED_HOSTS)%`, which leaves the list empty in production when the variable is missing.

## canonical_host

| Key | Default | Notes |
|-----|---------|-------|
| `enabled` | `false` | Registers `CanonicalHostRedirectSubscriber` (request priority 2048) |
| `base_url` | `''` | Public base URL, e.g. `'%env(SITE_PUBLIC_BASE_URL)%'`; scheme and non-default port are kept |
| `status_code` | `301` | One of 301, 302, 307, 308 |

Only `www.<apex>` is redirected (to the apex, path + query kept). Loopback / `*.localhost` / unparsable base URLs disable it. A `www.` base URL is reduced to its apex.

## safe_urls

| Key | Default | Notes |
|-----|---------|-------|
| `twig_functions` | `false` | Register `safe_internal_path(target, fallback = '/')` and `safe_href(href)` (requires `twig/twig`) |

The `Nowo\HttpHardeningBundle\Http\SafeInternalRedirect` service is always registered (stateless).

## web_profiler

(v1.5+) Fix for WebProfilerBundle in long-running workers. No-op when WebProfilerBundle is not installed or not enabled (prod).

| Key | Default | Notes |
|-----|---------|-------|
| `isolate_csp_handler` | `true` | Make `web_profiler.csp.handler` non-shared (compiler pass `WebProfilerCspHandlerPass`) |

Why: WebProfilerBundle's `ContentSecurityPolicyHandler` keeps a `cspDisabled` flag that `ProfilerController` sets on `/_wdt/styles` and `/_profiler` pages and never resets. The service is shared, so the toolbar listener uses the same instance. In FrankenPHP worker mode (or any runtime that keeps the kernel between requests), once a worker has served a profiler request every later page loses its `Content-Security-Policy` header and the toolbar's inline `<script>` renders without a nonce. Non-shared, each consumer gets its own handler. The profiler paths never get a CSP from this bundle anyway (`csp.excluded_path_prefixes`). Set it to `false` only if you decorate or replace that service yourself.

## rate_limit

Per-client-IP "N per minute" sliding-window limit on configured paths. Off by default; needs `symfony/rate-limiter` (suggested). When enabled, registers `RateLimitSubscriber` (`kernel.request`, priority 32 — before the firewall at 8). The `Nowo\HttpHardeningBundle\RateLimit\PerMinuteRateLimiter` service (autowirable) is registered whenever `symfony/rate-limiter` is installed, even with `enabled: false`, for host guards whose limit comes from the database.

| Key | Default | Notes |
|-----|---------|-------|
| `enabled` | `false` | `true` requires at least one `rules` entry; throws a `LogicException` at container build when `symfony/rate-limiter` is missing |
| `cache_pool` | `cache.app` | PSR-6 pool service id holding the buckets; use a Redis-backed pool so every worker and replica shares them |
| `priority` | `32` | `kernel.request` priority; keep it above the firewall (8) so throttled requests never reach credential lookups |
| `rules.<name>.path_prefixes` | `[]` | Must start with `/`. Segment-aware: `/hooks/slack` matches `/hooks/slack` and `/hooks/slack/x`, not `/hooks/slackware`; a trailing `/` makes it a plain prefix. Compared with the percent-decoded path the router matches and with the raw `getPathInfo()` (either applies the rule), so `/%68ooks/slack` is throttled too, in the same bucket |
| `rules.<name>.path_patterns` | `[]` | PCRE patterns with delimiters, tried on the percent-decoded path the router matches and on the raw `getPathInfo()`; invalid patterns fail the container build |
| `rules.<name>.methods` | `[]` | HTTP methods (upper-cased); empty means every method. `GET` also matches `HEAD` (the router sends `HEAD` to the `GET` controller) |
| `rules.<name>.limit_per_minute` | `60` | Requests per client IP and sliding minute; `0` disables the rule |
| `rules.<name>.limit_provider` | `null` | Service id implementing `Nowo\HttpHardeningBundle\RateLimit\RuleLimitProviderInterface` (or the deprecated `RateLimitProviderInterface`); its value (read on every matching request) replaces `limit_per_minute` |

Each rule needs at least one `path_prefixes` or `path_patterns` entry; rule names use letters, digits, `_`, `.` and `-` (the name separates the buckets: limiter id `nowo_http_hardening_<name>`). The first rule whose method and path match a **main** request applies. The bucket key is `PerMinuteRateLimiter::ipKey(Request::getClientIp())` (an `xxh128` hash; configure `framework.trusted_proxies` behind a proxy). Over the limit the request gets a `429` JSON response `{"message":"rate limit exceeded"}` with `Retry-After` (seconds until a token is free, between 1 and 60) and `Cache-Control: no-store, private`; the controller never runs.

`path_patterns` with the `u` modifier (here, in `no_store` and in `tenant_existence_mask`) never match a path whose decoded form is invalid UTF-8 (`preg_match` fails). The router only dispatches such a path to a route compiled **without** `utf8`, so keep the FrameworkBundle default `framework.router.utf8: true`, or leave the `u` modifier off these patterns.

```yaml
nowo_http_hardening:
    rate_limit:
        enabled: true
        cache_pool: cache.app
        rules:
            webhooks:
                path_prefixes: ['/hooks/slack', '/hooks/email']
                limit_per_minute: 120
            ingest:
                path_patterns: ['#^/api/[^/]+/(?:envelope|otlp)(?:/|$)#']
                methods: [POST]
                limit_provider: App\RateLimit\IngestLimitFromSettings
```

## Switches and environment variables

| Keys | As an environment variable |
| --- | --- |
| `csp.report_only`, `csp.stamp_nonces`, `csp.debug_relaxations`, `security_headers.hsts_enabled`, `security_headers.hsts_skip_loopback`, `route_headers[].no_store`, `rate_limit.enabled` | Accepted; the variable is read at run time. It must be defined in every environment; text that is not a boolean means `false` |
| `rate_limit.rules.<name>.limit_per_minute` | `%env(int:NAME)%` accepted, read at run time. A variable with 0 or a negative number turns the rule off (a negative literal is refused by the build) |
| `security_headers.enabled`, `anonymous_session_strip.enabled`, `csp.enabled`, `public_cache.enabled`, `no_store.enabled`, `tenant_existence_mask.enabled`, `canonical_host.enabled`, `safe_urls.twig_functions`, `web_profiler.isolate_csp_handler` | Refused: configuration file only, literal `true` or `false`, or a `%parameter%` that holds one. They decide which services exist, so they are read while the container is built. Use `when@<env>` or `config/packages/<env>/` to change one per environment |
| `tenant_existence_mask.priority`, `canonical_host.status_code`, `rate_limit.priority` | Refused: literal integer, or a `%parameter%` that holds one |

"Env-only" in the table below means "never read from the database"; this table says which switches take an environment
variable.

## Runtime settings (REQ-RUNTIME-004)

No setting of this bundle can be stored in the database. Every key is a security header, a cache-control policy that protects private data, a rate limit, a host list or compile-time wiring, and all of them must work without a database read: the headers are set on every response, also when the database fails, and the trusted-hosts processor runs when the kernel boots. Two values already have a runtime hook that the host may back with its own setting store: see the named exceptions below the table.

| Key | Type | Default | Secret | Env-only | Why env-only |
| --- | --- | --- | --- | --- | --- |
| `security_headers.enabled`, `.hsts_enabled`, `.hsts_skip_loopback` | bool | `true` | no | yes | **security control**: response headers that protect every page; a stored value could switch them off |
| `security_headers.x_content_type_options`, `.x_frame_options`, `.referrer_policy`, `.permissions_policy`, `.cross_origin_resource_policy`, `.hsts` | string | see [security_headers](#security_headers) | no | yes | **security control**: values of those headers; a stored value could weaken them |
| `anonymous_session_strip.enabled`, `.session_cookie_name`, `.public_route_name_prefixes`, `.public_route_names`, `.cache_control` | bool / string / list / list / string | `false` / `PHPSESSID` / `[]` / `[]` / `public, max-age=120, must-revalidate` | no | yes | **security control**: decides which responses lose the session cookie and may be cached |
| `csp.enabled`, `.report_only` | bool | `false` | no | yes | **security control**: whether the Content-Security-Policy exists and is enforced |
| `csp.stamp_nonces`, `.debug_relaxations` | bool | `true` | no | yes | **security control**: nonce stamping and the `kernel.debug` relaxations of the policy |
| `csp.excluded_path_prefixes`, `.nonce_free_style_path_prefixes` | list | `['/_wdt', '/_profiler']` / `[]` | no | yes | **security control**: paths without a policy or with a weaker one |
| `csp.<directive>`, `csp.<directive>_extra` (14 directives) | list | see [csp](#csp) / `[]` | no | yes | **security control**: allowed sources; a stored list could open script injection |
| `public_cache.enabled`, `.page_route_name_prefixes`, `.page_route_names`, `.file_route_names` | bool / list / list / list | `false` / `[]` / `[]` / `[]` | no | yes | **security control**: decides which responses are cacheable; a wrong value leaks private pages |
| `public_cache.page_cache_control`, `.file_cache_control` | string | `private, max-age=120, must-revalidate` / `public, max-age=3600, must-revalidate` | no | yes | **security control**: cache policy of those responses |
| `public_cache.session_cookie_name`, `.remember_me_cookie_name` | string | `PHPSESSID` / `REMEMBERME` | no | yes | **security control**: a request with one of these cookies opts out of `public_cache` |
| `no_store.enabled`, `.path_patterns`, `.routes` | bool / list / list | `false` / `[]` / `[]` | no | yes | **security control**: `Cache-Control: no-store, private` on sensitive routes |
| `route_headers[].match.route`, `.match.route_prefix`, `.match.path_prefix` | list | `[]` | no | yes | **security control**: which requests a rule covers; validated when the container is built |
| `route_headers[].frame`, `.referrer`, `.robots`, `.no_store` | enum\|null / enum\|null / string\|null / bool | `null` / `null` / `null` / `false` | no | yes | **security control**: framing, referrer, robots and no-store headers per route |
| `tenant_existence_mask.enabled`, `.path_patterns` | bool / list | `false` / `[]` | no | yes | **security control**: removes the 403/404 existence oracle |
| `tenant_existence_mask.access_checker`, `.priority` | string\|null / int (≥ 2) | `null` / `16` | no | yes | compile-time wiring: service id and listener priority, fixed when the container is built |
| `trusted_hosts.fallback_env`, `.public_url_env` | string | `TRUSTED_HOSTS` / `DEFAULT_URI` | no | yes | **security control**: names of the variables behind `framework.trusted_hosts`, read when the kernel boots |
| `trusted_hosts.internal_hosts`, `.local_environments` | list | `['localhost', '127.0.0.1']` / `['dev', 'test']` | no | yes | **security control**: host allowlist and the environments that may run without one |
| `canonical_host.enabled`, `.base_url`, `.status_code` | bool / string / enum | `false` / `''` / `301` | no | yes | **security control**: target of a redirect; a stored host could turn it into an open redirect |
| `safe_urls.twig_functions` | bool | `false` | no | yes | compile-time wiring: registers Twig functions |
| `web_profiler.isolate_csp_handler` | bool | `true` | no | yes | compile-time wiring: changes a service definition |
| `rate_limit.enabled`, `.cache_pool`, `.priority` | bool / string / int | `false` / `cache.app` / `32` | no | yes | **security control** and compile-time wiring: the listener, its priority and the pool that holds the counters |
| `rate_limit.rules.<name>.path_prefixes`, `.path_patterns`, `.methods` | list | `[]` | no | yes | **security control**: which requests a rule covers; validated when the container is built |
| `rate_limit.rules.<name>.limit_per_minute` | int (≥ 0) | `60` | no | yes | **security control**: request limit; the host may replace it at runtime through `limit_provider`, whose value is read on every matching request |
| `rate_limit.rules.<name>.limit_provider` | string\|null | `null` | no | yes | compile-time wiring: service id, fixed when the container is built |

**Named exceptions (REQ-RUNTIME-004 rule 6).** Hosts could already change these two controls at runtime, so they stay
switchable. The bundle does not catch an exception from the host's service:

- **Request limit of a rule** (`RuleLimitProviderInterface` through `limit_provider`). When the provider throws, the
  request fails and does not reach the controller. **`0` or less turns the rule off**, by contract: the bundle cannot
  tell a wrong value from an intended one. When your stored value is missing or invalid, return your safe limit, not `0`.
- **Extra CSP sources per request** (`CspSourceContributorInterface`). A service can only add sources to the directives
  of the policy, not remove a directive. When it throws, the page is not served; Symfony answers its error page, which
  may then have no policy. A source with whitespace, `;`, `,` or a control character is skipped. Any other
  source is accepted, so validate stored values: a wide source weakens the policy.

They are the only exceptions of this bundle.

The bundle owns no secret.
