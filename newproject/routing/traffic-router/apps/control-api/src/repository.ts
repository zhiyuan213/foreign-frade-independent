import { randomUUID } from 'node:crypto';

import type { PublishedManifest } from '@traffic-router/protocol';

export type Role = 'Owner' | 'Operator' | 'Analyst' | 'Viewer';

export class HostnameConflictError extends Error {
  constructor() { super('hostname already exists'); }
}

export type DistributionStatus = 'pending' | 'published' | 'failed';
export type ReleaseInput = Omit<ReleaseRecord, 'createdAt' | 'distributionStatus' | 'distributionError' | 'isCurrent'>;

/** 站点级反爬网关/斗篷分流模式，见 protocol 的 RoutingMode。 */
export type RoutingMode = 'smart' | 'force_site_a' | 'force_site_b';
export const routingModes: readonly RoutingMode[] = ['smart', 'force_site_a', 'force_site_b'];
export const DEFAULT_ROUTING_MODE: RoutingMode = 'smart';

export interface AuthContext {
  userId: string;
  workspaceId: string;
  role: Role;
}

export interface MembershipRecord {
  workspaceId: string;
  userId: string;
  role: Role;
}

export interface SiteRecord {
  id: string;
  workspaceId: string;
  hostname: string;
  eventSiteKey: string;
  defaultPageTargetId: string | null;
  routingMode: RoutingMode;
  /** smart 模式反代源入口（站点自己的反爬网关/RRS 源）；null 时回落 Worker 全局 ORIGIN_URL。 */
  origin: string | null;
  createdAt: Date;
}

export type AuditAction = 'release.publish' | 'release.rollback' | 'permission.denied' | 'plugin.signature_failure';
export type AuditOutcome = 'success' | 'failure' | 'denied';

export interface AuditLogInput {
  action: AuditAction;
  outcome: AuditOutcome;
  actorUserId?: string | null;
  workspaceId?: string | null;
  siteId?: string | null;
  releaseId?: string | null;
  metadata?: Record<string, unknown>;
}

export interface AuditLogRecord extends AuditLogInput {
  id: string;
  createdAt: Date;
}

export interface PageTargetRecord {
  id: string;
  siteId: string;
  wpPageId: number;
  path: string;
  enabled: boolean;
  createdAt: Date;
}

export interface RuleRecord {
  id: string;
  siteId: string;
  priority: number;
  definition: unknown;
  status: 'draft' | 'published';
  createdAt: Date;
}

export interface ReleaseRecord {
  id: string;
  siteId: string;
  manifest: PublishedManifest;
  createdAt: Date;
  createdByUserId: string;
  previousReleaseId: string | null;
  isCurrent: boolean;
  distributionStatus: DistributionStatus;
  distributionError: string | null;
}

export type EventType = 'exposure' | 'click' | 'conversion';

export interface EventInput {
  siteId: string;
  releaseId: string;
  visitorId: string;
  type: EventType;
  occurredAt: Date;
  ruleId: string | null;
  experimentId: string | null;
  variantId: string | null;
}

export interface ReportRow {
  ruleId: string | null;
  experimentId: string | null;
  variantId: string | null;
  exposures: number;
  clicks: number;
  conversions: number;
  conversionRate: number;
}

export interface ControlRepository {
  createSite(workspaceId: string, hostname: string, routingMode?: RoutingMode, origin?: string | null): Promise<SiteRecord>;
  setSiteRoutingMode(siteId: string, routingMode: RoutingMode): Promise<SiteRecord | null>;
  setSiteOrigin(siteId: string, origin: string | null): Promise<SiteRecord | null>;
  setSiteHostname(siteId: string, hostname: string): Promise<SiteRecord | null>;
  listSites(workspaceId: string): Promise<SiteRecord[]>;
  getMembership(workspaceId: string, userId: string): Promise<MembershipRecord | null>;
  getSite(workspaceId: string, siteId: string): Promise<SiteRecord | null>;
  getSiteByEventKey(eventSiteKey: string): Promise<SiteRecord | null>;
  createTarget(siteId: string, wpPageId: number, path: string): Promise<PageTargetRecord>;
  listTargets(siteId: string): Promise<PageTargetRecord[]>;
  setTargetEnabled(targetId: string, enabled: boolean): Promise<void>;
  setDefaultPageTarget(siteId: string, targetId: string): Promise<void>;
  createRule(siteId: string, priority: number, definition: unknown): Promise<RuleRecord>;
  updateRule(siteId: string, ruleId: string, priority: number, definition: unknown): Promise<RuleRecord | null>;
  deleteRule(siteId: string, ruleId: string): Promise<boolean>;
  listDraftRules(siteId: string): Promise<RuleRecord[]>;
  listRules(siteId: string): Promise<RuleRecord[]>;
  publishRules(ruleIds: string[]): Promise<void>;
  createRelease(input: ReleaseInput, ruleIds?: string[]): Promise<ReleaseRecord>;
  setReleaseDistribution(releaseId: string, status: DistributionStatus, error: string | null): Promise<ReleaseRecord>;
  listReleases(siteId: string): Promise<ReleaseRecord[]>;
  insertEvents(events: EventInput[]): Promise<number>;
  getReport(siteId: string, from?: Date, to?: Date): Promise<ReportRow[]>;
  recordAuditLog(input: AuditLogInput): Promise<AuditLogRecord>;
  listAuditLogs(): Promise<AuditLogRecord[]>;
}

