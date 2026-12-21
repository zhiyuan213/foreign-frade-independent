import { randomUUID } from 'node:crypto';

import { and, desc, eq, gte, inArray, lt } from 'drizzle-orm';
import { drizzle, type PostgresJsDatabase } from 'drizzle-orm/postgres-js';
import postgres from 'postgres';

import { cloneManifest, eventDedupKey, HostnameConflictError, DEFAULT_ROUTING_MODE, type AuditLogInput, type AuditLogRecord, type DistributionStatus, type EventInput, type ReleaseInput, type ControlRepository, type MembershipRecord, type PageTargetRecord, type ReleaseRecord, type ReportRow, type RuleRecord, type SiteRecord, type RoutingMode } from '../repository.js';
import * as schema from './schema.js';

type Database = PostgresJsDatabase<typeof schema>;

/** PostgreSQL implementation; tests exercise the same interface through the in-memory repository. */
export class PostgresControlRepository implements ControlRepository {
  constructor(private readonly db: Database) {}

  async createSite(workspaceId: string, hostname: string, routingMode: RoutingMode = DEFAULT_ROUTING_MODE, origin: string | null = null): Promise<SiteRecord> {
    try {
      const [site] = await this.db.insert(schema.sites).values({ id: randomUUID(), workspaceId, hostname, eventSiteKey: `sitekey_${randomUUID()}`, routingMode, origin }).returning();
      if (!site) throw new Error('site insert failed');
      return site;
    } catch (error) {
      if (isHostnameConflict(error)) throw new HostnameConflictError();
      throw error;
    }
  }

  async setSiteRoutingMode(siteId: string, routingMode: RoutingMode): Promise<SiteRecord | null> {
    const [site] = await this.db.update(schema.sites).set({ routingMode }).where(eq(schema.sites.id, siteId)).returning();
    return site ?? null;
  }

  async setSiteOrigin(siteId: string, origin: string | null): Promise<SiteRecord | null> {
    const [site] = await this.db.update(schema.sites).set({ origin }).where(eq(schema.sites.id, siteId)).returning();
    return site ?? null;
  }

  async setSiteHostname(siteId: string, hostname: string): Promise<SiteRecord | null> {
    try {
      const [site] = await this.db.update(schema.sites).set({ hostname }).where(eq(schema.sites.id, siteId)).returning();
      return site ?? null;
    } catch (error) {
      if (isHostnameConflict(error)) throw new HostnameConflictError();
      throw error;
    }
  }

  async listSites(workspaceId: string): Promise<SiteRecord[]> {
    return this.db.select().from(schema.sites).where(eq(schema.sites.workspaceId, workspaceId));
  }

  async getMembership(workspaceId: string, userId: string): Promise<MembershipRecord | null> {
    const [membership] = await this.db.select().from(schema.memberships).where(and(eq(schema.memberships.workspaceId, workspaceId), eq(schema.memberships.userId, userId)));
    return membership ?? null;
  }

  async getSite(workspaceId: string, siteId: string): Promise<SiteRecord | null> {
    const [site] = await this.db.select().from(schema.sites).where(and(eq(schema.sites.id, siteId), eq(schema.sites.workspaceId, workspaceId)));
    return site ?? null;
  }

  async getSiteByEventKey(eventSiteKey: string): Promise<SiteRecord | null> {
    const [site] = await this.db.select().from(schema.sites).where(eq(schema.sites.eventSiteKey, eventSiteKey));
    return site ?? null;
  }

  async createTarget(siteId: string, wpPageId: number, path: string): Promise<PageTargetRecord> {
    const [target] = await this.db.insert(schema.pageTargets).values({ id: randomUUID(), siteId, wpPageId, path, enabled: true }).returning();
    if (!target) throw new Error('target insert failed');
    return target;
  }

  async listTargets(siteId: string): Promise<PageTargetRecord[]> {
    return this.db.select().from(schema.pageTargets).where(eq(schema.pageTargets.siteId, siteId));
  }

