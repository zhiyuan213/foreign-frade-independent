import type { PublishedManifest, RequestContext, RoutingMode } from '@traffic-router/protocol';
import { decideRoute } from '@traffic-router/rule-engine';

const VISITOR_COOKIE = 'trs_visitor';
const COOKIE_MAX_AGE = 15_552_000;
const CONTEXT_TTL_SECONDS = 60;
const ROUTABLE_UTM_KEYS = [
  'utm_source',
  'utm_medium',
  'utm_campaign',
  'utm_content',
  'utm_term',
] as const;

export interface RouterManifest extends PublishedManifest {
  /** Optional origin override for deployments where the Worker is not on the origin host. */
  origin?: string;
}

export interface ManifestNamespace {
  get(key: string, type: 'json'): Promise<unknown>;
}

export interface RouterEnv {
  MANIFESTS: ManifestNamespace;
  /** ROUTE_SECRET is the deployment name used by the release plan; the longer alias is accepted for clarity. */
  ROUTE_SECRET?: string;
  ROUTER_HMAC_SECRET?: string;
  /** 反代目标（形态A 下指向 RRS 入口，走反爬网关；routingMode=smart 时使用）。 */
  ORIGIN_URL?: string;
  /** 反代目标：全部进 A 站（广告站），绕过反爬网关（routingMode=force_site_a 时使用）。 */
  ORIGIN_A_URL?: string;
  /** 反代目标：全部进 B 站（普货/合规站），绕过反爬网关（routingMode=force_site_b 时使用）。 */
  ORIGIN_B_URL?: string;
}

export interface SignedContext {
  siteId: string;
  decision: ReturnType<typeof decideRoute>;
  exp: number;
  // Flat fields keep the token consumable by the WordPress plugin as well.
  pageTargetId?: string;
  mode?: 'render' | 'redirect';
  releaseId?: string;
  ruleId?: string;
  experimentId?: string;
  variantId?: string;
}

type Fetcher = (request: Request) => Promise<Response>;

const defaultFetcher: Fetcher = (request) => fetch(request);

/** Cloudflare Worker entry point. */
const worker: ExportedHandler<RouterEnv> = {
  fetch(request, env) {
    return handleRequest(request, env);
  },
};

export default worker;

/**
 * Kept as a separately callable function so the complete edge decision can be tested
 * with Miniflare or a small fetch stub without changing the production entry point.
 */
export async function handleRequest(
  request: Request,
  env: RouterEnv,
  fetcher: Fetcher = defaultFetcher,
  nowSeconds = Math.floor(Date.now() / 1000),
): Promise<Response> {
  let visitor = readCookie(request.headers.get('cookie'), VISITOR_COOKIE);
  const isReturning = Boolean(visitor);
  let routedRequestSent = false;

  try {
    const manifest = await loadManifest(request, env);
    const context = buildRequestContext(request, manifest, visitor);
    visitor = context.visitorId;
    const decision = decideRoute(manifest, context);
    if (decision.mode === 'site_redirect') {
      if (!isPublicNavigation(request)) return fetcher(makeFallbackRequest(request));
      const hostname = decision.redirectSiteId && Object.hasOwn(manifest.redirectSites ?? {}, decision.redirectSiteId)
        ? manifest.redirectSites?.[decision.redirectSiteId]?.hostname : undefined;
      const source = new URL(request.url);
      if (!isSafeHostname(hostname) || hostname.toLowerCase() === source.hostname.toLowerCase()
        || decision.redirectSiteId === manifest.siteId) return fetcher(makeFallbackRequest(request));
      const destination = new URL(`https://${hostname}/`);
      for (const key of ROUTABLE_UTM_KEYS) {
        const value = source.searchParams.get(key);
        if (value !== null) destination.searchParams.set(key, value);
      }
      const response = new Response(null, { status: 302, headers: { location: destination.href, 'cache-control': 'private, no-store' } });
      if (!isReturning) response.headers.append('set-cookie', makeVisitorCookie(visitor));
      return response;
    }
    // A browser following a same-site WordPress redirect starts a new request.
    // Preserve an explicitly requested, registered page instead of replacing it
    // with the default page. An actual rule match always keeps precedence.
    if (!decision.ruleId) {
      const pageId = new URL(request.url).searchParams.get('page_id');
      if (pageId && /^[1-9]\d*$/.test(pageId)) {
        const target = Object.entries(manifest.pageTargets ?? {}).find(
          ([, value]) => Number.isSafeInteger(value.wpPageId) && value.wpPageId === Number(pageId),
        );
        if (target) decision.pageTargetId = target[0];
      }
    }
    const secret = env.ROUTER_HMAC_SECRET ?? env.ROUTE_SECRET;
    if (!secret) throw new Error('missing route signing secret');
    const signed = await signContext(
      { siteId: manifest.siteId, decision, exp: nowSeconds + CONTEXT_TTL_SECONDS, ...decision, mode: decision.mode },
      secret,
    );

    // Keep the incoming request untouched for transparent fallback. Constructing an
    // upstream Request from the original body can lock its stream, which would make a
    // later fallback unable to forward POST/PUT data after an upstream failure.
    const upstreamRequest = makeUpstreamRequest(
      request.clone() as unknown as Request,
      resolveUpstreamOrigin(manifest, env),
      signed,
      collectTlsFingerprints(request),
    );
    routedRequestSent = true;
    const upstream = await fetcher(upstreamRequest);
    const response = new Response(upstream.body, upstream);
    if (!isReturning) response.headers.append('set-cookie', makeVisitorCookie(visitor));
    return response;
  } catch {
    // A stale/malformed release, unavailable KV, invalid rule, or signing failure must
    // never prevent the origin from serving its normal page. Do not emit a partial token.
    // Once a non-idempotent request was sent to the routed origin, never send it a second
    // time: callers may have triggered a write before the response failed.
    if (routedRequestSent && request.method !== 'GET' && request.method !== 'HEAD') {
      return new Response('origin unavailable', { status: 502 });
    }
    return fetcher(makeFallbackRequest(request));
  }
}

