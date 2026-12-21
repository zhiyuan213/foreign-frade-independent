export type Tenant = {
  id: string;
  status: string;
  site_limit: number;
  request_limit: number;
  expires_at: string | null;
  created_at: string;
};
export type Me = {
  user: {
    id: string;
    email: string;
    role: string;
    email_verified: boolean;
    registration_code_verified: boolean;
  };
  tenant: Tenant | null;
};
export type Application = {
  purpose: string;
  domains: string[];
  submitted_at: string;
};
export type RoutePowConfig = {
  enabled: boolean;
  difficulty: number;
};
export type StickyConfig = {
  enabled: boolean;
  ttl_sec: number;
  key_by: "ip" | "ip_ua" | "ip_fp";
};
export type Config = {
  bot_threshold: number;
  suspicious_threshold: number;
  pow_enabled: boolean;
  pow_difficulty: number;
  pow_ttl_seconds: number;
  rate_limit: number;
  html_rewrite: boolean;
  ip_blacklist: string[];
  user_pow: RoutePowConfig;
  bot_pow: RoutePowConfig;
  sticky: StickyConfig;
  no_challenge_paths: string[];
  expected_domains: string[];
};
export type SiteInput = {
  name: string;
  domain: string;
  primary_url: string;
  bot_url: string;
  primary_mode: string;
  bot_mode: string;
  preset: string;
  config: Config;
  gateway_url?: string;
  gateway_token?: string;
  enabled_version?: number;
};
export type DeploymentStatus = {
  version: number;
  status: "delivered" | "failed" | "confirmed";
  node: string;
  details: unknown;
  created_at: string;
};
export type Site = SiteInput & {
  enabled: boolean;
  enabled_version: number;
  id: string;
  tenant_id: string;
  status: string;
  domain_status: string;
  version: number;
  created_at: string;
  updated_at: string;
  latest_deployment?: DeploymentStatus;
};
export type Version = {
  version: number;
  config: SiteInput;
  created_at: string;
};
export type Audit = {
  id: string;
  tenant_id: string;
  actor_id: string;
  action: string;
  details: unknown;
  created_at: string;
};
export type AdminTenant = Tenant & {
  email: string;
  application: Application | null;
};

export type L0DatasetUpdate = {
  name: string;
  status: "success" | "failed";
  previous_count: number | null;
  current_count: number | null;
  updated_count: number;
  error: string;
};
export type L0UpdateRun = {
  recovered?: boolean;
  id: string;
  run_id: string;
  source: string;
  started_at: string;
  finished_at: string;
  received_at: string;
  status: "success" | "partial" | "failed";
  datasets: L0DatasetUpdate[];
};
