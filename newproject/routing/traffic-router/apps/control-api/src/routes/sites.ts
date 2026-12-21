import type { FastifyInstance, FastifyReply, FastifyRequest } from 'fastify';

import { HostnameConflictError, type AuthContext, type ControlRepository, type Role, type SiteRecord } from '../repository.js';
import { isInt32, isLocalAbsolutePath, isOrigin, isRoutingMode, normalizeHostname, parseRuleDefinition, targetsAreEnabled, redirectSiteIsRegistered } from '../validation.js';

interface RouteDependencies {
  repository: ControlRepository;
}

/** Public site shape. The event ingestion credential is never part of it. */
export type SitePublic = Pick<SiteRecord, 'id' | 'hostname' | 'defaultPageTargetId' | 'routingMode' | 'origin' | 'createdAt'>;
export type SiteOwner = SitePublic & Pick<SiteRecord, 'eventSiteKey'>;

export function siteDto(site: SiteRecord, role: Role): SitePublic | SiteOwner {
  const publicSite: SitePublic = {
    id: site.id,
    hostname: site.hostname,
    defaultPageTargetId: site.defaultPageTargetId,
    routingMode: site.routingMode,
    origin: site.origin,
    createdAt: site.createdAt,
  };
  return role === 'Owner' ? { ...publicSite, eventSiteKey: site.eventSiteKey } : publicSite;
}