function isSafeHostname(value: unknown): value is string {
  return typeof value === 'string' && value.length <= 253
    && !/[^a-z0-9.-]/i.test(value)
    && /^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/i.test(value);
}

function isPublicNavigation(request: Request): boolean {
  if (request.method !== 'GET' && request.method !== 'HEAD') return false;
  const mode = request.headers.get('sec-fetch-mode');
  const destination = request.headers.get('sec-fetch-dest');
  const accept = request.headers.get('accept');
  if (mode && mode !== 'navigate') return false;
  if (destination && !['document', 'iframe', 'frame'].includes(destination)) return false;
  if (accept && !/(?:text\/html|application\/xhtml\+xml|\*\/\*)/i.test(accept)) return false;
  const url = new URL(request.url);
  // Decode before checking so encoded WordPress infrastructure paths cannot bypass exclusion.
  const path = decodeURIComponent(url.pathname).toLowerCase();
  if (url.searchParams.has('rest_route')) return false;
  if (/^\/(?:wp-admin|wp-login\.php|wp-json|wp-cron\.php|wp-content|wp-includes|xmlrpc\.php|cdn-cgi)(?:\/|$)/.test(path)) return false;
  return !/\.(?:css|js|mjs|map|json|xml|txt|ico|png|jpe?g|gif|webp|avif|svg|bmp|woff2?|ttf|otf|eot|mp[34]|webm|wav|ogg|pdf|zip|gz|br)(?:\/)?$/.test(path);
}

async function loadManifest(request: Request, env: RouterEnv): Promise<RouterManifest> {
  const host = new URL(request.url).hostname.toLowerCase();
  let raw = await env.MANIFESTS.get(`host:${host}`, 'json');
  // www.* 无独立 manifest 时回落 apex（www.example.com → example.com 同一站点配置）。
  if (!raw && host.startsWith('www.')) {
    raw = await env.MANIFESTS.get(`host:${host.slice(4)}`, 'json');
  }
  const parsed = typeof raw === 'string' ? JSON.parse(raw) : raw;
  if (!isManifest(parsed)) throw new Error('invalid or missing host manifest');
  return parsed;
}

function isManifest(value: unknown): value is RouterManifest {
  if (!value || typeof value !== 'object') return false;
  const manifest = value as Partial<RouterManifest>;
  return (
    typeof manifest.siteId === 'string' &&
    typeof manifest.releaseId === 'string' &&
    typeof manifest.defaultPageTargetId === 'string' &&
    Array.isArray(manifest.rules)
  );
}

/**
 * 形态A：根据站点级 routingMode 决定反代目标。
 * - smart（或未配置）→ ORIGIN_URL ?? manifest.origin（走反爬网关 RRS）
 * - force_site_a        → ORIGIN_A_URL（全部进 A 站，绕过反爬）
 * - force_site_b        → ORIGIN_B_URL（全部进 B 站，绕过反爬）
 * 缺省回落到 smart 语义，与未接入该字段时行为一致。
 */
