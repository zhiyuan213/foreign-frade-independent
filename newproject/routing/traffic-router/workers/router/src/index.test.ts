import { describe, expect, test, vi } from 'vitest';

import type { PublishedManifest } from '@traffic-router/protocol';
import { decodeContext, detectDevice, handleRequest, resolveUpstreamOrigin, verifyContext } from './index';

const manifest: PublishedManifest & { allowedUtm: string[] } = {
  siteId: 'site-1',
  releaseId: 'release-1',
  defaultPageTargetId: 'home',
  allowedUtm: ['utm_source', 'utm_campaign'],
  rules: [
    {
      id: 'offer-us-mobile',
      priority: 10,
      match: {
        pathPrefix: '/offer',
        utm: { utm_source: ['newsletter'] },
        countries: ['US'],
        languages: ['en'],
        devices: ['mobile'],
      },
      action: { type: 'render', pageTargetId: 'offer' },
    },
  ],
};

function env(overrides: Record<string, unknown> = {}) {
  return {
    MANIFESTS: { get: vi.fn().mockResolvedValue(manifest) },
    ROUTER_HMAC_SECRET: 'test-secret',
    ...overrides,
  } as never;
}

function originFetch(body = 'origin') {
  return vi.fn(async (request: Request) => {
    return new Response(`${body}:${request.headers.get('x-trs-context') ?? 'none'}`, {
      headers: { 'content-type': 'text/plain' },
    });
  });
}

