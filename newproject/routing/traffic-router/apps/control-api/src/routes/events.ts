import type { FastifyInstance } from 'fastify';

import { eventDedupKey, type ControlRepository, type EventInput, type EventType } from '../repository.js';
import { currentSite, requireAuth } from './sites.js';

const eventTypes = new Set<EventType>(['exposure', 'click', 'conversion']);

export function validateEvent(value: unknown): EventInput {
  if (!isRecord(value)
    || !nonEmptyString(value.siteId)
    || !nonEmptyString(value.releaseId)
    || !nonEmptyString(value.visitorId)
    || typeof value.type !== 'string'
    || !eventTypes.has(value.type as EventType)) {
    throw new Error('invalid event');
  }
  const occurredAt = value.occurredAt === undefined ? new Date() : parseDate(value.occurredAt);
  if (!occurredAt) throw new Error('invalid event');
  const ruleId = optionalString(value.ruleId);
  const experimentId = optionalString(value.experimentId);
  const variantId = optionalString(value.variantId);
  if (value.ruleId !== undefined && !ruleId || value.experimentId !== undefined && !experimentId || value.variantId !== undefined && !variantId) throw new Error('invalid event');
  return {
    siteId: value.siteId as string,
    releaseId: value.releaseId as string,
    visitorId: value.visitorId as string,
    type: value.type as EventType,
    occurredAt,
    ruleId,
    experimentId,
    variantId,
  };
}

interface RouteDependencies {
  repository: ControlRepository;
}

export async function registerEventRoutes(app: FastifyInstance, dependencies: RouteDependencies): Promise<void> {
  app.post('/audit-logs', async (request, reply) => {
    const siteKey = readSiteKey(request);
    const site = siteKey ? await dependencies.repository.getSiteByEventKey(siteKey) : null;
    if (!site) return reply.code(401).send({ error: 'site key required' });
    const body = isRecord(request.body) ? request.body : null;
    const siteId = body && optionalString(body.siteId);
    const reason = body && optionalString(body.reason);
    if (body?.siteId !== undefined && !siteId) return reply.code(400).send({ error: 'siteId must be a non-empty string' });
    if (siteId && siteId !== site.id) return reply.code(403).send({ error: 'site key is scoped to one site' });
    if (!reason) return reply.code(400).send({ error: 'reason is required' });
    await dependencies.repository.recordAuditLog({
      action: 'plugin.signature_failure',
      outcome: 'failure',
      siteId: site.id,
      metadata: { reason },
    });
    return reply.code(202).send({ accepted: true });
  });

  app.post('/events/batch', async (request, reply) => {
    const auth = request.authContext;
    const siteKey = readSiteKey(request);
    const keyedSite = !auth && siteKey ? await dependencies.repository.getSiteByEventKey(siteKey) : null;
    if (!auth && !keyedSite) {
      reply.code(401).send({ error: 'authentication or site key required' });
      return;
    }
    const input = readEvents(request.body);
    if (!input || input.length > 50) return reply.code(400).send({ error: 'events must contain at most 50 items' });
    let events: EventInput[];
    try {
      events = input.map(validateEvent);
    } catch {
      return reply.code(400).send({ error: 'invalid event' });
    }
    if (keyedSite && events.some((event) => event.siteId !== keyedSite.id)) {
      await dependencies.repository.recordAuditLog({ action: 'permission.denied', outcome: 'denied', siteId: keyedSite.id, metadata: { reason: 'site key scope mismatch' } });
      return reply.code(403).send({ error: 'site key is scoped to one site' });
    }
    const siteIds = new Set(events.map((event) => event.siteId));
    for (const siteId of siteIds) {
      if (auth) {
        if (!await dependencies.repository.getSite(auth.workspaceId, siteId)) return reply.code(404).send({ error: 'site not found' });
      } else if (siteIds.size !== 1 || !keyedSite || siteId !== keyedSite.id) {
        return reply.code(403).send({ error: 'site key is scoped to one site' });
      }
    }
    return reply.code(202).send({ accepted: await dependencies.repository.insertEvents(events) });
  });

  app.get('/sites/:siteId/report', async (request, reply) => {
    const auth = requireAuth(request, reply);
    if (!auth) return;
    const site = await currentSite(request, reply, dependencies.repository, auth);
    if (!site) return;
    const query = (request.query ?? {}) as Record<string, unknown>;
    const from = optionalDate(query.from);
    const to = optionalDate(query.to);
    if (query.from !== undefined && !from || query.to !== undefined && !to) return reply.code(400).send({ error: 'from and to must be valid ISO dates' });
    const rangeFrom = from ?? undefined;
    const rangeTo = to ?? undefined;
    return reply.send({
      siteId: site.id,
      ...(rangeFrom ? { from: rangeFrom.toISOString() } : {}),
      ...(rangeTo ? { to: rangeTo.toISOString() } : {}),
      rows: await dependencies.repository.getReport(site.id, rangeFrom, rangeTo),
    });
  });
}

function readEvents(body: unknown): unknown[] | null {
  if (Array.isArray(body)) return body;
  if (isRecord(body) && Array.isArray(body.events)) return body.events;
  return null;
}

function readSiteKey(request: Parameters<typeof requireAuth>[0]): string | null {
  const value = request.headers['x-trs-site-key'] ?? request.headers['x-trs-site-auth'];
  return typeof value === 'string' && value.trim() ? value.trim() : null;
}

function parseDate(value: unknown): Date | null {
  if (typeof value !== 'string' && !(value instanceof Date)) return null;
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? null : date;
}

function optionalDate(value: unknown): Date | undefined | null {
  if (value === undefined) return undefined;
  return parseDate(value);
}

function nonEmptyString(value: unknown): value is string {
  return typeof value === 'string' && value.trim().length > 0;
}

function optionalString(value: unknown): string | null {
  return value === undefined || value === null ? null : nonEmptyString(value) ? value : null;
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

export { eventDedupKey };