export async function registerSiteRoutes(app: FastifyInstance, dependencies: RouteDependencies): Promise<void> {
  app.post('/sites', async (request, reply) => {
    const auth = requireAuth(request, reply);
    if (!auth) return;
    if (!requireRole(auth, reply, ['Owner'])) return;
    const hostname = normalizeHostname(readProperty(request.body, 'hostname'));
    if (!hostname) return reply.code(400).send({ error: 'hostname must be a bare hostname' });
    const routingMode = readProperty(request.body, 'routingMode');
    if (routingMode !== undefined && !isRoutingMode(routingMode)) return reply.code(400).send({ error: 'routingMode must be smart | force_site_a | force_site_b' });
    const origin = readProperty(request.body, 'origin');
    if (origin !== undefined && origin !== null) return reply.code(403).send({ error: 'origin is managed by platform operations' });
    try {
      const site = await dependencies.repository.createSite(auth.workspaceId, hostname, routingMode, origin);
      return reply.code(201).send(siteDto(site, auth.role));
    } catch (error) {
      if (error instanceof HostnameConflictError) return reply.code(409).send({ error: 'hostname already exists' });
      throw error;
    }
  });

  app.get('/sites', async (request, reply) => {
    const auth = requireAuth(request, reply);
    if (!auth) return;
    const sites = await dependencies.repository.listSites(auth.workspaceId);
    return reply.send(sites.map((site) => siteDto(site, auth.role)));
  });

  app.patch('/sites/:siteId', async (request, reply) => {
    const auth = requireAuth(request, reply);
    if (!auth) return;
    const site = await currentSite(request, reply, dependencies.repository, auth);
    if (!site) return;
    if (!requireRole(auth, reply, ['Owner', 'Operator'])) return;
    const body = request.body;
    // Validate this trust boundary before any mutation (including hostname).
    const requestedOrigin = readProperty(body, 'origin');
    if (requestedOrigin !== undefined && requestedOrigin !== site.origin) return reply.code(403).send({ error: 'origin is managed by platform operations' });
    let updated: SiteRecord | null = site;
    const hostname = readProperty(body, 'hostname');
    if (hostname !== undefined) {
      const normalized = normalizeHostname(hostname);
      if (!normalized) return reply.code(400).send({ error: 'hostname must be a bare hostname' });
      if (normalized !== site.hostname) updated = await dependencies.repository.setSiteHostname(site.id, normalized);
    }
    const routingMode = readProperty(body, 'routingMode');
    if (routingMode !== undefined) {
      if (!isRoutingMode(routingMode)) return reply.code(400).send({ error: 'routingMode must be smart | force_site_a | force_site_b' });
      if (routingMode !== site.routingMode) updated = await dependencies.repository.setSiteRoutingMode(site.id, routingMode);
    }
    const origin = readProperty(body, 'origin');
    if (origin !== undefined) {
      if (origin !== null && !isOrigin(origin)) return reply.code(400).send({ error: 'origin must be an http(s) URL or null' });
      if (origin !== site.origin) updated = await dependencies.repository.setSiteOrigin(site.id, origin);
    }
    if (!updated) return reply.code(404).send({ error: 'site not found' });
    return reply.send(siteDto(updated, auth.role));
  });

  app.post('/sites/:siteId/targets', async (request, reply) => {
    const auth = requireAuth(request, reply);
    if (!auth) return;
    const site = await currentSite(request, reply, dependencies.repository, auth);
    if (!site) return;
    if (!requireRole(auth, reply, ['Owner', 'Operator'])) return;
    const wpPageId = readProperty(request.body, 'wpPageId');
    const path = readProperty(request.body, 'path');
    if (!isInt32(wpPageId) || wpPageId <= 0 || !isLocalAbsolutePath(path)) return reply.code(400).send({ error: 'wpPageId and path are invalid' });
    return reply.code(201).send(await dependencies.repository.createTarget(site.id, wpPageId, path));
  });

  app.get('/sites/:siteId/targets', async (request, reply) => {
    const auth = requireAuth(request, reply);
    if (!auth) return;
    const site = await currentSite(request, reply, dependencies.repository, auth);
    if (!site) return;
    if (!requireRole(auth, reply, ['Owner', 'Operator'])) return;
    return reply.send(await dependencies.repository.listTargets(site.id));
  });

  app.post('/sites/:siteId/rules', async (request, reply) => {
    const auth = requireAuth(request, reply);
    if (!auth) return;
    const site = await currentSite(request, reply, dependencies.repository, auth);
    if (!site) return;
    if (!requireRole(auth, reply, ['Owner', 'Operator'])) return;
    const priority = readProperty(request.body, 'priority');
    const definition = parseRuleDefinition(readProperty(request.body, 'definition'));
    if (!isInt32(priority) || !definition) return reply.code(400).send({ error: 'rule definition is invalid' });
    if (!redirectSiteIsRegistered(definition, site, await dependencies.repository.listSites(auth.workspaceId))) return reply.code(400).send({ error: 'redirect site must be another registered site in this workspace' });
    const targets = await dependencies.repository.listTargets(site.id);
    if (!targetsAreEnabled(definition, new Set(targets.filter((target) => target.enabled).map((target) => target.id)))) return reply.code(400).send({ error: 'rule references an unknown or disabled target' });
    return reply.code(201).send(await dependencies.repository.createRule(site.id, priority, definition));
  });

  app.get('/sites/:siteId/rules', async (request, reply) => {
    const auth = requireAuth(request, reply);
    if (!auth) return;
    const site = await currentSite(request, reply, dependencies.repository, auth);
    if (!site) return;
    if (!requireRole(auth, reply, ['Owner', 'Operator'])) return;
    return reply.send(await dependencies.repository.listRules(site.id));
  });

  app.patch('/sites/:siteId/rules/:ruleId', async (request, reply) => {
    const auth = requireAuth(request, reply);
    if (!auth) return;
    const site = await currentSite(request, reply, dependencies.repository, auth);
    if (!site) return;
    if (!requireRole(auth, reply, ['Owner', 'Operator'])) return;
    const { ruleId } = request.params as { ruleId: string };
    // Resolve against this site's registry before using a client ID in UUID SQL.
    const existing = (await dependencies.repository.listRules(site.id)).find((rule) => rule.id === ruleId);
    if (!existing) return reply.code(404).send({ error: 'rule not found' });
    const priority = readProperty(request.body, 'priority');
    const definition = parseRuleDefinition(readProperty(request.body, 'definition'));
    if (!isInt32(priority) || !definition) return reply.code(400).send({ error: 'rule definition is invalid' });
    if (!redirectSiteIsRegistered(definition, site, await dependencies.repository.listSites(auth.workspaceId))) return reply.code(400).send({ error: 'redirect site must be another registered site in this workspace' });
    const targets = await dependencies.repository.listTargets(site.id);
    if (!targetsAreEnabled(definition, new Set(targets.filter((target) => target.enabled).map((target) => target.id)))) return reply.code(400).send({ error: 'rule references an unknown or disabled target' });
    const updated = await dependencies.repository.updateRule(site.id, ruleId, priority, definition);
    if (!updated) return reply.code(404).send({ error: 'rule not found' });
    return reply.send(updated);
  });

  app.delete('/sites/:siteId/rules/:ruleId', async (request, reply) => {
    const auth = requireAuth(request, reply);
    if (!auth) return;
    const site = await currentSite(request, reply, dependencies.repository, auth);
    if (!site) return;
    if (!requireRole(auth, reply, ['Owner', 'Operator'])) return;
    const { ruleId } = request.params as { ruleId: string };
    const existing = (await dependencies.repository.listRules(site.id)).find((rule) => rule.id === ruleId);
    if (!existing || !await dependencies.repository.deleteRule(site.id, ruleId)) return reply.code(404).send({ error: 'rule not found' });
    // Published manifests are immutable; removal takes effect only on next release.
    return reply.code(204).send();
  });
}

export function readProperty(body: unknown, key: string): unknown {
  return typeof body === 'object' && body !== null && !Array.isArray(body) ? (body as Record<string, unknown>)[key] : undefined;
}

export function requireAuth(request: FastifyRequest, reply: FastifyReply): AuthContext | null {
  if (!request.authContext) {
    reply.code(401).send({ error: 'authentication required' });
    return null;
  }
  return request.authContext;
}

export function requireRole(auth: AuthContext, reply: FastifyReply, roles: Role[]): boolean {
  if (roles.includes(auth.role)) return true;
  reply.code(403).send({ error: 'insufficient role' });
  return false;
}

export async function currentSite(request: FastifyRequest, reply: FastifyReply, repository: ControlRepository, auth: AuthContext): Promise<SiteRecord | null> {
  const siteId = (request.params as { siteId?: string }).siteId;
  if (!siteId) {
    reply.code(404).send({ error: 'site not found' });
    return null;
  }
  const site = await repository.getSite(auth.workspaceId, siteId);
  if (!site) {
    reply.code(404).send({ error: 'site not found' });
    return null;
  }
  return site;
}
