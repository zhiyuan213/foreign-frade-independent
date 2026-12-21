import type { ReactNode } from "react";
import { Globe2 } from "lucide-react";
import type { Config } from "./types";
export const statusNames: Record<string, string> = {
  pending: "待申请开户",
  applied: "等待审核",
  approved: "已开通",
  suspended: "已停用",
  draft: "草稿",
};
export const date = (s?: string | null) =>
  s ? new Date(s).toLocaleString("zh-CN") : "未设置";
export const errorText = (e: unknown) =>
  e instanceof Error ? e.message : "操作失败，请重试";
const defaultPaths = ["/wp-login.php", "/wp-admin/"];
const defaultDomains = [
  "facebook.com",
  "m.facebook.com",
  "l.facebook.com",
  "lm.facebook.com",
  "google.com",
  "www.google.com",
  "googleadservices.com",
  "www.googleadservices.com",
  "doubleclick.net",
];
const stickyDefault = {
  enabled: true,
  ttl_sec: 2700,
  key_by: "ip_fp" as const,
};
export const presets: Record<string, Config> = {
  relaxed: {
    bot_threshold: -20,
    suspicious_threshold: 20,
    pow_enabled: true,
    pow_difficulty: 2,
    pow_ttl_seconds: 120,
    rate_limit: 40,
    html_rewrite: true,
    ip_blacklist: [],
    user_pow: { enabled: true, difficulty: 2 },
    bot_pow: { enabled: true, difficulty: 1 },
    sticky: { ...stickyDefault },
    no_challenge_paths: [...defaultPaths],
    expected_domains: [...defaultDomains],
  },
  standard: {
    bot_threshold: 0,
    suspicious_threshold: 30,
    pow_enabled: true,
    pow_difficulty: 3,
    pow_ttl_seconds: 120,
    rate_limit: 20,
    html_rewrite: true,
    ip_blacklist: [],
    user_pow: { enabled: true, difficulty: 3 },
    bot_pow: { enabled: true, difficulty: 1 },
    sticky: { ...stickyDefault },
    no_challenge_paths: [...defaultPaths],
    expected_domains: [...defaultDomains],
  },
  strict: {
    bot_threshold: 10,
    suspicious_threshold: 50,
    pow_enabled: true,
    pow_difficulty: 4,
    pow_ttl_seconds: 120,
    rate_limit: 10,
    html_rewrite: true,
    ip_blacklist: [],
    user_pow: { enabled: true, difficulty: 4 },
    bot_pow: { enabled: true, difficulty: 1 },
    sticky: { ...stickyDefault },
    no_challenge_paths: [...defaultPaths],
    expected_domains: [...defaultDomains],
  },
};
export function Badge({ value }: { value: string }) {
  return (
    <span
      className={`badge ${value === "approved" ? "green" : value === "suspended" ? "red" : ""}`}
    >
      <i />
      {statusNames[value] || value}
    </span>
  );
}
export function Field({
  label,
  children,
  hint,
}: {
  label: string;
  children: ReactNode;
  hint?: string;
}) {
  return (
    <label className="field">
      <span>{label}</span>
      {children}
      {hint && <small>{hint}</small>}
    </label>
  );
}
export function Notice({
  children,
  error = false,
}: {
  children: ReactNode;
  error?: boolean;
}) {
  return (
    <div
      className={`notice ${error ? "error" : ""}`}
      role={error ? "alert" : "status"}
    >
      {children}
    </div>
  );
}
export function Empty({
  title,
  children,
}: {
  title: string;
  children: ReactNode;
}) {
  return (
    <div className="empty">
      <Globe2 size={30} />
      <h3>{title}</h3>
      <p>{children}</p>
    </div>
  );
}

export function Heading({
  label,
  title,
  description,
  action,
}: {
  label: string;
  title: string;
  description: string;
  action?: ReactNode;
}) {
  return (
    <div className="heading">
      <div>
        <span className="eyebrow">{label}</span>
        <h1>{title}</h1>
        <p>{description}</p>
      </div>
      {action}
    </div>
  );
}
