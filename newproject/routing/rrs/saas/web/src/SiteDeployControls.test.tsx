import { describe, it, expect } from "vitest";
import { renderToStaticMarkup } from "react-dom/server";
import { SiteDeployControls } from "./SiteDeployControls";
import type { Site } from "./types";

const base: Site = {
  id: "s1",
  tenant_id: "t1",
  name: "商店",
  domain: "shop.example.com",
  primary_url: "https://1.1.1.1",
  bot_url: "https://8.8.8.8",
  primary_mode: "proxy",
  bot_mode: "proxy",
  preset: "standard",
  config: {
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
    sticky: { enabled: true, ttl_sec: 2700, key_by: "ip_fp" },
    no_challenge_paths: ["/wp-login.php", "/wp-admin/"],
    expected_domains: ["facebook.com", "google.com"],
  },
  gateway_url: "https://gateway.example.com",
  gateway_token: "site-token-123456789",
  enabled: true,
  enabled_version: 2,
  status: "draft",
  domain_status: "pending",
  version: 3,
  created_at: "",
  updated_at: "",
};
describe("站点启用配置、下发配置与回滚配置", () => {
  it("已下发版本显示回执状态，并提供启用/下发/回滚/确认动作", () => {
    const html = renderToStaticMarkup(
      <SiteDeployControls
        site={{
          ...base,
          latest_deployment: {
            version: 2,
            status: "delivered",
            node: "http://gw:8093",
            details: {},
            created_at: "",
          },
        }}
        canAct
        onChanged={async () => {}}
      />,
    );
    expect(html).toContain("启用配置");
    expect(html).toContain("下发配置");
    expect(html).toContain("回滚 v1");
    expect(html).toContain("确认生效");
    expect(html).toContain("已下发 v2 · 未确认生效");
    expect(html).not.toContain("未下发");
  });
  it("网关确认后显示已生效版本", () => {
    const html = renderToStaticMarkup(
      <SiteDeployControls
        site={{
          ...base,
          latest_deployment: {
            version: 2,
            status: "confirmed",
            node: "http://gw:8093",
            details: {},
            created_at: "",
          },
        }}
        canAct
        onChanged={async () => {}}
      />,
    );
    expect(html).toContain("已生效 v2");
    expect(html).toContain("确认生效");
  });
  it("未启用版本且无网关地址时给出提示，回滚不可用", () => {
    const html = renderToStaticMarkup(
      <SiteDeployControls
        site={{ ...base, enabled_version: 0, gateway_url: "" }}
        canAct
        onChanged={async () => {}}
      />,
    );
    expect(html).toContain("未启用配置");
    expect(html).toContain("未配置网关地址，无法下发");
    expect(html).toContain("回滚");
    expect(html).toContain('disabled=""');
  });
  it("只启用过一个版本时回滚按钮禁用", () => {
    const html = renderToStaticMarkup(
      <SiteDeployControls
        site={{ ...base, enabled_version: 1 }}
        canAct
        onChanged={async () => {}}
      />,
    );
    expect(html).toContain("回滚");
    expect(html).toContain('disabled=""');
  });
  it("无权限时禁用动作", () => {
    const html = renderToStaticMarkup(
      <SiteDeployControls
        site={{ ...base, enabled_version: 0 }}
        canAct={false}
        onChanged={async () => {}}
      />,
    );
    expect(html).toContain('disabled=""');
  });
});

it("缺少令牌时禁止网关操作", () => {
  for (const token of [undefined, "", "   "]) {
    const html = renderToStaticMarkup(
      <SiteDeployControls
        site={{ ...base, gateway_token: token }}
        canAct
        onChanged={async () => {}}
      />,
    );
    const buttons = html.match(/<button\b[^>]*>[\s\S]*?<\/button>/g)!;
    for (const label of ["下发配置", "回滚", "确认生效"])
      expect(buttons.find((b) => b.includes(label))).toContain('disabled=""');
    expect(html).toContain("未配置网关令牌");
  }
});
it("地址和令牌完整时允许下发、回滚与确认", () => {
  const html = renderToStaticMarkup(
    <SiteDeployControls site={base} canAct onChanged={async () => {}} />,
  );
  const buttons = html.match(/<button\b[^>]*>[\s\S]*?<\/button>/g)!;
  for (const label of ["下发配置", "回滚", "确认生效"])
    expect(buttons.find((b) => b.includes(label))).not.toContain('disabled=""');
});

it("缺少令牌仍允许启用版本", () => {
  const html = renderToStaticMarkup(
    <SiteDeployControls
      site={{ ...base, gateway_token: "", enabled_version: 0 }}
      canAct
      onChanged={async () => {}}
    />,
  );
  const buttons = html.match(/<button\b[^>]*>[\s\S]*?<\/button>/g)!;
  expect(buttons.find((b) => b.includes("启用配置"))).not.toContain(
    'disabled=""',
  );
});
