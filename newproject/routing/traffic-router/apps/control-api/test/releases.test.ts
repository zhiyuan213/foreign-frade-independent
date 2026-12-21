import { describe, expect, test, vi } from 'vitest';
import { getTableConfig } from 'drizzle-orm/pg-core';

import { buildApp, type ManifestPublisher } from '../src/app.js';
import type { AuthResolver } from '../src/auth.js';
import { InMemoryControlRepository } from '../src/repository.js';
import type { PublishedManifest } from '@traffic-router/protocol';
import { memberships, releases, sites } from '../src/db/schema.js';

const ownerHeaders = { 'x-test-identity': 'owner-a' };
const operatorHeaders = { 'x-test-identity': 'operator-a' };
const analystHeaders = { 'x-test-identity': 'analyst-a' };
const viewerHeaders = { 'x-test-identity': 'viewer-a' };
const otherWorkspaceHeaders = { 'x-test-identity': 'viewer-b' };

const testAuthResolver: AuthResolver = {
  async resolve(request) {
    const identity = request.headers['x-test-identity'];
    if (identity === 'owner-a') return { userId: 'owner-1', workspaceId: 'workspace-a' };
    if (identity === 'operator-a') return { userId: 'operator-1', workspaceId: 'workspace-a' };
    if (identity === 'analyst-a') return { userId: 'analyst-1', workspaceId: 'workspace-a' };
    if (identity === 'viewer-a') return { userId: 'viewer-1', workspaceId: 'workspace-a' };
    if (identity === 'viewer-b') return { userId: 'viewer-2', workspaceId: 'workspace-b' };
    if (identity === 'unlisted-a') return { userId: 'unlisted-1', workspaceId: 'workspace-a' };
    return null;
  },
};

class FakePublisher implements ManifestPublisher {
  readonly calls: Array<{ hostname: string; manifest: unknown }> = [];

  async publish(hostname: string, manifest: unknown): Promise<void> {
    this.calls.push({ hostname, manifest });
  }
}

class MutatingPublisher implements ManifestPublisher {
  frozen = false;

  async publish(_hostname: string, manifest: PublishedManifest): Promise<void> {
    this.frozen = Object.isFrozen(manifest) && Object.isFrozen(manifest.rules) && Object.isFrozen(manifest.rules[0]) && Object.isFrozen(manifest.rules[0]?.action);
    try {
      const action = manifest.rules[0]?.action;
      if (action) action.pageTargetId = 'tampered-target';
    } catch {
      // A publisher must not be able to mutate the release snapshot.
    }
  }
}

function createFixture() {
  const repository = new InMemoryControlRepository();
  repository.addMembership('workspace-a', 'owner-1', 'Owner');
  repository.addMembership('workspace-a', 'operator-1', 'Operator');
  repository.addMembership('workspace-a', 'analyst-1', 'Analyst');
  repository.addMembership('workspace-a', 'viewer-1', 'Viewer');
  repository.addMembership('workspace-b', 'viewer-2', 'Viewer');
  const publisher = new FakePublisher();
  return { app: buildApp({ repository, publisher, authResolver: testAuthResolver }), repository, publisher };
}

async function createSite(app: ReturnType<typeof buildApp>, hostname = 'example.com'): Promise<string> {
  const response = await app.inject({ method: 'POST', url: '/sites', headers: ownerHeaders, payload: { hostname } });
  expect(response.statusCode).toBe(201);
  return response.json<{ id: string }>().id;
}

async function createTarget(app: ReturnType<typeof buildApp>, siteId: string, path = '/'): Promise<string> {
  const response = await app.inject({ method: 'POST', url: `/sites/${siteId}/targets`, headers: ownerHeaders, payload: { wpPageId: 1, path } });
  expect(response.statusCode).toBe(201);
  return response.json<{ id: string }>().id;
}

