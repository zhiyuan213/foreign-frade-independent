import { describe, expect, test, vi } from 'vitest';

import { buildApp } from '../../apps/control-api/src/app.js';
import type { AuthResolver } from '../../apps/control-api/src/auth.js';
import { CloudflareKvManifestPublisher, type ManifestKvNamespace } from '../../apps/control-api/src/cloudflare-kv-publisher.js';
import { InMemoryControlRepository } from '../../apps/control-api/src/repository.js';
import { decodeContext, handleRequest, verifyContext } from '../../workers/router/src/index.js';

const ownerHeaders = { 'x-test-identity': 'owner-a' };

const authResolver: AuthResolver = {
  async resolve(request) {
    return request.headers['x-test-identity'] === 'owner-a'
      ? { userId: 'owner-1', workspaceId: 'workspace-a' }
      : null;
  },
};

class MemoryKv implements ManifestKvNamespace {
  private readonly values = new Map<string, string>();
  mismatchNextRead = false;

  async put(key: string, value: string): Promise<void> {
    this.values.set(key, value);
  }

  async get(key: string, type: 'text' | 'json' = 'text'): Promise<string | unknown | null> {
    const value = this.values.get(key);
    if (value === undefined) return null;
    if (type === 'json' && this.mismatchNextRead) {
      this.mismatchNextRead = false;
      return { siteId: 'site-a', releaseId: 'rel_wrong' };
    }
    return type === 'json' ? JSON.parse(value) as unknown : value;
  }

  async delete(key: string): Promise<void> {
    this.values.delete(key);
  }
}

describe('published routing release', () => {
  test('creates a 50/50 release, keeps a cookie visitor stable, signs context, and falls back to default', async () => {
    const repository = new InMemoryControlRepository();
    repository.addMembership('workspace-a', 'owner-1', 'Owner');
    const kv = new MemoryKv();
    const publisher = new CloudflareKvManifestPublisher(kv);
    const app = buildApp({ repository, publisher, authResolver });

    const site = (await app.inject({ method: 'POST', url: '/sites', headers: ownerHeaders, payload: { hostname: 'shop.example' } })).json<{ id: string }>();
    const defaultTarget = (await app.inject({ method: 'POST', url: `/sites/${site.id}/targets`, headers: ownerHeaders, payload: { wpPageId: 1, path: '/' } })).json<{ id: string }>();
    const variantA = (await app.inject({ method: 'POST', url: `/sites/${site.id}/targets`, headers: ownerHeaders, payload: { wpPageId: 2, path: '/offer-a' } })).json<{ id: string }>();
    const variantB = (await app.inject({ method: 'POST', url: `/sites/${site.id}/targets`, headers: ownerHeaders, payload: { wpPageId: 3, path: '/offer-b' } })).json<{ id: string }>();
    await repository.setDefaultPageTarget(site.id, defaultTarget.id);
    const rule = await app.inject({
      method: 'POST',
      url: `/sites/${site.id}/rules`,
      headers: ownerHeaders,
      payload: {
        priority: 100,
        definition: {
          match: { pathPrefix: '/offer', utm: { utm_source: ['google'] } },
          experimentId: 'offer-experiment',
          variants: [
            { id: 'a', pageTargetId: variantA.id, weight: 50 },
            { id: 'b', pageTargetId: variantB.id, weight: 50 },
          ],
        },
      },
    });
    expect(rule.statusCode).toBe(201);

    const release = await app.inject({ method: 'POST', url: `/sites/${site.id}/releases`, headers: ownerHeaders });
    expect(release.statusCode).toBe(201);
    const releaseBody = release.json<{ id: string; manifest: { releaseId: string; siteId: string; pageTargets: Record<string, { wpPageId: number }> } }>();
    expect(releaseBody.id).toMatch(/^rel_/);
    expect(releaseBody.manifest.releaseId).toBe(releaseBody.id);
    expect(releaseBody.manifest.pageTargets[defaultTarget.id]).toEqual({ wpPageId: 1 });
    expect(releaseBody.manifest.pageTargets[variantA.id]).toEqual({ wpPageId: 2 });
    expect(await kv.get('host:shop.example', 'json')).toMatchObject({ siteId: site.id, releaseId: releaseBody.id });

    const upstream = vi.fn(async (request: Request) => new Response('origin'));
    const request = (cookie: string) => new Request('https://shop.example/offer?utm_source=google', {
      headers: { cookie, 'user-agent': 'Mozilla/5.0 (iPhone) Mobile', 'accept-language': 'en-US' },
    });
    const first = await handleRequest(request('trs_visitor=fixed-visitor'), { MANIFESTS: kv, ROUTE_SECRET: 'test-secret' }, upstream, 1_700_000_000);
    const second = await handleRequest(request('trs_visitor=fixed-visitor'), { MANIFESTS: kv, ROUTE_SECRET: 'test-secret' }, upstream, 1_700_000_001);
    const firstToken = (upstream.mock.calls[0]?.[0] as Request).headers.get('x-trs-context');
    const secondToken = (upstream.mock.calls[1]?.[0] as Request).headers.get('x-trs-context');
    expect(first.status).toBe(200);
    expect(second.status).toBe(200);
    expect(firstToken).toBeTruthy();
    expect(secondToken).toBeTruthy();
    const firstDecision = decodeContext(firstToken!);
    const secondDecision = decodeContext(secondToken!);
    expect(firstDecision.decision).toMatchObject(secondDecision.decision);
    await expect(verifyContext(firstToken!, 'test-secret', 1_700_000_001)).resolves.toBe(true);
    expect(firstDecision.releaseId).toBe(releaseBody.id);
    expect(firstDecision.decision.pageTargetId).toMatch(/^target_[0-9a-f-]{36}$/);
    expect(Object.keys(releaseBody.manifest.pageTargets)).toContain(firstDecision.decision.pageTargetId);

    const fallbackUpstream = vi.fn(async (request: Request) => new Response('origin'));
    await handleRequest(new Request('https://shop.example/not-registered'), { MANIFESTS: kv, ROUTE_SECRET: 'test-secret' }, fallbackUpstream, 1_700_000_000);
    const fallbackToken = (fallbackUpstream.mock.calls[0]?.[0] as Request).headers.get('x-trs-context');
    expect(decodeContext(fallbackToken!).decision).toMatchObject({ pageTargetId: defaultTarget.id, releaseId: releaseBody.id });
  });

  test('rejects draft IDs and restores the prior release when KV verification fails', async () => {
    const kv = new MemoryKv();
    const publisher = new CloudflareKvManifestPublisher(kv);
    const previous = { siteId: 'site-a', releaseId: 'rel_previous', defaultPageTargetId: 'target-default', pageTargets: { 'target-default': { wpPageId: 1 } }, rules: [] } as const;
    await publisher.publish('SHOP.EXAMPLE', previous);
    await expect(publisher.publish('shop.example', { ...previous, releaseId: 'draft_123' })).rejects.toThrow('published release id required');
    kv.mismatchNextRead = true;
    await expect(publisher.publish('shop.example', { ...previous, releaseId: 'rel_next' })).rejects.toThrow('manifest verification failed');
    expect(await kv.get('host:shop.example', 'json')).toMatchObject({ releaseId: 'rel_previous', siteId: 'site-a' });
  });
});