describe('router worker', () => {
  const crossManifest = { ...manifest, redirectSites: { 'site-b': { hostname: 'b.example' } }, rules: [{ id: 'us-site', priority: 100, match: { countries: ['US'] }, action: { type: 'site_redirect', siteId: 'site-b' } }] };
  function usRequest(path = '/', method = 'GET') {
    const request = new Request(`https://shop.example${path}`, { method, headers: { 'cf-ipcountry': 'CA', cookie: 'private=session' } });
    Object.defineProperty(request, 'cf', { value: { country: 'US' } });
    return request;
  }
  test.each(['GET', 'HEAD'])('redirects public %s at the edge before signing or origin fetch, forwarding only standard UTM', async (method) => {
    const upstream = originFetch();
    const response = await handleRequest(usRequest('/offer?utm_source=email&utm_medium=cpc&utm_campaign=sale&utm_content=hero&utm_term=red&token=secret&page_id=4&redirect=https://evil.example', method), env({ MANIFESTS: { get: async () => crossManifest }, ROUTER_HMAC_SECRET: undefined }), upstream);
    expect(response.status).toBe(302);
    expect(response.headers.get('location')).toBe('https://b.example/?utm_source=email&utm_medium=cpc&utm_campaign=sale&utm_content=hero&utm_term=red');
    expect(response.headers.get('cache-control')).toBe('private, no-store');
    expect(response.headers.get('set-cookie')).toContain('trs_visitor=');
    expect(upstream).not.toHaveBeenCalled();
  });
  test.each(['/wp-admin', '/wp-admin/edit.php', '/wp-login.php', '/wp-json/v2', '/wp-cron.php', '/wp-content/a', '/wp-includes/a', '/xmlrpc.php', '/cdn-cgi/test', '/?rest_route=/v2', '/main.JS', '/image.png', '/offer.css'])('excludes infrastructure and static request %s', async (path) => {
    const upstream = originFetch();
    const response = await handleRequest(usRequest(path), env({ MANIFESTS: { get: async () => crossManifest } }), upstream);
    expect(response.status).toBe(200);
    expect(upstream.mock.calls[0][0].headers.get('x-trs-context')).toBeNull();
  });
  test('excludes POST and ignores forged country headers and query overrides', async () => {
    for (const request of [usRequest('/', 'POST'), new Request('https://shop.example/?country=US&test_country=US', { headers: { 'cf-ipcountry': 'US' } })]) {
      const upstream = originFetch();
      const response = await handleRequest(request, env({ MANIFESTS: { get: async () => crossManifest } }), upstream);
      expect(response.status).toBe(200);
      const token = upstream.mock.calls[0][0].headers.get('x-trs-context');
      if (token) expect(decodeContext(token).mode).toBe('render');
    }
  });
  test.each([{ 'sec-fetch-dest': 'image' }, { 'sec-fetch-mode': 'cors' }, { accept: 'application/json' }])('excludes explicit non-navigation requests %j', async (headers) => {
    const request = usRequest('/public');
    for (const [name, value] of Object.entries(headers)) request.headers.set(name, value!);
    const upstream = originFetch();
    const response = await handleRequest(request, env({ MANIFESTS: { get: async () => crossManifest } }), upstream);
    expect(response.status).toBe(200);
    expect(upstream.mock.calls[0][0].headers.get('x-trs-context')).toBeNull();
  });
  test.each([undefined, 'shop.example', 'https://evil.example', 'b.example/path', 'b.example:443', 'user@b.example', 'b.example?x=1', 'b.example\\evil', 'b.example\n', '-bad.example'])('fails open for missing or unsafe target %s without sending a site decision to WordPress', async (hostname) => {
    const upstream = originFetch();
    await handleRequest(usRequest(), env({ MANIFESTS: { get: async () => ({ ...crossManifest, redirectSites: hostname === undefined ? {} : { 'site-b': { hostname } } }) } }), upstream);
    expect(upstream.mock.calls[0][0].headers.get('x-trs-context')).toBeNull();
  });
  test('signs a short-lived base64url context and forwards it upstream', async () => {
    const upstream = originFetch();
    const request = new Request('https://shop.example/offer?utm_source=newsletter&utm_campaign=autumn&ignored=x', {
        headers: {
          'accept-language': 'en-US,en;q=0.9',
          'user-agent': 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) Mobile',
          cookie: 'trs_visitor=visitor-1',
        },
      });
    Object.defineProperty(request, 'cf', { value: { country: 'US' } });
    const response = await handleRequest(
      request,
      env(),
      upstream,
      1_700_000_000,
    );

    expect(response.status).toBe(200);
    expect(upstream).toHaveBeenCalledTimes(1);
    const forwarded = upstream.mock.calls[0][0] as Request;
    const token = forwarded.headers.get('x-trs-context');
    expect(token).toBeTruthy();
    expect(token).toMatch(/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/);
    const context = decodeContext(token!);
    expect(context).toMatchObject({ siteId: 'site-1', exp: 1_700_000_060 });
    expect(context).toMatchObject({ pageTargetId: 'offer', mode: 'render' });
    expect(context.decision).toMatchObject({ pageTargetId: 'offer', ruleId: 'offer-us-mobile' });
    await expect(verifyContext(token!, 'test-secret', 1_700_000_001)).resolves.toBe(true);
    await expect(verifyContext(token!, 'test-secret', 1_700_000_061)).resolves.toBe(false);
    expect(forwarded.url).toContain('utm_source=newsletter');
    expect(forwarded.url).toContain('utm_campaign=autumn');
    expect(forwarded.url).toContain('ignored=x');
  });

  test('uses only the five standard UTM keys even when rules or manifests name arbitrary keys', async () => {
    const upstream = originFetch();
    const standardUtmManifest: PublishedManifest & { allowedUtm: string[] } = {
      ...manifest,
      allowedUtm: ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'foo'],
      rules: [
        {
          id: 'all-standard-utm',
          priority: 20,
          match: {
            utm: {
              utm_source: ['newsletter'],
              utm_medium: ['email'],
              utm_campaign: ['autumn'],
              utm_content: ['hero'],
              utm_term: ['sale'],
            },
          },
          action: { type: 'render', pageTargetId: 'standard-utm' },
        },
        {
          id: 'arbitrary-utm',
          priority: 30,
          match: { utm: { foo: ['bar'] } },
          action: { type: 'render', pageTargetId: 'arbitrary-utm' },
        },
      ],
    };
    const response = await handleRequest(
      new Request('https://shop.example/?utm_source=newsletter&utm_medium=email&utm_campaign=autumn&utm_content=hero&utm_term=sale&foo=bar'),
      env({ MANIFESTS: { get: vi.fn().mockResolvedValue(standardUtmManifest) } }),
      upstream,
      1_700_000_000,
    );

    const token = (upstream.mock.calls[0][0] as Request).headers.get('x-trs-context');
    expect(response.status).toBe(200);
    expect(decodeContext(token!).decision).toMatchObject({ pageTargetId: 'standard-utm', ruleId: 'all-standard-utm' });
  });

  test('creates a first-party visitor cookie on first visit and reuses it', async () => {
    const upstream = originFetch();
    const first = await handleRequest(
      new Request('https://shop.example/'),
      env(),
      upstream,
      1_700_000_000,
    );
    const setCookie = first.headers.get('set-cookie');
    expect(setCookie).toMatch(/^trs_visitor=[A-Za-z0-9_-]+; Max-Age=15552000; Path=\/; HttpOnly; Secure; SameSite=Lax$/);

    const visitor = setCookie!.split(';', 1)[0];
    await handleRequest(
      new Request('https://shop.example/', { headers: { cookie: visitor } }),
      env(),
      upstream,
      1_700_000_001,
    );
    const forwarded = upstream.mock.calls[1][0] as Request;
    const payload = decodeContext(forwarded.headers.get('x-trs-context')!);
    expect(payload.decision).toMatchObject({ pageTargetId: 'home' });
    expect(upstream).toHaveBeenCalledTimes(2);
  });

  test('does not set a cookie or routing header when the host manifest is unavailable', async () => {
    const upstream = originFetch();
    const response = await handleRequest(
      new Request('https://unknown.example/offer?utm_source=newsletter'),
      env({ MANIFESTS: { get: vi.fn().mockResolvedValue(null) } }),
      upstream,
      1_700_000_000,
    );

    expect(response.status).toBe(200);
    expect(response.headers.get('set-cookie')).toBeNull();
    expect((upstream.mock.calls[0][0] as Request).headers.get('x-trs-context')).toBeNull();
  });

  test('accepts the release-plan ROUTE_SECRET name and JSON manifests from KV', async () => {
    const upstream = originFetch();
    await handleRequest(
      new Request('https://shop.example/'),
      env({
        ROUTE_SECRET: 'test-secret',
        ROUTER_HMAC_SECRET: undefined,
        MANIFESTS: { get: vi.fn().mockResolvedValue(JSON.stringify(manifest)) },
      }),
      upstream,
      1_700_000_000,
    );
    expect((upstream.mock.calls[0][0] as Request).headers.get('x-trs-context')).toBeTruthy();
  });

  test('uses the configured origin hostname instead of forwarding the public Host header', async () => {
    const upstream = originFetch();
    await handleRequest(
      new Request('https://shop.example/offer', { headers: { host: 'shop.example' } }),
      env({ ORIGIN_URL: 'http://origin.example:8080' }),
      upstream,
      1_700_000_000,
    );

    const forwarded = upstream.mock.calls[0][0] as Request;
    expect(forwarded.url).toBe('http://origin.example:8080/offer');
    expect(forwarded.headers.get('host')).toBeNull();
  });

  test('www.* 请求回落 apex manifest（同一站点配置，不被绕过）', async () => {
    const upstream = originFetch();
    const get = vi.fn(async (key: string) => (key === 'host:www.example' ? null : manifest));
    await handleRequest(
      new Request('https://www.example/offer'),
      env({ MANIFESTS: { get }, ORIGIN_URL: 'http://origin.example:8080' }),
      upstream,
    );
    const forwarded = upstream.mock.calls[0][0] as Request;
    expect(forwarded.url).toBe('http://origin.example:8080/offer');
    expect(forwarded.headers.get('x-trs-context')).not.toBeNull();
  });

  test('returns an origin redirect to the browser without following it with the signed context', async () => {
    const upstream = vi.fn(async (request: Request) => {
      expect(request.redirect).toBe('manual');
      return new Response(null, { status: 302, headers: { location: 'https://shop.example/?page_id=6' } });
    });
    const response = await handleRequest(new Request('https://shop.example/offer'), env(), upstream);
    expect(response.status).toBe(302);
    expect(response.headers.get('location')).toBe('https://shop.example/?page_id=6');
    expect(upstream).toHaveBeenCalledTimes(1);
  });

  test('preserves a registered WordPress redirect destination when no explicit rule matches', async () => {
    const upstream = originFetch();
    const targets = { home: { wpPageId: 4 }, offer: { wpPageId: 6 } };
    await handleRequest(
      new Request('https://shop.example/?page_id=6'),
      env({ MANIFESTS: { get: vi.fn().mockResolvedValue({ ...manifest, pageTargets: targets }) } }),
      upstream,
    );
    const token = (upstream.mock.calls[0][0] as Request).headers.get('x-trs-context');
    expect(decodeContext(token!).decision).toMatchObject({ pageTargetId: 'offer', mode: 'render' });
  });

  test('never turns an unregistered WordPress page ID into a render target', async () => {
    const upstream = originFetch();
    await handleRequest(
      new Request('https://shop.example/?page_id=999'),
      env({ MANIFESTS: { get: vi.fn().mockResolvedValue({ ...manifest, pageTargets: { home: { wpPageId: 4 } } }) } }),
      upstream,
    );
    const token = (upstream.mock.calls[0][0] as Request).headers.get('x-trs-context');
    expect(decodeContext(token!).decision.pageTargetId).toBe('home');
  });

  test('keeps an explicit matched rule above a requested registered WordPress page', async () => {
    const upstream = originFetch();
    const overrideManifest = {
      ...manifest,
      pageTargets: { home: { wpPageId: 4 }, offer: { wpPageId: 6 } },
      rules: [{ id: 'explicit', priority: 10, match: {}, action: { type: 'render', pageTargetId: 'home' } }],
    };
    await handleRequest(
      new Request('https://shop.example/?page_id=6'),
      env({ MANIFESTS: { get: vi.fn().mockResolvedValue(overrideManifest) } }),
      upstream,
    );
    const token = (upstream.mock.calls[0][0] as Request).headers.get('x-trs-context');
    expect(decodeContext(token!).decision).toMatchObject({ pageTargetId: 'home', ruleId: 'explicit' });
  });

  test('fails safely when manifest loading or route decision throws', async () => {
    const upstream = originFetch('fallback');
    const response = await handleRequest(
      new Request('https://shop.example/'),
      env({ MANIFESTS: { get: vi.fn().mockRejectedValue(new Error('KV down')) } }),
      upstream,
      1_700_000_000,
    );

    expect(await response.text()).toBe('fallback:none');
    expect((upstream.mock.calls[0][0] as Request).headers.get('x-trs-context')).toBeNull();
  });

  test.each([
    ['tablet', 'Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X)', 'tablet'],
    ['desktop', 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/130.0.0.0 Safari/537.36', 'desktop'],
    ['Googlebot remains desktop', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', 'desktop'],
    ['Googlebot Smartphone remains mobile', 'Mozilla/5.0 (Linux; Android 10; Pixel 3) AppleWebKit/537.36 Chrome/120.0.0.0 Mobile Safari/537.36 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', 'mobile'],
  ])('classifies %s without a crawler-specific branch', (_label, userAgent, expected) => {
    expect(detectDevice(userAgent)).toBe(expected);
  });

  test('routes returning visitors separately from first-time visitors', async () => {
    const returningManifest: PublishedManifest = {
      ...manifest,
      rules: [
        {
          id: 'returning',
          priority: 10,
          match: { returning: true },
          action: { type: 'render', pageTargetId: 'returning' },
        },
      ],
    };
    const upstream = originFetch();
    const response = await handleRequest(
      new Request('https://shop.example/', { headers: { cookie: 'trs_visitor=visitor-1' } }),
      env({ MANIFESTS: { get: vi.fn().mockResolvedValue(returningManifest) } }),
      upstream,
      1_700_000_000,
    );

    const token = (upstream.mock.calls[0][0] as Request).headers.get('x-trs-context');
    expect(response.headers.get('set-cookie')).toBeNull();
    expect(decodeContext(token!).decision).toMatchObject({ pageTargetId: 'returning', ruleId: 'returning' });
  });

  test('preserves a POST body when KV fails and the request falls back to origin', async () => {
    const upstream = vi.fn(async (request: Request) => new Response(await request.text()));
    const response = await handleRequest(
      new Request('https://shop.example/form', { method: 'POST', body: 'name=alice' }),
      env({ MANIFESTS: { get: vi.fn().mockRejectedValue(new Error('KV down')) } }),
      upstream,
      1_700_000_000,
    );

    expect(await response.text()).toBe('name=alice');
    expect(upstream).toHaveBeenCalledTimes(1);
  });

  test('preserves a PUT body when the manifest is missing and the request falls back to origin', async () => {
    const upstream = vi.fn(async (request: Request) => new Response(await request.text()));
    const response = await handleRequest(
      new Request('https://shop.example/form', { method: 'PUT', body: 'name=bob' }),
      env({ MANIFESTS: { get: vi.fn().mockResolvedValue(null) } }),
      upstream,
      1_700_000_000,
    );

    expect(await response.text()).toBe('name=bob');
    expect(upstream).toHaveBeenCalledTimes(1);
  });

  test('preserves a POST body when the routed origin fetch fails before transparent fallback', async () => {
    let calls = 0;
    const upstream = vi.fn(async (request: Request) => {
      calls += 1;
      if (calls === 1) return Promise.reject(new Error('origin unavailable'));
      return new Response(await request.text());
    });
    const response = await handleRequest(
      new Request('https://shop.example/form', { method: 'POST', body: 'name=carol' }),
      env(),
      upstream,
      1_700_000_000,
    );

    expect(response.status).toBe(502);
    expect(await response.text()).toMatch(/unavailable/i);
    expect(upstream).toHaveBeenCalledTimes(1);
  });

  test('clears a client supplied routing header on GET fallback', async () => {
    const upstream = vi.fn(async (request: Request) => new Response(request.headers.get('x-trs-context') ?? 'none'));
    const response = await handleRequest(
      new Request('https://shop.example/', { headers: { 'x-trs-context': 'attacker-token' } }),
      env({ MANIFESTS: { get: vi.fn().mockRejectedValue(new Error('KV down')) } }),
      upstream,
      1_700_000_000,
    );

    expect(await response.text()).toBe('none');
    expect(upstream).toHaveBeenCalledTimes(1);
  });

  test('injects Cloudflare TLS fingerprints as x-ja3-hash / x-ja4 for RRS L2 scoring', async () => {
    const upstream = originFetch();
    const request = new Request('https://shop.example/offer?utm_source=newsletter', {
      headers: { 'accept-language': 'en-US,en;q=0.9', 'user-agent': 'Mozilla/5.0 (X11; Linux x86_64) Chrome/130.0.0.0 Safari/537.36' },
    });
    Object.defineProperty(request, 'cf', { value: { country: 'US', ja3Hash: 'b32309a26951912a987530c2f1f2f9e5', ja4: 't13d1517h2_8daaf6152771_02713d6af862' } });
    await handleRequest(request, env(), upstream, 1_700_000_000);
    const forwarded = upstream.mock.calls[0][0] as Request;
    expect(forwarded.headers.get('x-ja3-hash')).toBe('b32309a26951912a987530c2f1f2f9e5');
    expect(forwarded.headers.get('x-ja4')).toBe('t13d1517h2_8daaf6152771_02713d6af862');
  });

  test('falls back to cf-ja3 / cf-ja4 headers when request.cf has no fingerprint', async () => {
    const upstream = originFetch();
    const request = new Request('https://shop.example/offer', {
      headers: { 'cf-ja3': 'b32309a26951912a987530c2f1f2f9e5', 'cf-ja4': 't13d1517h2_8daaf6152771_02713d6af862' },
    });
    await handleRequest(request, env(), upstream, 1_700_000_000);
    const forwarded = upstream.mock.calls[0][0] as Request;
    expect(forwarded.headers.get('x-ja3-hash')).toBe('b32309a26951912a987530c2f1f2f9e5');
    expect(forwarded.headers.get('x-ja4')).toBe('t13d1517h2_8daaf6152771_02713d6af862');
  });

  test('does not inject fingerprint headers when none are available', async () => {
    const upstream = originFetch();
    await handleRequest(new Request('https://shop.example/offer'), env(), upstream, 1_700_000_000);
    const forwarded = upstream.mock.calls[0][0] as Request;
    expect(forwarded.headers.get('x-ja3-hash')).toBeNull();
    expect(forwarded.headers.get('x-ja4')).toBeNull();
  });

  describe('resolveUpstreamOrigin (形态A：按 routingMode 选反代目标)', () => {
    const base = { ...manifest, rules: manifest.rules };
    test('smart：per-site manifest.origin 优先于全局 ORIGIN_URL', () => {
      expect(resolveUpstreamOrigin(base, env({ ORIGIN_URL: 'https://origin-a.example' }))).toBe('https://origin-a.example');
      expect(resolveUpstreamOrigin({ ...base, routingMode: 'smart' }, env({ ORIGIN_URL: 'https://origin-a.example' }))).toBe('https://origin-a.example');
      expect(resolveUpstreamOrigin(base, env({ ORIGIN_URL: undefined }))).toBe(undefined);
      expect(resolveUpstreamOrigin({ ...base, origin: 'https://origin-a.example' }, env({ ORIGIN_URL: undefined }))).toBe('https://origin-a.example');
      // 双站 smart 各自反代：manifest.origin 优先，即使全局 ORIGIN_URL 已配置。
      expect(resolveUpstreamOrigin({ ...base, routingMode: 'smart', origin: 'https://rrs-a.example' }, env({ ORIGIN_URL: 'https://origin-a.example' }))).toBe('https://rrs-a.example');
      expect(resolveUpstreamOrigin({ ...base, routingMode: 'smart', origin: 'https://rrs-b.example' }, env({ ORIGIN_URL: 'https://origin-a.example' }))).toBe('https://rrs-b.example');
    });

    test('force_site_a 全部进 A 站（绕过反爬）', () => {
      expect(resolveUpstreamOrigin({ ...base, routingMode: 'force_site_a' }, env({ ORIGIN_A_URL: 'https://direct-a.example' }))).toBe('https://direct-a.example');
    });

    test('force_site_b 全部进 B 站（绕过反爬）', () => {
      expect(resolveUpstreamOrigin({ ...base, routingMode: 'force_site_b' }, env({ ORIGIN_B_URL: 'https://origin-b.example' }))).toBe('https://origin-b.example');
    });

    test('force 模式缺 secret 时回落 smart 语义', () => {
      expect(resolveUpstreamOrigin({ ...base, routingMode: 'force_site_a' }, env({ ORIGIN_A_URL: undefined, ORIGIN_URL: 'https://origin-a.example' }))).toBe('https://origin-a.example');
    });
  });

  test('routingMode=force_site_a 时把请求反代到 A 站直达目标', async () => {
    const upstream = originFetch();
    await handleRequest(
      new Request('https://shop.example/offer'),
      env({ ORIGIN_A_URL: 'http://direct-a.example:8080', MANIFESTS: { get: vi.fn().mockResolvedValue({ ...manifest, routingMode: 'force_site_a' }) } }),
      upstream,
      1_700_000_000,
    );
    const forwarded = upstream.mock.calls[0][0] as Request;
    expect(forwarded.url).toBe('http://direct-a.example:8080/offer');
    expect(forwarded.headers.get('host')).toBeNull();
  });
});
