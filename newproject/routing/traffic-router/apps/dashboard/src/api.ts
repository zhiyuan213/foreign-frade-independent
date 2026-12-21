const apiBase = import.meta.env.VITE_CONTROL_API_URL ?? 'http://localhost:3000';

export async function api<T>(path: string, options: RequestInit = {}): Promise<T> {
  const token = localStorage.getItem('trs_token');
  const headers = new Headers(options.headers);
  if (options.body !== undefined && options.body !== null && !headers.has('content-type')) headers.set('content-type', 'application/json');
  if (token && !headers.has('authorization')) headers.set('authorization', `Bearer ${token}`);
  const response = await fetch(`${apiBase}${path}`, {
    ...options,
    headers,
  });
  if (!response.ok) throw new Error((await response.json().catch(() => null))?.error ?? `请求失败 (${response.status})`);
  if (response.status === 204) return undefined as T;
  return response.json() as Promise<T>;
}

export type RoutingMode = 'smart' | 'force_site_a' | 'force_site_b';
export const routingModeLabels: Record<RoutingMode, string> = {
  smart: '智能屏蔽（走反爬网关）',
  force_site_a: '进入特品（全部进 A 站，不走反爬）',
  force_site_b: '进入正品（全部进 B 站，不走反爬）',
};

export interface Site { id: string; hostname: string; defaultPageTargetId: string | null; routingMode: RoutingMode; origin: string | null; }
export interface Target { id: string; path: string; wpPageId: number; enabled: boolean; }
export interface Rule { id: string; priority: number; definition: Record<string, unknown>; status: string; }
export interface Release { id: string; createdAt: string; isCurrent: boolean; distributionStatus: string; manifest: { rules: unknown[]; defaultPageTargetId: string; }; }
