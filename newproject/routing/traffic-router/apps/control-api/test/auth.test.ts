import { createHmac } from 'node:crypto';

import { describe, expect, test } from 'vitest';

import { buildApp, type ManifestPublisher } from '../src/app.js';
import { createJwtAuthResolver } from '../src/auth.js';
import { InMemoryControlRepository } from '../src/repository.js';

const jwtSecret = 'test-only-jwt-secret';

function signedToken(claims: Record<string, unknown>, secret = jwtSecret): string {
  const header = Buffer.from(JSON.stringify({ alg: 'HS256', typ: 'JWT' })).toString('base64url');
  const payload = Buffer.from(JSON.stringify(claims)).toString('base64url');
  const signature = createHmac('sha256', secret).update(`${header}.${payload}`).digest('base64url');
  return `${header}.${payload}.${signature}`;
}

function createFixture() {
  const repository = new InMemoryControlRepository();
  repository.addMembership('workspace-a', 'owner-1', 'Owner');
  repository.addMembership('workspace-a', 'viewer-1', 'Viewer');
  const publisher: ManifestPublisher = { async publish(): Promise<void> {} };
  return buildApp({ repository, publisher, authResolver: createJwtAuthResolver(jwtSecret) });
}

describe('JWT authentication', () => {
  test('accepts a valid signed Bearer token and derives the user from sub', async () => {
    const app = createFixture();
    const token = signedToken({ sub: 'owner-1', workspace_id: 'workspace-a' });

    const response = await app.inject({ method: 'POST', url: '/sites', headers: { authorization: `Bearer ${token}` }, payload: { hostname: 'signed.example' } });

    expect(response.statusCode).toBe(201);
  });

  test.each([
    ['no token', undefined],
    ['forged signature', signedToken({ sub: 'owner-1', workspace_id: 'workspace-a' }, 'attacker-secret')],
    ['expired token', signedToken({ sub: 'owner-1', workspace_id: 'workspace-a', exp: 1 })],
    ['future token', signedToken({ sub: 'owner-1', workspace_id: 'workspace-a', nbf: 9999999999 })],
    ['missing workspace', signedToken({ sub: 'owner-1' })],
    ['malformed token', 'not.a.jwt'],
  ])('returns 401 for %s', async (_name, token) => {
    const app = createFixture();
    const response = await app.inject({ method: 'GET', url: '/sites', headers: token ? { authorization: `Bearer ${token}` } : {} });

    expect(response.statusCode).toBe(401);
  });

  test('does not elevate a signed Viewer when the client forges an Owner role header', async () => {
    const app = createFixture();
    const token = signedToken({ sub: 'viewer-1', workspace_id: 'workspace-a', role: 'Owner' });

    const response = await app.inject({ method: 'POST', url: '/sites', headers: { authorization: `Bearer ${token}`, 'x-role': 'Owner', 'x-workspace-id': 'workspace-a' }, payload: { hostname: 'forged-role.example' } });

    expect(response.statusCode).toBe(403);
  });

  test('rejects an empty JWT secret at startup', () => {
    expect(() => createJwtAuthResolver('')).toThrow('JWT_SECRET is required');
  });
});
