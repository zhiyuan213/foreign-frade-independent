import { describe, expect, test } from 'vitest';

import { buildApp, type ManifestPublisher } from '../src/app.js';
import { validateEvent } from '../src/routes/events.js';
import { InMemoryControlRepository } from '../src/repository.js';
import type { AuthResolver } from '../src/auth.js';

const ownerHeaders = { 'x-test-identity': 'owner-a' };
const otherWorkspaceHeaders = { 'x-test-identity': 'viewer-b' };

const testAuthResolver: AuthResolver = {
  async resolve(request) {
    const identity = request.headers['x-test-identity'];
    if (identity === 'owner-a') return { userId: 'owner-1', workspaceId: 'workspace-a' };
    if (identity === 'viewer-b') return { userId: 'viewer-2', workspaceId: 'workspace-b' };
    return null;
  },
};

function createFixture() {
  const repository = new InMemoryControlRepository();
  repository.addMembership('workspace-a', 'owner-1', 'Owner');
  repository.addMembership('workspace-b', 'viewer-2', 'Viewer');
  const publisher: ManifestPublisher = { async publish(): Promise<void> {} };
  return { repository, app: buildApp({ repository, publisher, authResolver: testAuthResolver }) };
}

async function createSite(app: ReturnType<typeof buildApp>, hostname: string): Promise<string> {
  const response = await app.inject({ method: 'POST', url: '/sites', headers: ownerHeaders, payload: { hostname } });
  expect(response.statusCode).toBe(201);
  return response.json<{ id: string }>().id;
}

describe('event ingestion and reports', () => {
  test('persists plugin signature failures submitted through the site audit endpoint', async () => {
    const { app, repository } = createFixture();
    const siteId = await createSite(app, 'audit.example');
    const site = (await app.inject({ method: 'GET', url: '/sites', headers: ownerHeaders })).json<Array<{ eventSiteKey: string }>>()[0]!;

    const response = await app.inject({
      method: 'POST',
      url: '/audit-logs',
      headers: { 'x-trs-site-key': site.eventSiteKey },
      payload: { siteId, reason: 'invalid_context_signature' },
    });

    expect(response.statusCode).toBe(202);
    await expect(repository.listAuditLogs()).resolves.toEqual(expect.arrayContaining([
      expect.objectContaining({ action: 'plugin.signature_failure', outcome: 'failure', siteId, metadata: { reason: 'invalid_context_signature' } }),
    ]));
  });

  test('accepts a site-scoped site key without JWT and rejects the same key for another site', async () => {
    const { app } = createFixture();
    const siteId = await createSite(app, 'keyed.example');
    const site = (await app.inject({ method: 'GET', url: '/sites', headers: ownerHeaders })).json<Array<{ id: string; eventSiteKey: string }>>()[0]!;
    const event = { siteId, releaseId: 'rel_1', visitorId: 'visitor_1', type: 'exposure', occurredAt: '2026-10-15T00:00:00.000Z' };

    const accepted = await app.inject({ method: 'POST', url: '/events/batch', headers: { 'x-trs-site-key': site.eventSiteKey }, payload: { events: [event] } });
    expect(accepted.statusCode).toBe(202);

    const otherSiteId = await createSite(app, 'other-keyed.example');
    const crossSite = await app.inject({ method: 'POST', url: '/events/batch', headers: { 'x-trs-site-key': site.eventSiteKey }, payload: { events: [{ ...event, siteId: otherSiteId }] } });
    expect(crossSite.statusCode).toBe(403);
  });
  test('validates only the supported event types and required identity fields', () => {
    expect(validateEvent({ siteId: 's1', releaseId: 'r1', visitorId: 'v1', type: 'conversion' })).toMatchObject({ type: 'conversion' });
    expect(() => validateEvent({ siteId: 's1', type: 'sale' })).toThrow('invalid event');
  });

  test('accepts a batch once and deduplicates repeated events', async () => {
    const { app } = createFixture();
    const siteId = await createSite(app, 'events.example');
    const event = { siteId, releaseId: 'rel_1', visitorId: 'visitor_1', type: 'exposure', occurredAt: '2026-10-15T00:00:00.000Z', ruleId: 'rule_1', experimentId: 'exp_1', variantId: 'a' };
    const first = await app.inject({ method: 'POST', url: '/events/batch', headers: ownerHeaders, payload: { events: [event, event] } });
    expect(first.statusCode).toBe(202);
    expect(first.json()).toEqual({ accepted: 1 });
    const second = await app.inject({ method: 'POST', url: '/events/batch', headers: ownerHeaders, payload: { events: [event] } });
    expect(second.statusCode).toBe(202);
    expect(second.json()).toEqual({ accepted: 0 });
  });

  test('rejects batches over 50 events and isolates sites by workspace', async () => {
    const { app } = createFixture();
    const siteId = await createSite(app, 'limit.example');
    const event = { siteId, releaseId: 'rel_1', visitorId: 'visitor_1', type: 'click', occurredAt: '2026-10-15T00:00:00.000Z' };
    const tooMany = await app.inject({ method: 'POST', url: '/events/batch', headers: ownerHeaders, payload: { events: Array.from({ length: 51 }, (_, index) => ({ ...event, visitorId: `visitor-${index}` })) } });
    expect(tooMany.statusCode).toBe(400);
    const hidden = await app.inject({ method: 'POST', url: '/events/batch', headers: otherWorkspaceHeaders, payload: { events: [event] } });
    expect(hidden.statusCode).toBe(404);
  });

  test('aggregates exposure, click, conversion and conversion rate by rule experiment and variant', async () => {
    const { app } = createFixture();
    const siteId = await createSite(app, 'report.example');
    const events = [
      { siteId, releaseId: 'rel_1', visitorId: 'v1', type: 'exposure', occurredAt: '2026-10-15T00:00:00.000Z', ruleId: 'rule_1', experimentId: 'exp_1', variantId: 'a' },
      { siteId, releaseId: 'rel_1', visitorId: 'v1', type: 'click', occurredAt: '2026-10-15T00:01:00.000Z', ruleId: 'rule_1', experimentId: 'exp_1', variantId: 'a' },
      { siteId, releaseId: 'rel_1', visitorId: 'v1', type: 'conversion', occurredAt: '2026-10-15T00:02:00.000Z', ruleId: 'rule_1', experimentId: 'exp_1', variantId: 'a' },
      { siteId, releaseId: 'rel_1', visitorId: 'v2', type: 'exposure', occurredAt: '2026-10-15T00:03:00.000Z', ruleId: 'rule_1', experimentId: 'exp_1', variantId: 'b' },
    ];
    expect((await app.inject({ method: 'POST', url: '/events/batch', headers: ownerHeaders, payload: { events } })).statusCode).toBe(202);
    const response = await app.inject({ method: 'GET', url: `/sites/${siteId}/report?from=2026-10-15T00:00:00.000Z&to=2026-10-15T00:10:00.000Z`, headers: ownerHeaders });
    expect(response.statusCode).toBe(200);
    expect(response.json()).toMatchObject({ rows: [
      { ruleId: 'rule_1', experimentId: 'exp_1', variantId: 'a', exposures: 1, clicks: 1, conversions: 1, conversionRate: 1 },
      { ruleId: 'rule_1', experimentId: 'exp_1', variantId: 'b', exposures: 1, clicks: 0, conversions: 0, conversionRate: 0 },
    ] });
  });
});
