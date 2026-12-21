export type Device = 'mobile' | 'desktop' | 'tablet';

export interface RequestContext {
  path: string;
  utm: Record<string, string | undefined>;
  country: string | null;
  language: string | null;
  device: Device;
  visitorId: string;
  isReturning: boolean;
}

export interface RuleMatch {
  pathPrefix?: string;
  utm?: Record<string, string[]>;
  countries?: string[];
  languages?: string[];
  devices?: Device[];
  returning?: boolean;
}

export type RuleAction = {
  type: 'render' | 'redirect';
  pageTargetId: string;
  siteId?: never;
} | {
  type: 'site_redirect';
  siteId: string;
  pageTargetId?: never;
};

export interface ExperimentVariant {
  id: string;
  weight: number;
  pageTargetId: string;
}

export interface PublishedRule {
  id: string;
  priority: number;
  match: RuleMatch;
  experimentId?: string;
  variants?: ExperimentVariant[];
  action?: RuleAction;
}

/**
 * 反爬网关/斗篷分流模式（形态A 对接 RRS 用，站点级）。
 * - `smart`        = 走反爬网关：由 RRS 按访客分类（真人→A站、爬虫→B站、可疑→PoW）。
 * - `force_site_a` = 不走反爬，全部流量进 A 站（广告站）。
 * - `force_site_b` = 不走反爬，全部流量进 B 站（普货/合规站）。
 * 缺省为 `smart`，保持与未配置时行为一致。
 */
export type RoutingMode = 'smart' | 'force_site_a' | 'force_site_b';

export interface PublishedManifest {
  siteId: string;
  releaseId: string;
  defaultPageTargetId: string;
  /** 站点级反爬网关开关；缺省等价于 `smart`。 */
  routingMode?: RoutingMode;
  /** 站点级反代源入口（smart 模式走该站自己的反爬网关/RRS 源）。缺省回落 Worker 全局 ORIGIN_URL。 */
  origin?: string;
  /** Immutable targetId -> WordPress page mapping shipped with each release. */
  pageTargets?: Record<string, { wpPageId: number }>;
  /** Immutable registered destination hostnames, restricted to the site's workspace. */
  redirectSites?: Record<string, { hostname: string }>;
  rules: PublishedRule[];
}

export interface RouteDecision {
  pageTargetId: string;
  mode: 'render' | 'redirect' | 'site_redirect';
  redirectSiteId?: string;
  releaseId: string;
  ruleId?: string;
  experimentId?: string;
  variantId?: string;
}