export class InMemoryControlRepository implements ControlRepository {
  private readonly sites = new Map<string, SiteRecord>();
  private readonly targets = new Map<string, PageTargetRecord>();
  private readonly rules = new Map<string, RuleRecord>();
  private readonly releases = new Map<string, ReleaseRecord>();
  private readonly memberships = new Map<string, MembershipRecord>();
  private readonly events = new Map<string, EventInput>();
  private readonly auditLogs: AuditLogRecord[] = [];

  addMembership(workspaceId: string, userId: string, role: Role): void {
    this.memberships.set(`${workspaceId}:${userId}`, { workspaceId, userId, role });
  }

  async createSite(workspaceId: string, hostname: string, routingMode: RoutingMode = DEFAULT_ROUTING_MODE, origin: string | null = null): Promise<SiteRecord> {
    if ([...this.sites.values()].some((site) => site.hostname === hostname)) throw new HostnameConflictError();
    const site: SiteRecord = { id: `site_${randomUUID()}`, workspaceId, hostname, eventSiteKey: `sitekey_${randomUUID()}`, defaultPageTargetId: null, routingMode, origin, createdAt: new Date() };
    this.sites.set(site.id, site);
    return site;
  }

  async setSiteRoutingMode(siteId: string, routingMode: RoutingMode): Promise<SiteRecord | null> {
    const site = this.sites.get(siteId);
    if (!site) return null;
    site.routingMode = routingMode;
    return site;
  }

  async setSiteOrigin(siteId: string, origin: string | null): Promise<SiteRecord | null> {
    const site = this.sites.get(siteId);
    if (!site) return null;
    site.origin = origin;
    return site;
  }

  async setSiteHostname(siteId: string, hostname: string): Promise<SiteRecord | null> {
    const site = this.sites.get(siteId);
    if (!site) return null;
    if ([...this.sites.values()].some((s) => s.id !== siteId && s.hostname === hostname)) throw new HostnameConflictError();
    site.hostname = hostname;
    return site;
  }

  async listSites(workspaceId: string): Promise<SiteRecord[]> {
    return [...this.sites.values()].filter((site) => site.workspaceId === workspaceId);
  }

  async getMembership(workspaceId: string, userId: string): Promise<MembershipRecord | null> {
    return this.memberships.get(`${workspaceId}:${userId}`) ?? null;
  }

  async getSite(workspaceId: string, siteId: string): Promise<SiteRecord | null> {
    const site = this.sites.get(siteId);
    return site?.workspaceId === workspaceId ? site : null;
  }

  async getSiteByEventKey(eventSiteKey: string): Promise<SiteRecord | null> {
    return [...this.sites.values()].find((site) => site.eventSiteKey === eventSiteKey) ?? null;
  }

  async createTarget(siteId: string, wpPageId: number, path: string): Promise<PageTargetRecord> {
    const target: PageTargetRecord = { id: `target_${randomUUID()}`, siteId, wpPageId, path, enabled: true, createdAt: new Date() };
    this.targets.set(target.id, target);
    return target;
  }

  async listTargets(siteId: string): Promise<PageTargetRecord[]> {
    return [...this.targets.values()].filter((target) => target.siteId === siteId);
  }

  async setTargetEnabled(targetId: string, enabled: boolean): Promise<void> {
    const target = this.targets.get(targetId);
    if (!target) throw new Error('target not found');
    target.enabled = enabled;
  }

  async setDefaultPageTarget(siteId: string, targetId: string): Promise<void> {
    const site = this.sites.get(siteId);
    const target = this.targets.get(targetId);
    if (!site || !target || target.siteId !== siteId || !target.enabled) throw new Error('target not found for site');
    site.defaultPageTargetId = targetId;
  }

  async createRule(siteId: string, priority: number, definition: unknown): Promise<RuleRecord> {
    const rule: RuleRecord = { id: `rule_${randomUUID()}`, siteId, priority, definition, status: 'draft', createdAt: new Date() };
    this.rules.set(rule.id, rule);
    return rule;
  }

  async updateRule(siteId: string, ruleId: string, priority: number, definition: unknown): Promise<RuleRecord | null> {
    const rule = this.rules.get(ruleId);
    if (!rule || rule.siteId !== siteId) return null;
    Object.assign(rule, { priority, definition, status: 'draft' });
    return rule;
  }

  async deleteRule(siteId: string, ruleId: string): Promise<boolean> {
    if (this.rules.get(ruleId)?.siteId !== siteId) return false;
    return this.rules.delete(ruleId);
  }

