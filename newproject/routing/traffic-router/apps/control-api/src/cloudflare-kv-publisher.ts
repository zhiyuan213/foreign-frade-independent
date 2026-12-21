import type { PublishedManifest } from '@traffic-router/protocol';

/**
 * The small subset of the Workers KV API used by the control plane. Keeping
 * this interface local makes the release path testable without a live account.
 */
export interface ManifestKvNamespace {
  put(key: string, value: string, options?: { signal?: AbortSignal }): Promise<void>;
  get(key: string, type?: 'text' | 'json', options?: { signal?: AbortSignal }): Promise<string | unknown | null>;
  delete?(key: string, options?: { signal?: AbortSignal }): Promise<void>;
}

export interface CloudflareKvManifestPublisherOptions {
  /** Maximum time to wait for a cancellable KV write. */
  putTimeoutMs?: number;
  /** Maximum time to wait for reads and recovery operations. */
  timeoutMs?: number;
  /** Explicit alias for timeoutMs used by callers that configure all operations. */
  operationTimeoutMs?: number;
}

export class CloudflareKvManifestPublisher {
  private readonly putTimeoutMs: number;
  private readonly timeoutMs: number;
  private readonly queues = new Map<string, Promise<void>>();
  private readonly versions = new Map<string, number>();

  constructor(
    private readonly manifests: ManifestKvNamespace,
    options: CloudflareKvManifestPublisherOptions = {},
  ) {
    const operationTimeoutMs = options.operationTimeoutMs ?? options.timeoutMs;
    this.putTimeoutMs = options.putTimeoutMs ?? operationTimeoutMs ?? 10_000;
    this.timeoutMs = operationTimeoutMs ?? this.putTimeoutMs;
  }

  /**
   * Publish only immutable, API-created release snapshots. The host key is a
   * pointer to the current immutable release; it is never used for drafts.
   * A read-after-write check protects against an acknowledged but incomplete
   * KV write. Writes are cancellable; a timeout never starts a compensating
   * rollback write, because the original request could still complete later
   * and race that rollback. Once a write has completed, a failed read-back
   * verification may safely restore the prior pointer.
   */
  async publish(hostname: string, manifest: PublishedManifest): Promise<void> {
    const normalizedHostname = normalizeHostname(hostname);
    assertPublishedManifest(manifest);
    const key = `host:${normalizedHostname}`;
    const previousRun = this.queues.get(normalizedHostname) ?? Promise.resolve();
    const version = (this.versions.get(normalizedHostname) ?? 0) + 1;
    this.versions.set(normalizedHostname, version);
    const run = previousRun.catch(() => undefined).then(() => this.publishSerialized(key, normalizedHostname, version, manifest));
    const tracked = run.then(() => undefined, () => undefined).finally(() => {
      if (this.queues.get(normalizedHostname) === tracked) this.queues.delete(normalizedHostname);
    });
    this.queues.set(normalizedHostname, tracked);
    return run;
  }

  private async publishSerialized(key: string, hostname: string, version: number, manifest: PublishedManifest): Promise<void> {
    const previous = await withTimeout(
      (signal) => this.manifests.get(key, 'text', { signal }),
      this.timeoutMs,
      'KV manifest get timed out',
    );
    const previousText = typeof previous === 'string' ? previous : previous == null ? null : JSON.stringify(previous);
    const serialized = JSON.stringify(manifest);

    await withTimeout(
      (signal) => this.manifests.put(key, serialized, { signal }),
      this.putTimeoutMs,
      'KV manifest put timed out',
    );
    try {
      const stored = await withTimeout(
        (signal) => this.manifests.get(key, 'json', { signal }),
        this.timeoutMs,
        'KV manifest verification get timed out',
      );
      const parsed = parseStoredManifest(stored);
      if (parsed.siteId !== manifest.siteId || parsed.releaseId !== manifest.releaseId) {
        throw new Error('manifest verification failed');
      }
    } catch (error) {
      if (this.versions.get(hostname) === version) {
        await restoreCompletedWrite(this.manifests, key, previousText, this.timeoutMs);
      }
      throw error;
    }
  }
}

export function assertPublishedManifest(manifest: PublishedManifest): void {
  if (!manifest || typeof manifest !== 'object') throw new Error('published manifest required');
  if (typeof manifest.siteId !== 'string' || manifest.siteId.trim() === '') throw new Error('manifest siteId required');
  if (typeof manifest.releaseId !== 'string' || !/^rel_[A-Za-z0-9-]+$/.test(manifest.releaseId) || /draft/i.test(manifest.releaseId)) {
    throw new Error('published release id required');
  }
  if (typeof manifest.defaultPageTargetId !== 'string' || !Array.isArray(manifest.rules) || !manifest.pageTargets || typeof manifest.pageTargets !== 'object') {
    throw new Error('invalid published manifest target mapping');
  }
  for (const [targetId, target] of Object.entries(manifest.pageTargets)) {
    if (!targetId || !target || !Number.isSafeInteger(target.wpPageId) || target.wpPageId <= 0) throw new Error('invalid published manifest target mapping');
  }
}