  async setTargetEnabled(targetId: string, enabled: boolean): Promise<void> {
    await this.db.update(schema.pageTargets).set({ enabled }).where(eq(schema.pageTargets.id, targetId));
  }

  async setDefaultPageTarget(siteId: string, targetId: string): Promise<void> {
    await this.db.transaction(async (tx) => {
      const [target] = await tx.select({ id: schema.pageTargets.id }).from(schema.pageTargets)
        .where(and(eq(schema.pageTargets.id, targetId), eq(schema.pageTargets.siteId, siteId), eq(schema.pageTargets.enabled, true)))
        .for('update');
      if (!target) throw new Error('target not found for site');
      const [site] = await tx.update(schema.sites).set({ defaultPageTargetId: targetId })
        .where(eq(schema.sites.id, siteId)).returning({ id: schema.sites.id });
      if (!site) throw new Error('target not found for site');
    });
  }

  async createRule(siteId: string, priority: number, definition: unknown): Promise<RuleRecord> {
    const [rule] = await this.db.insert(schema.rules).values({ id: randomUUID(), siteId, priority, definition }).returning();
    if (!rule) throw new Error('rule insert failed');
    return rule;
  }

  async updateRule(siteId: string, ruleId: string, priority: number, definition: unknown): Promise<RuleRecord | null> {
    const [rule] = await this.db.update(schema.rules).set({ priority, definition, status: 'draft' })
      .where(and(eq(schema.rules.siteId, siteId), eq(schema.rules.id, ruleId))).returning();
    return rule ?? null;
  }

  async deleteRule(siteId: string, ruleId: string): Promise<boolean> {
    const removed = await this.db.delete(schema.rules)
      .where(and(eq(schema.rules.siteId, siteId), eq(schema.rules.id, ruleId))).returning({ id: schema.rules.id });
    return removed.length === 1;
  }

  async listDraftRules(siteId: string): Promise<RuleRecord[]> {
    return this.db.select().from(schema.rules).where(and(eq(schema.rules.siteId, siteId), eq(schema.rules.status, 'draft')));
  }

  async listRules(siteId: string): Promise<RuleRecord[]> {
    return this.db.select().from(schema.rules).where(eq(schema.rules.siteId, siteId));
  }

  async publishRules(ruleIds: string[]): Promise<void> {
    if (ruleIds.length > 0) await this.db.update(schema.rules).set({ status: 'published' }).where(inArray(schema.rules.id, ruleIds));
  }

  async createRelease(input: ReleaseInput, ruleIds: string[] = []): Promise<ReleaseRecord> {
    return this.db.transaction(async (tx) => {
      const [release] = await tx.insert(schema.releases).values({ ...input, manifest: cloneManifest(input.manifest), isCurrent: false, distributionStatus: 'pending' }).returning();
      if (!release) throw new Error('release insert failed');
      if (ruleIds.length > 0) {
        const updated = await tx.update(schema.rules).set({ status: 'published' })
          .where(and(eq(schema.rules.siteId, input.siteId), inArray(schema.rules.id, ruleIds))).returning({ id: schema.rules.id });
        if (updated.length !== new Set(ruleIds).size) throw new Error('rule not found for site');
      }
      return { ...release, manifest: cloneManifest(release.manifest) };
    });
  }

  async setReleaseDistribution(releaseId: string, distributionStatus: DistributionStatus, distributionError: string | null): Promise<ReleaseRecord> {
    if (distributionStatus === 'published') {
      return this.db.transaction(async (tx) => {
        const [existing] = await tx.select({ siteId: schema.releases.siteId }).from(schema.releases)
          .where(eq(schema.releases.id, releaseId)).for('update');
        if (!existing) throw new Error('release not found');
        await tx.update(schema.releases).set({ isCurrent: false }).where(eq(schema.releases.siteId, existing.siteId));
        const [release] = await tx.update(schema.releases).set({ distributionStatus, distributionError, isCurrent: true })
          .where(eq(schema.releases.id, releaseId)).returning();
        if (!release) throw new Error('release not found');
        return { ...release, manifest: cloneManifest(release.manifest) };
      });
    }
    const [release] = await this.db.update(schema.releases).set({ distributionStatus, distributionError }).where(eq(schema.releases.id, releaseId)).returning();
    if (!release) throw new Error('release not found');
    return { ...release, manifest: cloneManifest(release.manifest) };
  }

