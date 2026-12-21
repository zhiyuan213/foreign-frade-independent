import type { PublishedRule, RuleAction, RuleMatch } from '@traffic-router/protocol';
import { routingModes, type SiteRecord } from './repository.js';

type RuleDefinition = Omit<PublishedRule, 'id' | 'priority'>;

const prohibitedField = /crawler|bot|useragent|reviewer|iprange|ipaddress|ip_address/i;
const matchKeys = new Set(['pathPrefix', 'utm', 'countries', 'languages', 'devices', 'returning']);

export function isRoutingMode(value: unknown): value is (typeof routingModes)[number] {
  return typeof value === 'string' && (routingModes as readonly string[]).includes(value);
}

/** 站点反代源入口：必须为 http(s):// 绝对 URL，且禁止指向任何 hostname 本身（防反代递归）。 */
export function isOrigin(value: unknown): value is string {
  if (typeof value !== 'string' || value.length > 2000) return false;
  try {
    const url = new URL(value);
    return url.protocol === 'http:' || url.protocol === 'https:';
  } catch {
    return false;
  }
}

export function isInt32(value: unknown): value is number {
  return typeof value === 'number' && Number.isInteger(value) && value >= -2147483648 && value <= 2147483647;
}

export function normalizeHostname(value: unknown): string | null {
  if (typeof value !== 'string' || value.length === 0 || value.length > 253 || /[/?#:@]/.test(value)) return null;
  const hostname = value.toLowerCase();
  return /^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9][a-z0-9-]{0,61}[a-z0-9]$|^[a-z0-9]$/.test(hostname) ? hostname : null;
}

export function isLocalAbsolutePath(value: unknown): value is string {
  return typeof value === 'string' && value.startsWith('/') && !value.startsWith('//') && !value.includes('?') && !value.includes('#') && !value.includes('://') && !value.includes('\\');
}

export function parseRuleDefinition(value: unknown): RuleDefinition | null {
  if (!isRecord(value) || hasProhibitedField(value) || !onlyKeys(value, ['match', 'action', 'experimentId', 'variants'])) return null;
  const match = value.match === undefined ? {} : parseMatch(value.match);
  if (!match) return null;
  const action = value.action === undefined ? undefined : parseAction(value.action);
  const variants = value.variants === undefined ? undefined : parseVariants(value.variants);
  if (!action && !variants) return null;
  if (action && variants) return null;
  if (variants && (typeof value.experimentId !== 'string' || value.experimentId.length === 0)) return null;
  if (action && value.experimentId !== undefined) return null;
  return { match, ...(action ? { action } : {}), ...(variants ? { experimentId: value.experimentId as string, variants } : {}) };
}

export function targetsAreEnabled(definition: RuleDefinition, enabledTargetIds: Set<string>): boolean {
  if (definition.action?.type === 'site_redirect') return true;
  const ids = definition.action ? [definition.action.pageTargetId] : definition.variants?.map((variant) => variant.pageTargetId) ?? [];
  return ids.every((id) => enabledTargetIds.has(id));
}

export function redirectSiteIsRegistered(definition: RuleDefinition, source: SiteRecord, sites: SiteRecord[]): boolean {
  if (definition.action?.type !== 'site_redirect') return true;
  const siteId = definition.action.siteId;
  return sites.some((site) => site.id === siteId && site.id !== source.id && site.workspaceId === source.workspaceId
    && normalizeHostname(site.hostname) !== null && site.hostname.toLowerCase() !== source.hostname.toLowerCase());
}

function parseMatch(value: unknown): RuleMatch | null {
  if (!isRecord(value) || !onlyKeys(value, [...matchKeys])) return null;
  if (value.pathPrefix !== undefined && !isLocalAbsolutePath(value.pathPrefix)) return null;
  if (value.returning !== undefined && typeof value.returning !== 'boolean') return null;
  for (const key of ['countries', 'languages', 'devices'] as const) {
    const entries = value[key];
    if (entries !== undefined && (!Array.isArray(entries) || !entries.every((item: unknown) => typeof item === 'string'))) return null;
  }
  if (Array.isArray(value.devices) && !value.devices.every((device: unknown) => device === 'mobile' || device === 'desktop' || device === 'tablet')) return null;
  if (value.utm !== undefined && (!isRecord(value.utm) || !Object.values(value.utm).every((entry) => Array.isArray(entry) && entry.every((item) => typeof item === 'string')))) return null;
  const match: RuleMatch = {};
  if (typeof value.pathPrefix === 'string') match.pathPrefix = value.pathPrefix;
  if (typeof value.returning === 'boolean') match.returning = value.returning;
  if (Array.isArray(value.countries)) match.countries = (value.countries as string[]).map((country) => country.trim().toUpperCase());
  if (Array.isArray(value.languages)) match.languages = value.languages as string[];
  if (Array.isArray(value.devices)) match.devices = value.devices as RuleMatch['devices'];
  if (isRecord(value.utm)) match.utm = value.utm as RuleMatch['utm'];
  return match;
}

function parseAction(value: unknown): RuleAction | null {
  if (isRecord(value) && value.type === 'site_redirect') {
    if (!onlyKeys(value, ['type', 'siteId']) || typeof value.siteId !== 'string' || !value.siteId.trim()) return null;
    return { type: 'site_redirect', siteId: value.siteId };
  }
  if (!isRecord(value) || !onlyKeys(value, ['type', 'pageTargetId']) || (value.type !== 'render' && value.type !== 'redirect') || typeof value.pageTargetId !== 'string' || value.pageTargetId.length === 0) return null;
  return { type: value.type, pageTargetId: value.pageTargetId };
}

function parseVariants(value: unknown): Array<{ id: string; weight: number; pageTargetId: string }> | null {
  if (!Array.isArray(value) || value.length === 0) return null;
  const variants: Array<{ id: string; weight: number; pageTargetId: string }> = [];
  for (const valueItem of value) {
    if (!isRecord(valueItem) || !onlyKeys(valueItem, ['id', 'weight', 'pageTargetId']) || typeof valueItem.id !== 'string' || valueItem.id.length === 0 || typeof valueItem.weight !== 'number' || !Number.isSafeInteger(valueItem.weight) || valueItem.weight <= 0 || typeof valueItem.pageTargetId !== 'string' || valueItem.pageTargetId.length === 0) return null;
    variants.push({ id: valueItem.id, weight: valueItem.weight, pageTargetId: valueItem.pageTargetId });
  }
  return variants.reduce((total, variant) => total + variant.weight, 0) === 100 ? variants : null;
}

function hasProhibitedField(value: unknown): boolean {
  if (Array.isArray(value)) return value.some(hasProhibitedField);
  return isRecord(value) && Object.entries(value).some(([key, child]) => prohibitedField.test(key) || hasProhibitedField(child));
}

function onlyKeys(value: Record<string, unknown>, allowed: string[]): boolean {
  return Object.keys(value).every((key) => allowed.includes(key));
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}
