import { randomUUID } from 'node:crypto';

import type { FastifyInstance } from 'fastify';
import type { PublishedManifest, PublishedRule } from '@traffic-router/protocol';

import { cloneManifest, deepFreeze, type ControlRepository, type ReleaseRecord, type SiteRecord } from '../repository.js';
import { isInt32, parseRuleDefinition, targetsAreEnabled, redirectSiteIsRegistered } from '../validation.js';
import { currentSite, requireAuth, requireRole } from './sites.js';

export interface ManifestPublisher {
  /** Must support replaying the same releaseId after an uncertain delivery acknowledgement. */
  publish(hostname: string, manifest: PublishedManifest): Promise<void>;
}

interface RouteDependencies {
  repository: ControlRepository;
  publisher: ManifestPublisher;
}

export async function registerReleaseRoutes(app: FastifyInstance, dependencies: RouteDependencies): Promise<void> {
  app.post('/sites/:siteId/releases/validate', async (request, reply) => {
    const auth = requireAuth(request, reply);
    if (!auth) return;
    const site = await currentSite(request, reply, dependencies.repository, auth);
    if (!site) return;
    if (!requireRole(auth, reply, ['Owner'])) {
      await dependencies.repository.recordAuditLog({ action: 'permission.denied', outcome: 'denied', actorUserId: auth.userId, workspaceId: auth.workspaceId, siteId: site.id, metadata: { operation: 'release.validate' } });
      return;
    }
    const targets = await dependencies.repository.listTargets(site.id);
    const enabledTargetIds = new Set(targets.filter((target) => target.enabled).map((target) => target.id));
    if (!site.defaultPageTargetId || !enabledTargetIds.has(site.defaultPageTargetId)) return reply.code(400).send({ error: 'an enabled default target is required' });
    const validation = await validateRelease(dependencies.repository, site);
    if (!validation.valid) return reply.code(400).send({ error: validation.error });
    return reply.send({ valid: true, ruleCount: validation.rules.length });
  });

  app.post('/sites/:siteId/releases', async (request, reply) => {
    const auth = requireAuth(request, reply);
    if (!auth) return;
    const site = await currentSite(request, reply, dependencies.repository, auth);
    if (!site) return;
    if (!requireRole(auth, reply, ['Owner'])) {
      await dependencies.repository.recordAuditLog({ action: 'permission.denied', outcome: 'denied', actorUserId: auth.userId, workspaceId: auth.workspaceId, siteId: site.id, metadata: { operation: 'release.publish' } });
      return;
    }
    const targets = await dependencies.repository.listTargets(site.id);
    const enabledTargetIds = new Set(targets.filter((target) => target.enabled).map((target) => target.id));
    if (!site.defaultPageTargetId || !enabledTargetIds.has(site.defaultPageTargetId)) return reply.code(400).send({ error: 'an enabled default target is required' });
    const activeRules = await dependencies.repository.listRules(site.id);
    const workspaceSites = await dependencies.repository.listSites(auth.workspaceId);
    const rules: PublishedRule[] = [];
    for (const rule of activeRules) {
      const definition = parseRuleDefinition(rule.definition);
      if (!isInt32(rule.priority) || !definition || !targetsAreEnabled(definition, enabledTargetIds) || !redirectSiteIsRegistered(definition, site, workspaceSites)) return reply.code(400).send({ error: 'a rule is invalid for release' });
      rules.push({ id: rule.id, priority: rule.priority, ...definition });
    }
    const releases = await dependencies.repository.listReleases(site.id);
    const releaseId = `rel_${randomUUID()}`;
    const pageTargets = Object.fromEntries(
      targets.filter((target) => target.enabled).map((target) => [target.id, { wpPageId: target.wpPageId }]),
    );
    const redirectSites = Object.fromEntries(rules.flatMap((rule) => {
      if (rule.action?.type !== 'site_redirect') return [];
      const destination = workspaceSites.find((candidate) => candidate.id === rule.action?.siteId)!;
      return [[destination.id, { hostname: destination.hostname }]];
    }));
    const manifest = deepFreeze(cloneManifest({ siteId: site.id, releaseId, defaultPageTargetId: site.defaultPageTargetId, routingMode: site.routingMode, ...(site.origin ? { origin: site.origin } : {}), pageTargets, rules, ...(Object.keys(redirectSites).length ? { redirectSites } : {}) }));
    const release = await dependencies.repository.createRelease({ id: releaseId, siteId: site.id, manifest: cloneManifest(manifest), createdByUserId: auth.userId, previousReleaseId: releases[0]?.id ?? null }, activeRules.map((rule) => rule.id));
    const distributed = await distributeRelease(dependencies, site.hostname, release);
    await dependencies.repository.recordAuditLog({
      action: 'release.publish',
      outcome: distributed.distributionStatus === 'published' ? 'success' : 'failure',
      actorUserId: auth.userId,
      workspaceId: auth.workspaceId,
      siteId: site.id,
      releaseId: release.id,
      metadata: distributed.distributionError ? { error: distributed.distributionError } : undefined,
    });
    return reply.code(distributed.distributionStatus === 'published' ? 201 : 502).send(distributed);
  });

  app.post('/sites/:siteId/releases/:releaseId/retry', async (request, reply) => {
    const auth = requireAuth(request, reply);
    if (!auth) return;
    const site = await currentSite(request, reply, dependencies.repository, auth);
    if (!site) return;
    if (!requireRole(auth, reply, ['Owner'])) {
      const { releaseId } = request.params as { releaseId: string };
      await dependencies.repository.recordAuditLog({ action: 'permission.denied', outcome: 'denied', actorUserId: auth.userId, workspaceId: auth.workspaceId, siteId: site.id, releaseId, metadata: { operation: 'release.retry' } });
      return;
    }
    const { releaseId } = request.params as { releaseId: string };
    const releases = await dependencies.repository.listReleases(site.id);
    const release = releases.find((candidate) => candidate.id === releaseId);
    if (!release) return reply.code(404).send({ error: 'release not found' });
    if (releases[0]?.id !== release.id) return reply.code(409).send({ error: 'only the latest release can be retried' });
    if (release.distributionStatus === 'published' && release.isCurrent) return reply.send(release);
    await dependencies.repository.setReleaseDistribution(release.id, 'pending', null);
    const distributed = await distributeRelease(dependencies, site.hostname, release);
    await dependencies.repository.recordAuditLog({
      action: 'release.publish',
      outcome: distributed.distributionStatus === 'published' ? 'success' : 'failure',
      actorUserId: auth.userId,
      workspaceId: auth.workspaceId,
      siteId: site.id,
      releaseId: release.id,
      metadata: { retry: true, ...(distributed.distributionError ? { error: distributed.distributionError } : {}) },
    });
    return reply.code(distributed.distributionStatus === 'published' ? 200 : 502).send(distributed);
  });

  app.post('/sites/:siteId/releases/:releaseId/rollback', async (request, reply) => {
    const auth = requireAuth(request, reply);
    if (!auth) return;
    const site = await currentSite(request, reply, dependencies.repository, auth);
    if (!site) return;
    const { releaseId } = request.params as { releaseId: string };
    if (!requireRole(auth, reply, ['Owner'])) {
      await dependencies.repository.recordAuditLog({ action: 'permission.denied', outcome: 'denied', actorUserId: auth.userId, workspaceId: auth.workspaceId, siteId: site.id, releaseId, metadata: { operation: 'release.rollback' } });
      return;
    }
    const releases = await dependencies.repository.listReleases(site.id);
    const release = releases.find((candidate) => candidate.id === releaseId);
    if (!release) return reply.code(404).send({ error: 'release not found' });
    if (release.isCurrent) return reply.code(409).send({ error: 'release is already current' });
    if (release.distributionStatus !== 'published') return reply.code(409).send({ error: 'release is not published' });

    const current = releases.find((candidate) => candidate.isCurrent);
    try {
      await dependencies.publisher.publish(site.hostname, deepFreeze(cloneManifest(release.manifest)));
      let published: ReleaseRecord;
      try {
        published = await dependencies.repository.setReleaseDistribution(release.id, 'published', null);
      } catch (error) {
        // KV has no transaction with the database. Restore the prior pointer if
        // promotion cannot commit, keeping the two sources of truth aligned.
        if (current) {
          try {
            await dependencies.publisher.publish(site.hostname, deepFreeze(cloneManifest(current.manifest)));
          } catch {
            // Preserve the original failure; the audit entry below records it.
          }
        }
        throw error;
      }
      await dependencies.repository.recordAuditLog({ action: 'release.rollback', outcome: 'success', actorUserId: auth.userId, workspaceId: auth.workspaceId, siteId: site.id, releaseId: release.id, metadata: { hostname: site.hostname } });
      return reply.send(published);
    } catch (error) {
      const message = error instanceof Error ? error.message : String(error);
      await dependencies.repository.recordAuditLog({ action: 'release.rollback', outcome: 'failure', actorUserId: auth.userId, workspaceId: auth.workspaceId, siteId: site.id, releaseId: release.id, metadata: { hostname: site.hostname, error: message } });
      return reply.code(502).send({ error: 'rollback distribution failed' });
    }
  });

  app.get('/sites/:siteId/releases', async (request, reply) => {
    const auth = requireAuth(request, reply);
    if (!auth) return;
    const site = await currentSite(request, reply, dependencies.repository, auth);
    if (!site) return;
    return reply.send(await dependencies.repository.listReleases(site.id));
  });
}