function normalizeHostname(hostname: string): string {
  if (typeof hostname !== 'string') throw new Error('hostname required');
  const value = hostname.trim().toLowerCase();
  if (!value || value.includes('/') || value.includes(':') || value.includes(' ')) throw new Error('hostname must be a bare hostname');
  return value;
}

function parseStoredManifest(value: string | unknown | null): PublishedManifest {
  if (value === null || value === undefined) throw new Error('manifest verification failed');
  const parsed = typeof value === 'string' ? JSON.parse(value) as unknown : value;
  if (!parsed || typeof parsed !== 'object') throw new Error('manifest verification failed');
  return parsed as PublishedManifest;
}

async function withTimeout<T>(operation: (signal: AbortSignal) => Promise<T>, timeoutMs: number, message: string): Promise<T> {
  const controller = new AbortController();
  const duration = Number.isFinite(timeoutMs) && timeoutMs > 0 ? timeoutMs : 10_000;
  let timer: ReturnType<typeof setTimeout> | undefined;
  try {
    return await Promise.race([
      operation(controller.signal),
      new Promise<T>((_, reject) => {
        timer = setTimeout(() => {
          controller.abort();
          reject(new Error(message));
        }, duration);
      }),
    ]);
  } finally {
    if (timer) clearTimeout(timer);
  }
}

async function restoreCompletedWrite(manifests: ManifestKvNamespace, key: string, previous: string | null, timeoutMs: number): Promise<void> {
  try {
    if (previous !== null) {
      await withTimeout((signal) => manifests.put(key, previous, { signal }), timeoutMs, 'KV manifest restore put timed out');
    } else if (manifests.delete) {
      await withTimeout((signal) => manifests.delete!(key, { signal }), timeoutMs, 'KV manifest restore delete timed out');
    }
  } catch {
    // Preserve the verification error; recovery is best effort after a settled write.
  }
}

export interface CloudflareKvApiOptions {
  accountId: string;
  namespaceId: string;
  apiToken: string;
  fetcher?: typeof fetch;
}

/** REST-backed KV namespace for the long-running control API process. */
export class CloudflareKvApiNamespace implements ManifestKvNamespace {
  private readonly fetcher: typeof fetch;

  constructor(private readonly options: CloudflareKvApiOptions) {
    this.fetcher = options.fetcher ?? fetch;
  }

  async put(key: string, value: string, options: { signal?: AbortSignal } = {}): Promise<void> {
    await this.request(key, { method: 'PUT', body: value, signal: options.signal, headers: { 'content-type': 'application/json' } });
  }

  async get(key: string, type: 'text' | 'json' = 'text', options: { signal?: AbortSignal } = {}): Promise<string | unknown | null> {
    const response = await this.request(key, { method: 'GET', signal: options.signal });
    if (response.status === 404) return null;
    const text = await response.text();
    return type === 'json' ? JSON.parse(text) as unknown : text;
  }

  async delete(key: string, options: { signal?: AbortSignal } = {}): Promise<void> {
    await this.request(key, { method: 'DELETE', signal: options.signal });
  }

  private async request(key: string, init: RequestInit): Promise<Response> {
    const url = `https://api.cloudflare.com/client/v4/accounts/${encodeURIComponent(this.options.accountId)}/storage/kv/namespaces/${encodeURIComponent(this.options.namespaceId)}/values/${encodeURIComponent(key)}`;
    const response = await this.fetcher(url, {
      ...init,
      redirect: 'error',
      headers: {
        authorization: `Bearer ${this.options.apiToken}`,
        ...(init.headers ?? {}),
      },
    });
    if (!response.ok && response.status !== 404) {
      throw new Error(`Cloudflare KV request failed (${response.status})`);
    }
    return response;
  }
}

export function createCloudflareKvPublisherFromEnv(env: NodeJS.ProcessEnv = process.env): CloudflareKvManifestPublisher {
  const accountId = env.CLOUDFLARE_ACCOUNT_ID ?? env.CF_ACCOUNT_ID;
  const namespaceId = env.CLOUDFLARE_KV_NAMESPACE_ID ?? env.CF_KV_NAMESPACE_ID;
  const apiToken = env.CLOUDFLARE_API_TOKEN ?? env.CF_API_TOKEN;
  if (!accountId || !namespaceId || !apiToken) {
    throw new Error('CLOUDFLARE_ACCOUNT_ID, CLOUDFLARE_KV_NAMESPACE_ID and CLOUDFLARE_API_TOKEN are required');
  }
  return new CloudflareKvManifestPublisher(new CloudflareKvApiNamespace({ accountId, namespaceId, apiToken }));
}
