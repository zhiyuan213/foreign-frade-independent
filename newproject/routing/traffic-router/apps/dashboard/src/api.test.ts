import { afterEach, describe, expect, it, vi } from 'vitest';
import { api } from './api';

afterEach(() => { vi.unstubAllGlobals(); });
describe('control API client', () => {
  it('accepts a successful empty DELETE response', async () => {
    vi.stubGlobal('localStorage', { getItem: () => null });
    vi.stubGlobal('fetch', vi.fn(async () => new Response(null, { status: 204 })));
    await expect(api('/sites/a/rules/b', { method: 'DELETE' })).resolves.toBeUndefined();
  });
  it('retains server errors for rejected rule updates', async () => {
    vi.stubGlobal('localStorage', { getItem: () => null });
    vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ error: 'rule definition is invalid' }), { status: 400 })));
    await expect(api('/sites/a/rules/b', { method: 'PATCH' })).rejects.toThrow('rule definition is invalid');
  });
  it('does not declare an empty JSON body when deleting or publishing', async () => {
    vi.stubGlobal('localStorage', { getItem: () => null });
    const fetcher = vi.fn(async () => new Response(null, { status: 204 }));
    vi.stubGlobal('fetch', fetcher);
    await api('/sites/a/rules/b', { method: 'DELETE' });
    await api('/sites/a/releases', { method: 'POST' });
    for (const [, init] of fetcher.mock.calls as unknown as Array<[string, RequestInit]>) {
      expect(new Headers(init.headers).has('content-type')).toBe(false);
    }
  });
});