export function resolveUpstreamOrigin(manifest: RouterManifest, env: RouterEnv): string | undefined {
  // force 模式缺对应 secret 时回落 smart，避免反代到来访 hostname 造成自身递归。
  // per-site origin（manifest.origin）优先于全局 ORIGIN_URL：smart 双站各自反代到自己的 RRS。
  const fallback = manifest.origin ?? env.ORIGIN_URL;
  switch (manifest.routingMode) {
    case 'force_site_a':
      return env.ORIGIN_A_URL ?? fallback;
    case 'force_site_b':
      return env.ORIGIN_B_URL ?? fallback;
    case 'smart':
    default:
      return fallback;
  }
}

function buildRequestContext(
  request: Request,
  manifest: RouterManifest,
  visitorId: string | undefined,
): RequestContext {
  const url = new URL(request.url);
  const utm: Record<string, string> = {};
  for (const key of ROUTABLE_UTM_KEYS) {
    const value = url.searchParams.get(key);
    if (value !== null) utm[key] = value;
  }

  const id = visitorId || createVisitorId();
  const cf = (request as Request & { cf?: { country?: string } }).cf;
  const country = typeof cf?.country === 'string' && cf.country ? cf.country.toUpperCase() : null;
  return {
    path: url.pathname,
    utm,
    country,
    language: extractLanguage(request.headers.get('accept-language')),
    device: detectDevice(request.headers.get('user-agent')),
    visitorId: id,
    isReturning: Boolean(visitorId),
  };
}

function extractLanguage(header: string | null): string | null {
  const tag = header?.split(',')[0]?.split(';')[0]?.trim();
  if (!tag || tag === '*') return null;
  return tag.split('-')[0].toLowerCase();
}

/** Device classification intentionally uses only coarse browser capabilities. */
export function detectDevice(userAgent: string | null): RequestContext['device'] {
  const ua = userAgent ?? '';
  if (/ipad|tablet|android(?!.*mobile)/i.test(ua)) return 'tablet';
  if (/mobile|iphone|ipod|android.*mobile/i.test(ua)) return 'mobile';
  return 'desktop';
}

function createVisitorId(): string {
  if (typeof crypto.randomUUID === 'function') return crypto.randomUUID();
  const bytes = new Uint8Array(16);
  crypto.getRandomValues(bytes);
  return encodeBase64Url(bytes);
}

function readCookie(header: string | null, name: string): string | undefined {
  for (const pair of header?.split(';') ?? []) {
    const separator = pair.indexOf('=');
    if (separator < 0) continue;
    const key = pair.slice(0, separator).trim();
    if (key === name) {
      const value = pair.slice(separator + 1).trim();
      return value || undefined;
    }
  }
  return undefined;
}

function makeVisitorCookie(visitorId: string): string {
  return `${VISITOR_COOKIE}=${visitorId}; Max-Age=${COOKIE_MAX_AGE}; Path=/; HttpOnly; Secure; SameSite=Lax`;
}

/**
 * 形态 A 对接 RRS(Go, mode=http)：RRS 不自己终止 TLS，L2 指纹靠请求头消费。
 * Cloudflare 在 request.cf 上暴露 TLS ClientHello 指纹（ja3Hash / ja4），
 * 这里提取出来转成 RRS fingerprint.Classify 读取的 x-ja3-hash / x-ja4。
 * 兜底读取 cf-ja3 / cf-ja4 头，兼容其他前置边缘层已注入指纹的场景。
 * 注意：必须在 request.clone() 之前对原始 request 调用，clone 不会保留 cf 属性。
 */
interface TlsFingerprints {
  ja3?: string;
  ja4?: string;
}

function collectTlsFingerprints(request: Request): TlsFingerprints {
  const cf = (request as Request & { cf?: Record<string, unknown> }).cf;
  const ja3 = typeof cf?.ja3Hash === 'string' && cf.ja3Hash
    ? cf.ja3Hash
    : request.headers.get('cf-ja3');
  const ja4 = typeof cf?.ja4 === 'string' && cf.ja4
    ? cf.ja4
    : request.headers.get('cf-ja4');
  const out: TlsFingerprints = {};
  if (ja3) out.ja3 = ja3;
  if (ja4) out.ja4 = ja4;
  return out;
}

