import { boolean, foreignKey, index, integer, jsonb, pgEnum, pgTable, primaryKey, text, timestamp, uuid, type AnyPgColumn } from 'drizzle-orm/pg-core';

import type { PublishedManifest } from '@traffic-router/protocol';

export const membershipRole = pgEnum('membership_role', ['Owner', 'Operator', 'Analyst', 'Viewer']);
export const ruleStatus = pgEnum('rule_status', ['draft', 'published']);
export const distributionStatus = pgEnum('distribution_status', ['pending', 'published', 'failed']);
export const eventType = pgEnum('event_type', ['exposure', 'click', 'conversion']);
export const routingMode = pgEnum('routing_mode', ['smart', 'force_site_a', 'force_site_b']);

export const workspaces = pgTable('workspaces', {
  id: uuid('id').primaryKey(),
  name: text('name').notNull(),
  createdAt: timestamp('created_at', { withTimezone: true }).notNull().defaultNow(),
}, (table) => [index('workspaces_created_at_idx').on(table.createdAt)]);

export const users = pgTable('users', {
  id: uuid('id').primaryKey(),
  email: text('email').notNull().unique(),
  createdAt: timestamp('created_at', { withTimezone: true }).notNull().defaultNow(),
}, (table) => [index('users_created_at_idx').on(table.createdAt)]);

export const memberships = pgTable('memberships', {
  workspaceId: uuid('workspace_id').notNull().references(() => workspaces.id, { onDelete: 'cascade' }),
  userId: uuid('user_id').notNull().references(() => users.id, { onDelete: 'cascade' }),
  role: membershipRole('role').notNull(),
  createdAt: timestamp('created_at', { withTimezone: true }).notNull().defaultNow(),
}, (table) => [primaryKey({ columns: [table.workspaceId, table.userId], name: 'memberships_workspace_user_pk' }), index('memberships_created_at_idx').on(table.createdAt)]);

function pageTargetIdColumn(): AnyPgColumn {
  return pageTargets.id;
}

export const sites = pgTable('sites', {
  id: uuid('id').primaryKey(),
  workspaceId: uuid('workspace_id').notNull().references(() => workspaces.id, { onDelete: 'cascade' }),
  hostname: text('hostname').notNull().unique(),
  eventSiteKey: text('event_site_key').notNull().unique(),
  defaultPageTargetId: uuid('default_page_target_id'),
  routingMode: routingMode('routing_mode').notNull().default('smart'),
  origin: text('origin'),
  createdAt: timestamp('created_at', { withTimezone: true }).notNull().defaultNow(),
}, (table) => [
  foreignKey({ columns: [table.defaultPageTargetId], foreignColumns: [pageTargetIdColumn()], name: 'sites_default_page_target_fk' }).onDelete('set null'),
  index('sites_workspace_idx').on(table.workspaceId),
  index('sites_created_at_idx').on(table.createdAt),
  index('sites_default_page_target_idx').on(table.defaultPageTargetId),
]);

export const auditAction = pgEnum('audit_action', ['release.publish', 'release.rollback', 'permission.denied', 'plugin.signature_failure']);
export const auditOutcome = pgEnum('audit_outcome', ['success', 'failure', 'denied']);

export const auditLogs = pgTable('audit_logs', {
  id: uuid('id').primaryKey(),
  action: auditAction('action').notNull(),
  outcome: auditOutcome('outcome').notNull(),
  actorUserId: uuid('actor_user_id'),
  workspaceId: uuid('workspace_id'),
  siteId: uuid('site_id').references(() => sites.id, { onDelete: 'set null' }),
  releaseId: text('release_id'),
  metadata: jsonb('metadata'),
  createdAt: timestamp('created_at', { withTimezone: true }).notNull().defaultNow(),
}, (table) => [
  index('audit_logs_created_at_idx').on(table.createdAt),
  index('audit_logs_site_idx').on(table.siteId),
]);

export const pageTargets = pgTable('page_targets', {
  id: uuid('id').primaryKey(),
  siteId: uuid('site_id').notNull().references(() => sites.id, { onDelete: 'cascade' }),
  wpPageId: integer('wp_page_id').notNull(),
  path: text('path').notNull(),
  enabled: boolean('enabled').notNull().default(true),
  createdAt: timestamp('created_at', { withTimezone: true }).notNull().defaultNow(),
}, (table) => [index('page_targets_site_idx').on(table.siteId), index('page_targets_created_at_idx').on(table.createdAt)]);

export const rules = pgTable('rules', {
  id: uuid('id').primaryKey(),
  siteId: uuid('site_id').notNull().references(() => sites.id, { onDelete: 'cascade' }),
  priority: integer('priority').notNull(),
  definition: jsonb('definition').notNull(),
  status: ruleStatus('status').notNull().default('draft'),
  createdAt: timestamp('created_at', { withTimezone: true }).notNull().defaultNow(),
}, (table) => [index('rules_site_idx').on(table.siteId), index('rules_created_at_idx').on(table.createdAt)]);

export const releases = pgTable('releases', {
  id: text('id').primaryKey(),
  siteId: uuid('site_id').notNull().references(() => sites.id, { onDelete: 'cascade' }),
  manifest: jsonb('manifest').$type<PublishedManifest>().notNull(),
  createdAt: timestamp('created_at', { withTimezone: true }).notNull().defaultNow(),
  createdByUserId: uuid('created_by_user_id').notNull().references(() => users.id),
  previousReleaseId: text('previous_release_id'),
  isCurrent: boolean('is_current').notNull().default(false),
  distributionStatus: distributionStatus('distribution_status').notNull().default('pending'),
  distributionError: text('distribution_error'),
}, (table) => [
  foreignKey({ columns: [table.previousReleaseId], foreignColumns: [table.id], name: 'releases_previous_release_fk' }).onDelete('set null'),
  index('releases_site_idx').on(table.siteId),
  index('releases_created_at_idx').on(table.createdAt),
  index('releases_previous_release_idx').on(table.previousReleaseId),
]);

export const events = pgTable('events', {
  id: uuid('id').primaryKey(),
  siteId: uuid('site_id').notNull().references(() => sites.id, { onDelete: 'cascade' }),
  releaseId: text('release_id').notNull(),
  ruleId: text('rule_id'),
  experimentId: text('experiment_id'),
  variantId: text('variant_id'),
  visitorId: text('visitor_id').notNull(),
  type: eventType('type').notNull(),
  occurredAt: timestamp('occurred_at', { withTimezone: true }).notNull(),
  dedupKey: text('dedup_key').notNull().unique(),
  createdAt: timestamp('created_at', { withTimezone: true }).notNull().defaultNow(),
}, (table) => [
  index('events_site_occurred_at_idx').on(table.siteId, table.occurredAt),
  index('events_report_dimensions_idx').on(table.siteId, table.ruleId, table.experimentId, table.variantId),
]);