  async listDraftRules(siteId: string): Promise<RuleRecord[]> {
    return [...this.rules.values()].filter((rule) => rule.siteId === siteId && rule.status === 'draft');
  }

  async listRules(siteId: string): Promise<RuleRecord[]> {
    return [...this.rules.values()].filter((rule) => rule.siteId === siteId);
  }

  async publishRules(ruleIds: string[]): Promise<void> {
    for (const id of ruleIds) {
      const rule = this.rules.get(id);
      if (rule) rule.status = 'published';
    }
  }

  async createRelease(input: ReleaseInput, ruleIds: string[] = []): Promise<ReleaseRecord> {
    if (this.releases.has(input.id)) throw new Error('release already exists');
    const release: ReleaseRecord = { ...input, manifest: deepFreeze(cloneManifest(input.manifest)), createdAt: new Date(), isCurrent: false, distributionStatus: 'pending', distributionError: null };
    const rules = ruleIds.map((id) => this.rules.get(id));
    if (rules.some((rule) => !rule || rule.siteId !== input.siteId)) throw new Error('rule not found for site');
    for (const rule of rules) rule!.status = 'published';
    this.releases.set(release.id, release);
    return cloneRelease(release);
  }

  async setReleaseDistribution(releaseId: string, distributionStatus: DistributionStatus, distributionError: string | null): Promise<ReleaseRecord> {
    const release = this.releases.get(releaseId);
    if (!release) throw new Error('release not found');
    release.distributionStatus = distributionStatus;
    release.distributionError = distributionError;
    if (distributionStatus === 'published') {
      for (const candidate of this.releases.values()) {
        if (candidate.siteId === release.siteId) candidate.isCurrent = candidate.id === release.id;
      }
    }
    return cloneRelease(release);
  }

  async listReleases(siteId: string): Promise<ReleaseRecord[]> {
    return [...this.releases.values()].reverse().filter((release) => release.siteId === siteId).map(cloneRelease);
  }

  async insertEvents(events: EventInput[]): Promise<number> {
    let inserted = 0;
    for (const event of events) {
      const key = eventDedupKey(event);
      if (this.events.has(key)) continue;
      this.events.set(key, { ...event, occurredAt: new Date(event.occurredAt) });
      inserted += 1;
    }
    return inserted;
  }

  async getReport(siteId: string, from?: Date, to?: Date): Promise<ReportRow[]> {
    const groups = new Map<string, ReportRow>();
    for (const event of this.events.values()) {
      if (event.siteId !== siteId) continue;
      if (from && event.occurredAt < from) continue;
      if (to && event.occurredAt >= to) continue;
      const key = [event.ruleId ?? '', event.experimentId ?? '', event.variantId ?? ''].join('\u0000');
      const row = groups.get(key) ?? { ruleId: event.ruleId, experimentId: event.experimentId, variantId: event.variantId, exposures: 0, clicks: 0, conversions: 0, conversionRate: 0 };
      if (event.type === 'exposure') row.exposures += 1;
      if (event.type === 'click') row.clicks += 1;
      if (event.type === 'conversion') row.conversions += 1;
      row.conversionRate = row.exposures === 0 ? 0 : row.conversions / row.exposures;
      groups.set(key, row);
    }
    return [...groups.values()].sort((a, b) => `${a.ruleId ?? ''}:${a.experimentId ?? ''}:${a.variantId ?? ''}`.localeCompare(`${b.ruleId ?? ''}:${b.experimentId ?? ''}:${b.variantId ?? ''}`));
  }

  async recordAuditLog(input: AuditLogInput): Promise<AuditLogRecord> {
    const record: AuditLogRecord = { ...input, id: `audit_${randomUUID()}`, createdAt: new Date() };
    this.auditLogs.push({ ...record, metadata: input.metadata ? structuredClone(input.metadata) : undefined });
    return { ...record, metadata: input.metadata ? structuredClone(input.metadata) : undefined };
  }

  async listAuditLogs(): Promise<AuditLogRecord[]> {
    return this.auditLogs.map((record) => ({ ...record, createdAt: new Date(record.createdAt), metadata: record.metadata ? structuredClone(record.metadata) : undefined }));
  }
}

export function eventDedupKey(event: Pick<EventInput, 'siteId' | 'visitorId' | 'type' | 'releaseId' | 'occurredAt'>): string {
  return [event.siteId, event.visitorId, event.type, event.releaseId, new Date(event.occurredAt).toISOString()].join(':');
}

export function cloneManifest(manifest: PublishedManifest): PublishedManifest {
  return structuredClone(manifest);
}

export function deepFreeze<T>(value: T): T {
  if (value && typeof value === 'object') {
    for (const child of Object.values(value as object)) deepFreeze(child);
    Object.freeze(value);
  }
  return value;
}

function cloneRelease(release: ReleaseRecord): ReleaseRecord {
  return { ...release, createdAt: new Date(release.createdAt), manifest: cloneManifest(release.manifest) };
}
