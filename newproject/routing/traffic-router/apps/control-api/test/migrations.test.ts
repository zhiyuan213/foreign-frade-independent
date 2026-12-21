import { readFile } from 'node:fs/promises';
import { randomUUID } from 'node:crypto';
import { fileURLToPath } from 'node:url';

import { describe, expect, test } from 'vitest';
import { PGlite } from '@electric-sql/pglite';
import { drizzle } from 'drizzle-orm/pglite';
import { migrate } from 'drizzle-orm/pglite/migrator';
import { HostnameConflictError } from '../src/repository.js';
import { PostgresControlRepository } from '../src/db/postgres-repository.js';
import * as schema from '../src/db/schema.js';

const migrationUrl = new URL('../drizzle/0000_control_integrity.sql', import.meta.url);

describe('control-plane baseline migration', () => {
  test('creates every schema table before adding cyclic foreign keys', async () => {
    const sql = await readFile(migrationUrl, 'utf8');

    for (const table of ['workspaces', 'users', 'memberships', 'sites', 'page_targets', 'rules', 'releases']) {
      expect(sql).toMatch(new RegExp(`CREATE TABLE (?:IF NOT EXISTS )?"${table}"`, 'i'));
    }
    expect(sql).toMatch(/PRIMARY KEY\s*\("workspace_id",\s*"user_id"\)/i);
    expect(sql).toMatch(/CONSTRAINT "sites_default_page_target_fk"[^;]*REFERENCES (?:"public"\.)?"page_targets"\("id"\)/i);
    expect(sql).toMatch(/CONSTRAINT "releases_previous_release_fk"[^;]*REFERENCES (?:"public"\.)?"releases"\("id"\)/i);
    expect(sql.indexOf('CREATE TABLE IF NOT EXISTS "page_targets"')).toBeLessThan(sql.indexOf('ALTER TABLE "sites"'));
    expect(sql.indexOf('CREATE TABLE IF NOT EXISTS "releases"')).toBeLessThan(sql.indexOf('ALTER TABLE "releases"'));
  });

  test('marks historical releases as published while defaulting new releases to pending', async () => {
    const client = new PGlite();
    try {
      await client.exec(await readFile(migrationUrl, 'utf8'));
      const workspaceId = randomUUID();
      const userId = randomUUID();
      const siteId = randomUUID();
      await client.query('INSERT INTO workspaces (id, name) VALUES ($1, $2)', [workspaceId, 'Upgrade']);
      await client.query('INSERT INTO users (id, email) VALUES ($1, $2)', [userId, 'upgrade@example.com']);
      await client.query('INSERT INTO sites (id, workspace_id, hostname) VALUES ($1, $2, $3)', [siteId, workspaceId, 'upgrade.example']);
      await client.query('INSERT INTO releases (id, site_id, manifest, created_by_user_id) VALUES ($1, $2, $3, $4)', ['rel_old', siteId, '{}', userId]);
      await client.exec(await readFile(new URL('../drizzle/0001_release_distribution.sql', import.meta.url), 'utf8'));
      await client.query('INSERT INTO releases (id, site_id, manifest, created_by_user_id) VALUES ($1, $2, $3, $4)', ['rel_new', siteId, '{}', userId]);
      const result = await client.query('SELECT id, distribution_status FROM releases ORDER BY id');
      expect(result.rows).toEqual([{ id: 'rel_new', distribution_status: 'pending' }, { id: 'rel_old', distribution_status: 'published' }]);
    } finally {
      await client.close();
    }
  }, 20000);

  test('migrates an empty PostgreSQL database and enforces default target eligibility', async () => {
    const client = new PGlite();
    try {
      const db = drizzle(client, { schema });
      const migrationsFolder = fileURLToPath(new URL('../drizzle', import.meta.url));
      await migrate(db, { migrationsFolder });
      await migrate(db, { migrationsFolder }); // A second deploy must be safe.
      const workspaceId = randomUUID();
      const userId = randomUUID();
      await db.insert(schema.workspaces).values({ id: workspaceId, name: 'Migration test' });
      await db.insert(schema.users).values({ id: userId, email: 'migration@example.com' });
      await db.insert(schema.memberships).values({ workspaceId, userId, role: 'Owner' });
      // Both drivers use the same PostgreSQL query builder; execute the production SQL in PGlite.
      const repository = new PostgresControlRepository(db as unknown as ConstructorParameters<typeof PostgresControlRepository>[0]);
      const site = await repository.createSite(workspaceId, 'migration.example');
      const otherSite = await repository.createSite(workspaceId, 'other.example');
      await expect(repository.createSite(workspaceId, 'migration.example')).rejects.toBeInstanceOf(HostnameConflictError);
      await expect(repository.createSite(randomUUID(), 'missing-workspace.example')).rejects.not.toBeInstanceOf(HostnameConflictError);
      const target = await repository.createTarget(site.id, 1, '/');
      const otherTarget = await repository.createTarget(otherSite.id, 2, '/');
      await expect(repository.setDefaultPageTarget(site.id, otherTarget.id)).rejects.toThrow('target not found for site');
      await repository.setDefaultPageTarget(site.id, target.id);
      expect((await repository.getSite(workspaceId, site.id))?.defaultPageTargetId).toBe(target.id);
      await repository.setTargetEnabled(target.id, false);
      await expect(repository.setDefaultPageTarget(site.id, target.id)).rejects.toThrow('target not found for site');
      await expect(repository.setDefaultPageTarget(site.id, randomUUID())).rejects.toThrow('target not found for site');
      expect((await repository.getMembership(workspaceId, userId))?.role).toBe('Owner');
    } finally {
      await client.close();
    }
  }, 20000);

  test('atomically saves release snapshots and rule states, rolling back on a rule update failure', async () => {
    const client = new PGlite();
    try {
      const db = drizzle(client, { schema });
      await migrate(db, { migrationsFolder: fileURLToPath(new URL('../drizzle', import.meta.url)) });
      const workspaceId = randomUUID();
      const userId = randomUUID();
      await db.insert(schema.workspaces).values({ id: workspaceId, name: 'Release test' });
      await db.insert(schema.users).values({ id: userId, email: 'release@example.com' });
      const repository = new PostgresControlRepository(db as unknown as ConstructorParameters<typeof PostgresControlRepository>[0]);
      const site = await repository.createSite(workspaceId, 'release.example');
      const target = await repository.createTarget(site.id, 1, '/');
      const rule = await repository.createRule(site.id, 1, { match: {}, action: { type: 'render', pageTargetId: target.id } });
      const input = { id: 'rel_transaction', siteId: site.id, createdByUserId: userId, previousReleaseId: null, manifest: { siteId: site.id, releaseId: 'rel_transaction', defaultPageTargetId: target.id, rules: [{ id: rule.id, priority: 1, match: {}, action: { type: 'render' as const, pageTargetId: target.id } }] } };
      await client.exec(`CREATE FUNCTION reject_rule_update() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'rule write failed'; END $$;
        CREATE TRIGGER reject_rule_update BEFORE UPDATE ON rules FOR EACH ROW EXECUTE FUNCTION reject_rule_update();`);
      await expect(repository.createRelease(input, [rule.id])).rejects.toThrow();
      expect(await repository.listReleases(site.id)).toEqual([]);
      expect(await repository.listDraftRules(site.id)).toHaveLength(1);
      await client.exec('DROP TRIGGER reject_rule_update ON rules');
      const release = await repository.createRelease(input, [rule.id]);
      expect(release).toMatchObject({ distributionStatus: 'pending', distributionError: null });
      expect(await repository.listDraftRules(site.id)).toEqual([]);
      await repository.setReleaseDistribution(release.id, 'failed', 'edge unavailable');
      expect((await repository.listReleases(site.id))[0]).toMatchObject({ manifest: input.manifest, distributionStatus: 'failed', distributionError: 'edge unavailable' });

      const first = await repository.createRelease({ ...input, id: 'rel_first', manifest: { ...input.manifest, releaseId: 'rel_first' } });
      const second = await repository.createRelease({ ...input, id: 'rel_second', previousReleaseId: first.id, manifest: { ...input.manifest, releaseId: 'rel_second' } });
      await repository.setReleaseDistribution(first.id, 'published', null);
      await repository.setReleaseDistribution(second.id, 'published', null);
      expect(await repository.listReleases(site.id)).toEqual(expect.arrayContaining([
        expect.objectContaining({ id: first.id, isCurrent: false, distributionStatus: 'published' }),
        expect.objectContaining({ id: second.id, isCurrent: true, distributionStatus: 'published' }),
      ]));
      await repository.setReleaseDistribution(first.id, 'published', null);
      expect(await repository.listReleases(site.id)).toEqual(expect.arrayContaining([
        expect.objectContaining({ id: first.id, isCurrent: true, distributionStatus: 'published' }),
        expect.objectContaining({ id: second.id, isCurrent: false, distributionStatus: 'published' }),
      ]));
      const otherSite = await repository.createSite(workspaceId, 'rules-isolation.example');
      const nextDefinition = { match: { pathPrefix: '/edited/' }, action: { type: 'render', pageTargetId: target.id } };
      expect(await repository.updateRule(otherSite.id, rule.id, 99, nextDefinition)).toBeNull();
      expect(await repository.deleteRule(otherSite.id, rule.id)).toBe(false);
      expect(await repository.updateRule(site.id, rule.id, 99, nextDefinition)).toMatchObject({ id: rule.id, priority: 99, status: 'draft', definition: nextDefinition });
      expect((await repository.listReleases(site.id)).find((item) => item.id === first.id)!.manifest).toEqual(first.manifest);
      expect(await repository.deleteRule(site.id, rule.id)).toBe(true);
      expect(await repository.deleteRule(site.id, rule.id)).toBe(false);
      expect(await repository.listRules(site.id)).toEqual([]);
      expect((await repository.listReleases(site.id)).find((item) => item.id === first.id)!.manifest).toEqual(first.manifest);
    } finally {
      await client.close();
    }
  }, 20000);
});