async function validateRelease(repository: ControlRepository, site: SiteRecord): Promise<{ valid: true; rules: PublishedRule[] } | { valid: false; error: string; rules: [] }> {
  const siteId = site.id;
  const workspaceSites = await repository.listSites(site.workspaceId);
  const targets = await repository.listTargets(siteId);
  const enabledTargetIds = new Set(targets.filter((target) => target.enabled).map((target) => target.id));
  const activeRules = await repository.listRules(siteId);
  const rules: PublishedRule[] = [];
  for (const rule of activeRules) {
    const definition = parseRuleDefinition(rule.definition);
    if (!isInt32(rule.priority) || !definition || !targetsAreEnabled(definition, enabledTargetIds) || !redirectSiteIsRegistered(definition, site, workspaceSites)) return { valid: false, error: 'a rule is invalid for release', rules: [] };
    rules.push({ id: rule.id, priority: rule.priority, ...definition });
  }
  return { valid: true, rules };
}

async function distributeRelease(dependencies: RouteDependencies, hostname: string, release: ReleaseRecord): Promise<ReleaseRecord> {
  try {
    await dependencies.publisher.publish(hostname, deepFreeze(cloneManifest(release.manifest)));
  } catch (error) {
    return dependencies.repository.setReleaseDistribution(release.id, 'failed', error instanceof Error ? error.message : String(error));
  }
  return dependencies.repository.setReleaseDistribution(release.id, 'published', null);
}