describe('control-plane releases', () => {
  test('does not expose event site keys to non-Owner site listings', async () => {
    const { app } = createFixture();
    await createSite(app, 'public-site.example');

    const ownerSites = await app.inject({ method: 'GET', url: '/sites', headers: ownerHeaders });
    const viewerSites = await app.inject({ method: 'GET', url: '/sites', headers: viewerHeaders });

    expect(ownerSites.statusCode).toBe(200);
    expect(ownerSites.json<Array<{ eventSiteKey?: string }>>()[0]?.eventSiteKey).toMatch(/^sitekey_/);
    expect(viewerSites.statusCode).toBe(200);
    expect(viewerSites.json<Array<Record<string, unknown>>>()[0]).not.toHaveProperty('eventSiteKey');
  });

  async function readyRelease() {
    const fixture = createFixture();
    const siteId = await createSite(fixture.app);
    const targetId = await createTarget(fixture.app, siteId);
    await fixture.repository.setDefaultPageTarget(siteId, targetId);
    const rule = await fixture.repository.createRule(siteId, 1, { match: {}, action: { type: 'render', pageTargetId: targetId } });
    return { ...fixture, siteId, targetId, rule };
  }

  test('retains published rules when adding a draft and when publishing without changes', async () => {
    const { app, repository, siteId, targetId, rule } = await readyRelease();
    const publish = () => app.inject({ method: 'POST', url: `/sites/${siteId}/releases`, headers: ownerHeaders });
    const first = (await publish()).json();
    const secondRule = await repository.createRule(siteId, 2, { match: {}, action: { type: 'render', pageTargetId: targetId } });
    const second = (await publish()).json();
    expect(second.manifest.rules.map((entry: { id: string }) => entry.id)).toEqual([rule.id, secondRule.id]);
    expect(second.previousReleaseId).toBe(first.id);
    const third = (await publish()).json();
    expect(third.manifest.rules).toEqual(second.manifest.rules);
    expect(third.previousReleaseId).toBe(second.id);
  });

  test('persists a pending snapshot and rule states before distribution', async () => {
    const { app, repository, publisher, siteId } = await readyRelease();
    let snapshotAtPublish: unknown;
    let draftsAtPublish: unknown;
    vi.spyOn(publisher, 'publish').mockImplementation(async () => {
      snapshotAtPublish = await repository.listReleases(siteId);
      draftsAtPublish = await repository.listDraftRules(siteId);
    });
    const response = await app.inject({ method: 'POST', url: `/sites/${siteId}/releases`, headers: ownerHeaders });
    expect(snapshotAtPublish).toEqual([expect.objectContaining({ distributionStatus: 'pending', distributionError: null })]);
    expect(draftsAtPublish).toEqual([]);
    expect(response.statusCode).toBe(201);
    expect(response.json().distributionStatus).toBe('published');
  });

  test('records publisher failures and retries the same immutable release', async () => {
    const { app, repository, publisher, siteId } = await readyRelease();
    const publish = vi.spyOn(publisher, 'publish').mockRejectedValueOnce(new Error('edge unavailable'));
    const response = await app.inject({ method: 'POST', url: `/sites/${siteId}/releases`, headers: ownerHeaders });
    expect(response.statusCode).toBe(502);
    const [saved] = await repository.listReleases(siteId);
    expect(saved).toMatchObject({ distributionStatus: 'failed', distributionError: 'edge unavailable' });
    const retry = await app.inject({ method: 'POST', url: `/sites/${siteId}/releases/${saved!.id}/retry`, headers: ownerHeaders });
    expect(retry.statusCode).toBe(200);
    expect(retry.json()).toMatchObject({ id: saved!.id, manifest: saved!.manifest, previousReleaseId: saved!.previousReleaseId, distributionStatus: 'published', distributionError: null });
    expect(await repository.listReleases(siteId)).toHaveLength(1);
    expect(publish).toHaveBeenCalledTimes(2);
  });

  test('does not distribute if release persistence fails', async () => {
    const { app, repository, publisher, siteId } = await readyRelease();
    vi.spyOn(repository, 'createRelease').mockRejectedValueOnce(new Error('database unavailable'));
    const response = await app.inject({ method: 'POST', url: `/sites/${siteId}/releases`, headers: ownerHeaders });
    expect(response.statusCode).toBe(500);
    expect(publisher.calls).toEqual([]);
    expect(await repository.listReleases(siteId)).toEqual([]);
    expect(await repository.listDraftRules(siteId)).toHaveLength(1);
  });

  test('retains the pending snapshot when delivery acknowledgement cannot be saved and allows retry', async () => {
    const { app, repository, publisher, siteId } = await readyRelease();
    vi.spyOn(repository, 'setReleaseDistribution').mockRejectedValueOnce(new Error('database unavailable'));
    const response = await app.inject({ method: 'POST', url: `/sites/${siteId}/releases`, headers: ownerHeaders });
    expect(response.statusCode).toBe(500);
    const [saved] = await repository.listReleases(siteId);
    expect(saved?.distributionStatus).toBe('pending');
    expect(publisher.calls).toHaveLength(1);
    const retry = await app.inject({ method: 'POST', url: `/sites/${siteId}/releases/${saved!.id}/retry`, headers: ownerHeaders });
    expect(retry.statusCode).toBe(200);
    expect(retry.json().manifest).toEqual(saved!.manifest);
    expect(publisher.calls).toHaveLength(2);
  });

  test('retry enforces ownership, workspace isolation, latest version and idempotence', async () => {
    const { app, publisher, siteId } = await readyRelease();
    vi.spyOn(publisher, 'publish').mockRejectedValueOnce(new Error('edge unavailable'));
    const first = (await app.inject({ method: 'POST', url: `/sites/${siteId}/releases`, headers: ownerHeaders })).json();
    for (const [headers, status] of [[operatorHeaders, 403], [otherWorkspaceHeaders, 404]] as const) {
      const response = await app.inject({ method: 'POST', url: `/sites/${siteId}/releases/${first.id}/retry`, headers });
      expect(response.statusCode).toBe(status);
    }
    const second = (await app.inject({ method: 'POST', url: `/sites/${siteId}/releases`, headers: ownerHeaders })).json();
    const stale = await app.inject({ method: 'POST', url: `/sites/${siteId}/releases/${first.id}/retry`, headers: ownerHeaders });
    expect(stale.statusCode).toBe(409);
    const completed = await app.inject({ method: 'POST', url: `/sites/${siteId}/releases/${second.id}/retry`, headers: ownerHeaders });
    expect(completed.statusCode).toBe(200);
    expect(publisher.publish).toHaveBeenCalledTimes(2);
  });

  test('owner rolls back only to a same-site published historical release and audits the action', async () => {
    const { app, repository, publisher, siteId } = await readyRelease();
    const first = (await app.inject({ method: 'POST', url: `/sites/${siteId}/releases`, headers: ownerHeaders })).json();
    const second = (await app.inject({ method: 'POST', url: `/sites/${siteId}/releases`, headers: ownerHeaders })).json();

    const response = await app.inject({ method: 'POST', url: `/sites/${siteId}/releases/${first.id}/rollback`, headers: ownerHeaders });

    expect(response.statusCode).toBe(200);
    expect(response.json()).toMatchObject({ id: first.id, distributionStatus: 'published' });
    expect(publisher.calls.at(-1)).toMatchObject({ hostname: 'example.com', manifest: first.manifest });
    expect(await repository.listAuditLogs()).toEqual(expect.arrayContaining([
      expect.objectContaining({ action: 'release.rollback', siteId, releaseId: first.id, actorUserId: 'owner-1', outcome: 'success' }),
    ]));
    expect(second.id).not.toBe(first.id);
  });

  test('rollback moves the single current release and allows retry and a later rollback', async () => {
    const { app, repository, publisher, siteId } = await readyRelease();
    const first = (await app.inject({ method: 'POST', url: `/sites/${siteId}/releases`, headers: ownerHeaders })).json();
    const second = (await app.inject({ method: 'POST', url: `/sites/${siteId}/releases`, headers: ownerHeaders })).json();

    const rollbackToFirst = await app.inject({ method: 'POST', url: `/sites/${siteId}/releases/${first.id}/rollback`, headers: ownerHeaders });
    expect(rollbackToFirst.statusCode).toBe(200);
    expect(rollbackToFirst.json()).toMatchObject({ id: first.id, distributionStatus: 'published', isCurrent: true });
    expect(await repository.listReleases(siteId)).toEqual(expect.arrayContaining([
      expect.objectContaining({ id: first.id, distributionStatus: 'published', isCurrent: true }),
      expect.objectContaining({ id: second.id, distributionStatus: 'published', isCurrent: false }),
    ]));

    const retrySecond = await app.inject({ method: 'POST', url: `/sites/${siteId}/releases/${second.id}/retry`, headers: ownerHeaders });
    expect(retrySecond.statusCode).toBe(200);
    expect(retrySecond.json()).toMatchObject({ id: second.id, distributionStatus: 'published', isCurrent: true });
    expect(await repository.listReleases(siteId)).toEqual(expect.arrayContaining([
      expect.objectContaining({ id: first.id, isCurrent: false }),
      expect.objectContaining({ id: second.id, isCurrent: true }),
    ]));

    const rollbackAgain = await app.inject({ method: 'POST', url: `/sites/${siteId}/releases/${first.id}/rollback`, headers: ownerHeaders });
    expect(rollbackAgain.statusCode).toBe(200);
    expect(rollbackAgain.json()).toMatchObject({ id: first.id, distributionStatus: 'published', isCurrent: true });
    expect(publisher.calls.at(-1)).toMatchObject({ hostname: 'example.com', manifest: first.manifest });
  });

  test('rollback restores the prior KV pointer when current promotion cannot commit', async () => {
    const { app, repository, publisher, siteId } = await readyRelease();
    const first = (await app.inject({ method: 'POST', url: `/sites/${siteId}/releases`, headers: ownerHeaders })).json();
    const second = (await app.inject({ method: 'POST', url: `/sites/${siteId}/releases`, headers: ownerHeaders })).json();
    vi.spyOn(repository, 'setReleaseDistribution').mockRejectedValueOnce(new Error('database unavailable'));

    const response = await app.inject({ method: 'POST', url: `/sites/${siteId}/releases/${first.id}/rollback`, headers: ownerHeaders });

    expect(response.statusCode).toBe(502);
    expect(await repository.listReleases(siteId)).toEqual(expect.arrayContaining([
      expect.objectContaining({ id: first.id, isCurrent: false }),
      expect.objectContaining({ id: second.id, isCurrent: true }),
    ]));
    expect(publisher.calls.at(-1)).toMatchObject({ hostname: 'example.com', manifest: second.manifest });
  });

  test('rollback rejects an unpublished historical release and non-owner callers', async () => {
    const { app, repository, siteId } = await readyRelease();
    const first = (await app.inject({ method: 'POST', url: `/sites/${siteId}/releases`, headers: ownerHeaders })).json();
    const second = (await app.inject({ method: 'POST', url: `/sites/${siteId}/releases`, headers: ownerHeaders })).json();
    await repository.setReleaseDistribution(first.id, 'failed', 'not published');

    expect((await app.inject({ method: 'POST', url: `/sites/${siteId}/releases/${first.id}/rollback`, headers: ownerHeaders })).statusCode).toBe(409);
    expect((await app.inject({ method: 'POST', url: `/sites/${siteId}/releases/${second.id}/rollback`, headers: operatorHeaders })).statusCode).toBe(403);
    expect(await repository.listAuditLogs()).toEqual(expect.arrayContaining([
      expect.objectContaining({ action: 'permission.denied', actorUserId: 'operator-1', outcome: 'denied' }),
    ]));
  });

  test.each([2147483648, -2147483649])('rejects PostgreSQL integer overflow %s at the API boundary', async (value) => {
    const { app, siteId, targetId } = await readyRelease();
    const target = await app.inject({ method: 'POST', url: `/sites/${siteId}/targets`, headers: ownerHeaders, payload: { wpPageId: value, path: '/' } });
    const rule = await app.inject({ method: 'POST', url: `/sites/${siteId}/rules`, headers: ownerHeaders, payload: { priority: value, definition: { match: {}, action: { type: 'render', pageTargetId: targetId } } } });
    expect(target.statusCode).toBe(400);
    expect(rule.statusCode).toBe(400);
  });

  test('only maps duplicate hostnames to conflict, not other repository failures', async () => {
    const { app, repository } = createFixture();
    await createSite(app);
    const duplicate = await app.inject({ method: 'POST', url: '/sites', headers: ownerHeaders, payload: { hostname: 'example.com' } });
    expect(duplicate.statusCode).toBe(409);
    vi.spyOn(repository, 'createSite').mockRejectedValueOnce(new Error('database unavailable'));
    const failure = await app.inject({ method: 'POST', url: '/sites', headers: ownerHeaders, payload: { hostname: 'other.example' } });
    expect(failure.statusCode).toBe(500);
  });

  test('rejects a rule that references an unregistered target', async () => {
    const { app } = createFixture();
    const siteId = await createSite(app);
    const response = await app.inject({ method: 'POST', url: `/sites/${siteId}/rules`, headers: ownerHeaders, payload: { priority: 1, definition: { match: {}, action: { type: 'render', pageTargetId: 'missing' } } } });
    expect(response.statusCode).toBe(400);
  });

  test('rejects a rule that references a disabled target', async () => {
    const { app, repository } = createFixture();
    const siteId = await createSite(app);
    const targetId = await createTarget(app, siteId);
    await repository.setTargetEnabled(targetId, false);
    const response = await app.inject({ method: 'POST', url: `/sites/${siteId}/rules`, headers: ownerHeaders, payload: { priority: 1, definition: { match: {}, action: { type: 'render', pageTargetId: targetId } } } });
    expect(response.statusCode).toBe(400);
  });

  test('rejects experiment variants that do not total 100 or have unsafe weights', async () => {
    const { app } = createFixture();
    const siteId = await createSite(app);
    const targetId = await createTarget(app, siteId);
    for (const variants of [[{ id: 'a', weight: 99, pageTargetId: targetId }], [{ id: 'a', weight: 0, pageTargetId: targetId }, { id: 'b', weight: 100, pageTargetId: targetId }]]) {
      const response = await app.inject({ method: 'POST', url: `/sites/${siteId}/rules`, headers: ownerHeaders, payload: { priority: 1, definition: { match: {}, experimentId: 'experiment', variants } } });
      expect(response.statusCode).toBe(400);
    }
  });

  test('rejects external paths and prohibited signal fields', async () => {
    const { app } = createFixture();
    const invalidSite = await app.inject({ method: 'POST', url: '/sites', headers: ownerHeaders, payload: { hostname: 'https://example.com/a' } });
    expect(invalidSite.statusCode).toBe(400);
    const siteId = await createSite(app);
    const invalidPath = await app.inject({ method: 'POST', url: `/sites/${siteId}/targets`, headers: ownerHeaders, payload: { wpPageId: 1, path: 'https://evil.example' } });
    expect(invalidPath.statusCode).toBe(400);
    const targetId = await createTarget(app, siteId);
    const forbidden = await app.inject({ method: 'POST', url: `/sites/${siteId}/rules`, headers: ownerHeaders, payload: { priority: 1, definition: { match: { userAgent: ['bot'] }, action: { type: 'redirect', pageTargetId: targetId } } } });
    expect(forbidden.statusCode).toBe(400);
  });

  test('owner publishes an immutable manifest through the publisher', async () => {
    const { app, repository, publisher } = createFixture();
    const siteId = await createSite(app, 'EXAMPLE.COM');
    const targetId = await createTarget(app, siteId, '/home');
    await repository.setDefaultPageTarget(siteId, targetId);
    const rule = await app.inject({ method: 'POST', url: `/sites/${siteId}/rules`, headers: ownerHeaders, payload: { priority: 10, definition: { match: { pathPrefix: '/offer' }, action: { type: 'render', pageTargetId: targetId } } } });
    expect(rule.statusCode).toBe(201);
    const release = await app.inject({ method: 'POST', url: `/sites/${siteId}/releases`, headers: ownerHeaders });
    expect(release.statusCode).toBe(201);
    const manifest = release.json<{ manifest: { releaseId: string; defaultPageTargetId: string; pageTargets: Record<string, { wpPageId: number }>; rules: Array<{ priority: number }> } }>().manifest;
    expect(manifest.releaseId).toMatch(/^rel_/);
    expect(manifest.defaultPageTargetId).toBe(targetId);
    expect(manifest.pageTargets[targetId]).toEqual({ wpPageId: 1 });
    expect(manifest.rules).toEqual([{ id: expect.any(String), priority: 10, match: { pathPrefix: '/offer' }, action: { type: 'render', pageTargetId: targetId } }]);
    expect(publisher.calls).toHaveLength(1);
    expect(publisher.calls[0]?.hostname).toBe('example.com');
    const releases = await app.inject({ method: 'GET', url: `/sites/${siteId}/releases`, headers: ownerHeaders });
    expect(releases.json<Array<{ manifest: unknown }>>()[0]?.manifest).toEqual(manifest);
  });

  test('operator cannot publish a release', async () => {
    const { app, repository } = createFixture();
    const siteId = await createSite(app);
    const response = await app.inject({ method: 'POST', url: `/sites/${siteId}/releases`, headers: operatorHeaders });
    expect(response.statusCode).toBe(403);
    expect(await repository.listAuditLogs()).toEqual(expect.arrayContaining([
      expect.objectContaining({ action: 'permission.denied', actorUserId: 'operator-1', siteId }),
    ]));
  });

  test.each(['targets', 'releases'] as const)('does not reveal %s for a site in a different workspace', async (resource) => {
    const { app } = createFixture();
    const siteId = await createSite(app);
    const response = await app.inject({ method: 'GET', url: `/sites/${siteId}/${resource}`, headers: otherWorkspaceHeaders });
    expect(response.statusCode).toBe(404);
  });

  test.each(['targets', 'rules', 'releases'] as const)('returns 404 for low-privilege cross-workspace %s mutation attempts', async (operation) => {
    const { app } = createFixture();
    const siteId = await createSite(app);
    const payload = operation === 'targets'
      ? { wpPageId: 1, path: '/hidden' }
      : operation === 'rules'
        ? { priority: 1, definition: { match: {}, action: { type: 'render', pageTargetId: 'missing' } } }
        : undefined;
    const response = await app.inject({ method: 'POST', url: `/sites/${siteId}/${operation}`, headers: otherWorkspaceHeaders, payload });
    expect(response.statusCode).toBe(404);
  });

  test('allows only Owner and Operator to list targets after resolving the site', async () => {
    const { app } = createFixture();
    const siteId = await createSite(app);
    for (const headers of [ownerHeaders, operatorHeaders]) {
      const response = await app.inject({ method: 'GET', url: `/sites/${siteId}/targets`, headers });
      expect(response.statusCode).toBe(200);
    }
    for (const headers of [analystHeaders, viewerHeaders]) {
      const response = await app.inject({ method: 'GET', url: `/sites/${siteId}/targets`, headers });
      expect(response.statusCode).toBe(403);
    }
  });

  test('does not accept client-supplied Owner headers as an authenticated identity', async () => {
    const { app } = createFixture();
    const response = await app.inject({ method: 'POST', url: '/sites', headers: { 'x-user-id': 'attacker', 'x-workspace-id': 'workspace-a', 'x-role': 'Owner' }, payload: { hostname: 'attacker.example' } });
    expect(response.statusCode).toBe(401);
  });

  test('does not elevate a verified Viewer when the client forges an Owner role header', async () => {
    const { app } = createFixture();
    const response = await app.inject({ method: 'POST', url: '/sites', headers: { ...viewerHeaders, 'x-role': 'Owner' }, payload: { hostname: 'attacker.example' } });
    expect(response.statusCode).toBe(403);
  });

  test('rejects a verified identity without a workspace membership', async () => {
    const { app } = createFixture();
    const response = await app.inject({ method: 'GET', url: '/sites', headers: { 'x-test-identity': 'unlisted-a' } });
    expect(response.statusCode).toBe(401);
  });

  test('keeps the saved release unchanged when a publisher attempts nested mutation', async () => {
    const repository = new InMemoryControlRepository();
    repository.addMembership('workspace-a', 'owner-1', 'Owner');
    const publisher = new MutatingPublisher();
    const app = buildApp({ repository, publisher, authResolver: testAuthResolver });
    const siteId = await createSite(app);
    const targetId = await createTarget(app, siteId, '/home');
    await repository.setDefaultPageTarget(siteId, targetId);
    await app.inject({ method: 'POST', url: `/sites/${siteId}/rules`, headers: ownerHeaders, payload: { priority: 10, definition: { match: { pathPrefix: '/offer' }, action: { type: 'render', pageTargetId: targetId } } } });
    const release = await app.inject({ method: 'POST', url: `/sites/${siteId}/releases`, headers: ownerHeaders });
    expect(release.statusCode).toBe(201);
    expect(publisher.frozen).toBe(true);
    const releases = await app.inject({ method: 'GET', url: `/sites/${siteId}/releases`, headers: ownerHeaders });
    expect(releases.json<Array<{ manifest: PublishedManifest }>>()[0]?.manifest.rules[0]?.action?.pageTargetId).toBe(targetId);
  });

  test('defensively copies nested manifests returned from release repository create and list operations', async () => {
    const repository = new InMemoryControlRepository();
    const manifest: PublishedManifest = {
      siteId: 'site-1',
      releaseId: 'rel_1',
      defaultPageTargetId: 'target-1',
      rules: [{ id: 'rule-1', priority: 1, match: {}, action: { type: 'render', pageTargetId: 'target-1' } }],
    };
    const created = await repository.createRelease({
      id: 'rel_1',
      siteId: 'site-1',
      manifest,
      createdByUserId: 'owner-1',
      previousReleaseId: null,
    });

    manifest.rules[0]!.action!.pageTargetId = 'input-tampered';
    created.manifest.rules[0]!.action!.pageTargetId = 'create-result-tampered';
    const listed = await repository.listReleases('site-1');
    listed[0]!.manifest.rules[0]!.action!.pageTargetId = 'list-result-tampered';

    const reloaded = await repository.listReleases('site-1');
    expect(reloaded[0]?.manifest.rules[0]?.action?.pageTargetId).toBe('target-1');
  });

  test('refuses a disabled target as the default page target', async () => {
    const repository = new InMemoryControlRepository();
    const site = await repository.createSite('workspace-a', 'defaults.example');
    const target = await repository.createTarget(site.id, 1, '/home');
    await repository.setTargetEnabled(target.id, false);

    await expect(repository.setDefaultPageTarget(site.id, target.id)).rejects.toThrow('target not found for site');
  });

  test('declares composite membership and release-chain foreign-key integrity in Drizzle', () => {
    const membershipConfig = getTableConfig(memberships);
    expect(membershipConfig.primaryKeys).toHaveLength(1);
    expect(membershipConfig.primaryKeys[0]?.getName()).toBe('memberships_workspace_user_pk');
    expect(membershipConfig.primaryKeys[0]?.columns.map((column) => column.name)).toEqual(['workspace_id', 'user_id']);

    const siteForeignKeys = getTableConfig(sites).foreignKeys;
    expect(siteForeignKeys.map((foreignKey) => foreignKey.getName())).toContain('sites_default_page_target_fk');
    const releaseForeignKeys = getTableConfig(releases).foreignKeys;
    expect(releaseForeignKeys.map((foreignKey) => foreignKey.getName())).toContain('releases_previous_release_fk');
  });

  test('normalizes hostnames and rejects paths containing a host or query', async () => {
    const { app } = createFixture();
    const siteId = await createSite(app, 'WWW.Example.COM');
    const sites = await app.inject({ method: 'GET', url: '/sites', headers: ownerHeaders });
    expect(sites.json<Array<{ hostname: string }>>()[0]?.hostname).toBe('www.example.com');
    for (const path of ['/valid?x=1', '//evil.example/path', 'relative']) {
      const response = await app.inject({ method: 'POST', url: `/sites/${siteId}/targets`, headers: ownerHeaders, payload: { wpPageId: 1, path } });
      expect(response.statusCode).toBe(400);
    }
  });
});
