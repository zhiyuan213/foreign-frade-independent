import { describe, expect, test, vi } from 'vitest';

import { CloudflareKvManifestPublisher } from '../src/cloudflare-kv-publisher.js';
import type { PublishedManifest } from '@traffic-router/protocol';

const manifest: PublishedManifest = {
  siteId: 'site-1',
  releaseId: 'rel_new',
  defaultPageTargetId: 'target-1',
  pageTargets: { 'target-1': { wpPageId: 1 } },
  rules: [],
};

describe('Cloudflare KV manifest publisher', () => {
  test('does not rollback the pointer when KV put rejects', async () => {
    const namespace = {
      get: vi.fn().mockResolvedValue(JSON.stringify({ ...manifest, releaseId: 'rel_old' })),
      put: vi.fn().mockRejectedValue(new Error('KV unavailable')),
      delete: vi.fn(),
    };
    const publisher = new CloudflareKvManifestPublisher(namespace);

    await expect(publisher.publish('shop.example', manifest)).rejects.toThrow('KV unavailable');
    expect(namespace.put).toHaveBeenCalledTimes(1);
  });

  test('aborts a timed out pointer write instead of racing a rollback write', async () => {
    let resolvePut: (() => void) | undefined;
    let aborted = false;
    const namespace = {
      get: vi.fn().mockResolvedValue(JSON.stringify({ ...manifest, releaseId: 'rel_old' })),
      put: vi.fn().mockImplementation((_key: string, _value: string, options?: { signal?: AbortSignal }) => new Promise<void>((resolve, reject) => {
        resolvePut = resolve;
        options?.signal?.addEventListener('abort', () => {
          aborted = true;
          reject(new Error('aborted'));
        }, { once: true });
      })),
      delete: vi.fn(),
    };
    const publisher = new CloudflareKvManifestPublisher(namespace, { putTimeoutMs: 5 });

    await expect(publisher.publish('shop.example', manifest)).rejects.toThrow(/timed out/i);
    expect(aborted).toBe(true);
    expect(namespace.put).toHaveBeenCalledTimes(1);
    resolvePut?.();
  });

  test('passes an abort signal to every KV operation and times out a hanging read', async () => {
    const signals: AbortSignal[] = [];
    const namespace = {
      get: vi.fn().mockImplementation((_key: string, _type?: string, options?: { signal?: AbortSignal }) => new Promise(() => {
        if (options?.signal) signals.push(options.signal);
      })),
      put: vi.fn(),
      delete: vi.fn(),
    };
    const publisher = new CloudflareKvManifestPublisher(namespace, { timeoutMs: 5 });

    await expect(publisher.publish('shop.example', manifest)).rejects.toThrow(/timed out/i);
    expect(signals).toHaveLength(1);
    expect(signals[0]?.aborted).toBe(true);
  });

  test('serializes concurrent publishes for the same site', async () => {
    let active = 0;
    let maxActive = 0;
    let stored = JSON.stringify({ ...manifest, releaseId: 'rel_old' });
    const namespace = {
      get: vi.fn().mockImplementation(async () => stored),
      put: vi.fn().mockImplementation(async (_key: string, value: string) => {
        active += 1;
        maxActive = Math.max(maxActive, active);
        await new Promise((resolve) => setTimeout(resolve, 2));
        stored = value;
        active -= 1;
      }),
      delete: vi.fn(),
    };
    const publisher = new CloudflareKvManifestPublisher(namespace, { timeoutMs: 100 });

    await Promise.all([
      publisher.publish('shop.example', { ...manifest, releaseId: 'rel_one' }),
      publisher.publish('shop.example', { ...manifest, releaseId: 'rel_two' }),
    ]);
    expect(maxActive).toBe(1);
  });
});