  async listReleases(siteId: string): Promise<ReleaseRecord[]> {
    const releases = await this.db.select().from(schema.releases).where(eq(schema.releases.siteId, siteId)).orderBy(desc(schema.releases.createdAt));
    return releases.map((release) => ({ ...release, manifest: cloneManifest(release.manifest) }));
  }

  async insertEvents(events: EventInput[]): Promise<number> {
    if (events.length === 0) return 0;
    const inserted = await this.db.insert(schema.events).values(events.map((event) => ({
      id: randomUUID(),
      siteId: event.siteId,
      releaseId: event.releaseId,
      visitorId: event.visitorId,
      type: event.type,
      occurredAt: event.occurredAt,
      ruleId: event.ruleId,
      experimentId: event.experimentId,
      variantId: event.variantId,
      dedupKey: eventDedupKey(event),
    }))).onConflictDoNothing({ target: schema.events.dedupKey }).returning({ id: schema.events.id });
    return inserted.length;
  }

  async getReport(siteId: string, from?: Date, to?: Date): Promise<ReportRow[]> {
    const filters = [eq(schema.events.siteId, siteId)];
    if (from) filters.push(gte(schema.events.occurredAt, from));
    if (to) filters.push(lt(schema.events.occurredAt, to));
    const events = await this.db.select({ ruleId: schema.events.ruleId, experimentId: schema.events.experimentId, variantId: schema.events.variantId, type: schema.events.type })
      .from(schema.events).where(and(...filters));
    const groups = new Map<string, ReportRow>();
    for (const event of events) {
      const key = [event.ruleId ?? '', event.experimentId ?? '', event.variantId ?? ''].join('\u0000');
      const row = groups.get(key) ?? { ruleId: event.ruleId, experimentId: event.experimentId, variantId: event.variantId, exposures: 0, clicks: 0, conversions: 0, conversionRate: 0 };
      if (event.type === 'exposure') row.exposures += 1;
      if (event.type === 'click') row.clicks += 1;
      if (event.type === 'conversion') row.conversions += 1;
      row.conversionRate = row.exposures === 0 ? 0 : row.conversions / row.exposures;
      groups.set(key, row);
    }
    return [...groups.values()];
  }

  async recordAuditLog(input: AuditLogInput): Promise<AuditLogRecord> {
    const [record] = await this.db.insert(schema.auditLogs).values({
      id: randomUUID(),
      action: input.action,
      outcome: input.outcome,
      actorUserId: input.actorUserId ?? null,
      workspaceId: input.workspaceId ?? null,
      siteId: input.siteId ?? null,
      releaseId: input.releaseId ?? null,
      metadata: input.metadata ?? null,
    }).returning();
    if (!record) throw new Error('audit log insert failed');
    return { ...record, metadata: record.metadata as Record<string, unknown> | undefined };
  }

  async listAuditLogs(): Promise<AuditLogRecord[]> {
    const records = await this.db.select().from(schema.auditLogs).orderBy(desc(schema.auditLogs.createdAt));
    return records.map((record) => ({ ...record, metadata: record.metadata as Record<string, unknown> | undefined }));
  }
}

function isHostnameConflict(error: unknown): boolean {
  if (!error || typeof error !== 'object') return false;
  const failure = error as { code?: string; constraint_name?: string; constraint?: string; cause?: unknown };
  if (failure.code === '23505' && (failure.constraint_name ?? failure.constraint) === 'sites_hostname_unique') return true;
  return failure.cause !== undefined && failure.cause !== error && isHostnameConflict(failure.cause);
}

export function createPostgresRepository(connectionString: string): { repository: PostgresControlRepository; close: () => Promise<void> } {
  const client = postgres(connectionString);
  return { repository: new PostgresControlRepository(drizzle(client, { schema })), close: () => client.end() };
}