function makeUpstreamRequest(request: Request, origin: string | undefined, token: string, fingerprints: TlsFingerprints = {}): Request {
  let target = new URL(request.url);
  if (origin) {
    const originUrl = new URL(origin);
    target = new URL(request.url);
    target.protocol = originUrl.protocol;
    target.host = originUrl.host;
    if (originUrl.pathname !== '/') {
      target.pathname = `${originUrl.pathname.replace(/\/$/, '')}${target.pathname}`;
    }
  }
  const headers = new Headers(request.headers);
  // Let Fetch derive Host from the selected origin URL instead of carrying the
  // visitor-facing hostname into a request to a different upstream hostname.
  headers.delete('host');
  // 注入 TLS 指纹头给下游 RRS 做 L2 打分（形态 A）。
  if (fingerprints.ja3) headers.set('x-ja3-hash', fingerprints.ja3);
  if (fingerprints.ja4) headers.set('x-ja4', fingerprints.ja4);
  headers.set('x-trs-context', token);
  const body = requestBody(request);
  const init: RequestInit & { duplex?: 'half' } = { method: request.method, headers, body, redirect: 'manual' };
  // Node's Fetch implementation requires an explicit duplex mode for streamed
  // request bodies. Cloudflare ignores this standard-compatible hint.
  if (body !== undefined && body !== null) init.duplex = 'half';
  return new Request(target, init);
}

function makeFallbackRequest(request: Request): Request {
  const headers = new Headers(request.headers);
  headers.delete('x-trs-context');
  const body = requestBody(request.clone() as unknown as Request);
  const init: RequestInit & { duplex?: 'half' } = { method: request.method, headers, body, redirect: 'manual' };
  if (body !== undefined && body !== null) init.duplex = 'half';
  return new Request(request.url, init);
}

function requestBody(request: Request): BodyInit | null | undefined {
  // GET/HEAD requests cannot carry a body. Other methods use the original stream.
  return request.method === 'GET' || request.method === 'HEAD' ? undefined : request.body;
}

export async function signContext(context: SignedContext, secret: string): Promise<string> {
  const encodedPayload = encodeBase64Url(new TextEncoder().encode(JSON.stringify(context)));
  const signature = await hmac(encodedPayload, secret);
  return `${encodedPayload}.${encodeBase64Url(signature)}`;
}

export function decodeContext(token: string): SignedContext {
  const [encodedPayload, encodedSignature] = token.split('.');
  if (!encodedPayload || !encodedSignature || token.split('.').length !== 2) throw new Error('invalid context token');
  const decoded = JSON.parse(new TextDecoder().decode(decodeBase64Url(encodedPayload))) as SignedContext;
  if (typeof decoded.siteId !== 'string' || typeof decoded.exp !== 'number' || !decoded.decision) {
    throw new Error('invalid context payload');
  }
  return decoded;
}

export async function verifyContext(token: string, secret: string, nowSeconds = Math.floor(Date.now() / 1000)): Promise<boolean> {
  try {
    const [encodedPayload, encodedSignature] = token.split('.');
    const expected = await hmac(encodedPayload, secret);
    const actual = decodeBase64Url(encodedSignature);
    if (actual.length !== expected.length) return false;
    let difference = 0;
    for (let index = 0; index < expected.length; index += 1) difference |= expected[index] ^ actual[index];
    const payload = decodeContext(token);
    return difference === 0 && payload.exp > nowSeconds;
  } catch {
    return false;
  }
}

async function hmac(value: string, secret: string): Promise<Uint8Array> {
  const key = await crypto.subtle.importKey(
    'raw',
    new TextEncoder().encode(secret),
    { name: 'HMAC', hash: 'SHA-256' },
    false,
    ['sign'],
  );
  return new Uint8Array(await crypto.subtle.sign('HMAC', key, new TextEncoder().encode(value)));
}

function encodeBase64Url(bytes: Uint8Array): string {
  let binary = '';
  for (const byte of bytes) binary += String.fromCharCode(byte);
  return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/g, '');
}

function decodeBase64Url(value: string): Uint8Array {
  const normalized = value.replace(/-/g, '+').replace(/_/g, '/');
  const padded = normalized + '='.repeat((4 - (normalized.length % 4)) % 4);
  const binary = atob(padded);
  const bytes = new Uint8Array(binary.length);
  for (let index = 0; index < binary.length; index += 1) bytes[index] = binary.charCodeAt(index);
  return bytes;
}
