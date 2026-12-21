import { randomUUID } from 'node:crypto';
import { describe, expect, test, vi } from 'vitest';
import { buildApp } from '../src/app.js';
import { InMemoryControlRepository } from '../src/repository.js';

async function fixture() {
  const repository = new InMemoryControlRepository();
  for (const role of ['Owner', 'Operator', 'Viewer'] as const) repository.addMembership('team', role, role);
  repository.addMembership('other-team', 'outsider', 'Owner');
  const publisher = { publish: vi.fn(async () => {}) };
  const app = buildApp({ repository, publisher, authResolver: {
    async resolve(req) {
      const userId = req.headers['x-test-user'];
      return typeof userId === 'string' ? { userId, workspaceId: userId === 'outsider' ? 'other-team' : 'team' } : null;
    },
  } });
  const site = await repository.createSite('team', 'edit.example');
  const otherSite = await repository.createSite('team', 'other.example');
  const home = await repository.createTarget(site.id, 4, '/');
  const variant = await repository.createTarget(site.id, 6, '/');
  const foreign = await repository.createTarget(otherSite.id, 4, '/');
  await repository.setDefaultPageTarget(site.id, home.id);
  const definition = { match: { pathPrefix: '/offer/' }, action: { type: 'render', pageTargetId: variant.id } };
  const rule = await repository.createRule(site.id, 100, definition);
  const path = `/sites/${site.id}/rules/${rule.id}`;
  const headers = { 'x-test-user': 'Owner' };
  return { app, repository, publisher, site, otherSite, home, variant, foreign, rule, path, headers };
}

describe('rule editing and deletion', () => {
  test.each(['Owner', 'Operator'])('%s can update all rule fields in place as a draft', async (role) => {
    const f = await fixture();
    const definition = { match: { pathPrefix: '/new/', utm: { utm_source: ['qa'] }, countries: ['US'], languages: ['en'], devices: ['mobile'], returning: false }, action: { type: 'redirect', pageTargetId: f.home.id } };
    const res = await f.app.inject({ method: 'PATCH', url: f.path, headers: { 'x-test-user': role }, payload: { priority: 250, definition } });
    expect(res.statusCode).toBe(200);
    expect(res.json()).toMatchObject({ id: f.rule.id, siteId: f.site.id, priority: 250, definition, status: 'draft' });
    expect(await f.repository.listRules(f.site.id)).toHaveLength(1);
    expect(f.publisher.publish).not.toHaveBeenCalled();
  });

  test('editing a published rule preserves its old release until another publish', async () => {
    const f = await fixture();
    const publish = () => f.app.inject({ method: 'POST', url: `/sites/${f.site.id}/releases`, headers: f.headers });
    const first = (await publish()).json();
    const definition = { match: { pathPrefix: '/changed/' }, action: { type: 'render', pageTargetId: f.home.id } };
    expect((await f.app.inject({ method: 'PATCH', url: f.path, headers: f.headers, payload: { priority: 200, definition } })).statusCode).toBe(200);
    expect(f.publisher.publish).toHaveBeenCalledTimes(1);
    const history = await f.repository.listReleases(f.site.id);
    expect(history[0]!.manifest).toEqual(first.manifest);
    expect(history[0]!.isCurrent).toBe(true);
    const second = (await publish()).json();
    expect(second.manifest.rules[0]).toMatchObject({ id: f.rule.id, priority: 200, ...definition });
    expect((await f.repository.listReleases(f.site.id)).find((item) => item.id === first.id)!.manifest).toEqual(first.manifest);
  });

  test.each(['Owner', 'Operator'])('%s can delete a rule without deleting its published snapshot', async (role) => {
    const f = await fixture();
    const first = (await f.app.inject({ method: 'POST', url: `/sites/${f.site.id}/releases`, headers: f.headers })).json();
    const res = await f.app.inject({ method: 'DELETE', url: f.path, headers: { 'x-test-user': role } });
    expect(res.statusCode).toBe(204);
    expect(res.body).toBe('');
    expect(await f.repository.listRules(f.site.id)).toEqual([]);
    expect(f.publisher.publish).toHaveBeenCalledTimes(1);
    expect((await f.repository.listReleases(f.site.id))[0]!.manifest).toEqual(first.manifest);
    const next = await f.app.inject({ method: 'POST', url: `/sites/${f.site.id}/releases`, headers: f.headers });
    expect(next.statusCode).toBe(201);
    expect(next.json().manifest.rules).toEqual([]);
    const rollback = await f.app.inject({ method: 'POST', url: `/sites/${f.site.id}/releases/${first.id}/rollback`, headers: f.headers });
    expect(rollback.statusCode).toBe(200);
    expect(rollback.json().manifest).toEqual(first.manifest);
  });

  test.each(['PATCH', 'DELETE'] as const)('%s enforces identity, role and parent site isolation', async (method) => {
    const f = await fixture();
    const payload = method === 'PATCH' ? { priority: 5, definition: { match: {}, action: { type: 'render', pageTargetId: f.home.id } } } : undefined;
    const request = (url: string, user?: string) => f.app.inject({ method, url, headers: user ? { 'x-test-user': user } : {}, payload });
    expect((await request(f.path)).statusCode).toBe(401);
    expect((await request(f.path, 'Viewer')).statusCode).toBe(403);
    expect((await request(f.path, 'outsider')).statusCode).toBe(404);
    expect((await request(`/sites/${f.otherSite.id}/rules/${f.rule.id}`, 'Owner')).statusCode).toBe(404);
    expect((await request(`/sites/${f.site.id}/rules/${randomUUID()}`, 'Owner')).statusCode).toBe(404);
    expect((await request(`/sites/${f.site.id}/rules/not-a-valid-id`, 'Owner')).statusCode).toBe(404);
    expect((await f.repository.listRules(f.site.id))[0]!.priority).toBe(100);
  });

  test('invalid definitions, disabled and foreign targets cannot replace a valid rule', async () => {
    const f = await fixture();
    await f.repository.setTargetEnabled(f.variant.id, false);
    const definitions = [
      { match: { pathPrefix: '//external.example' }, action: { type: 'render', pageTargetId: f.home.id } },
      { match: {}, action: { type: 'render', pageTargetId: f.variant.id } },
      { match: {}, action: { type: 'redirect', pageTargetId: f.foreign.id } },
      { match: {}, action: { type: 'render', pageTargetId: 'unknown' } },
    ];
    for (const definition of definitions) {
      const res = await f.app.inject({ method: 'PATCH', url: f.path, headers: f.headers, payload: { priority: 200, definition } });
      expect(res.statusCode).toBe(400);
    }
    const res = await f.app.inject({ method: 'PATCH', url: f.path, headers: f.headers, payload: { priority: 1.5, definition: { match: {}, action: { type: 'render', pageTargetId: f.home.id } } } });
    expect(res.statusCode).toBe(400);
    expect((await f.repository.listRules(f.site.id))[0]!.priority).toBe(100);
  });
});
