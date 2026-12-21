import { useState, useEffect, type FormEvent } from "react";
import { X, ShieldCheck, Check, Settings2 } from "lucide-react";
import { api } from "./api";
import { Field, Notice, presets, date, errorText } from "./common";
import type { Site, SiteInput, Config, Version } from "./types";
export function SiteEditor({
  site,
  onClose,
  saved,
}: {
  site: Site | null;
  onClose: () => void;
  saved: () => void;
}) {
  const [form, setForm] = useState<SiteInput>(() => {
    // 旧站点配置可能缺新字段：用标准预设补齐，html_rewrite 缺省开启。
    const normalize = (c: Partial<Config>): Config => ({
      ...presets.standard,
      ...c,
      html_rewrite: c.html_rewrite ?? true,
      ip_blacklist: Array.isArray(c.ip_blacklist) ? c.ip_blacklist : [],
      user_pow: { ...presets.standard.user_pow, ...(c.user_pow ?? {}) },
      bot_pow: { ...presets.standard.bot_pow, ...(c.bot_pow ?? {}) },
      sticky: { ...presets.standard.sticky, ...(c.sticky ?? {}) },
      no_challenge_paths: Array.isArray(c.no_challenge_paths)
        ? c.no_challenge_paths
        : [...presets.standard.no_challenge_paths],
      expected_domains: Array.isArray(c.expected_domains)
        ? c.expected_domains
        : [...presets.standard.expected_domains],
    });
    return site
      ? { ...site, config: normalize(site.config) }
      : {
          name: "",
          domain: "",
          primary_url: "",
          bot_url: "",
          primary_mode: "proxy",
          bot_mode: "proxy",
          preset: "standard",
          config: normalize({ ...presets.standard }),
          gateway_url: "",
        };
  }),
    [error, setError] = useState(""),
    [busy, setBusy] = useState(false),
    [advanced, setAdvanced] = useState(site?.preset === "custom"),
    [versions, setVersions] = useState<Version[]>([]);
  useEffect(() => {
    if (site)
      api<{ items: Version[] }>(`/sites/${site.id}/versions`)
        .then((r) => setVersions(r.items))
        .catch((e) => setError(errorText(e)));
  }, [site]);
  const update = (key: keyof SiteInput, value: unknown) =>
    setForm((f) => ({ ...f, [key]: value }));
  const config = (key: keyof Config, value: unknown) =>
    setForm((f) => ({
      ...f,
      preset: "custom",
      config: { ...f.config, [key]: value },
    }));
  async function save(e: FormEvent) {
    e.preventDefault();
    setBusy(true);
    setError("");
    const {
      name,
      domain,
      primary_url,
      bot_url,
      primary_mode,
      bot_mode,
      preset,
      config,
      gateway_url,
      gateway_token,
    } = form;
    try {
      await api(site ? `/sites/${site.id}` : "/sites", site ? "PUT" : "POST", {
        name,
        domain,
        primary_url,
        bot_url,
        primary_mode,
        bot_mode,
        preset,
        config,
        gateway_url,
        gateway_token,
        ...(site ? { version: site.version } : {}),
      });
      saved();
    } catch (e) {
      setError(errorText(e));
    } finally {
      setBusy(false);
    }
  }
  return (
    <div className="modal-backdrop">
      <section
        className="modal"
        role="dialog"
        aria-modal="true"
        aria-labelledby="site-editor-title"
      >
        <div className="modal-heading">
          <div>
            <span className="eyebrow">SITE CONFIGURATION</span>
            <h2 id="site-editor-title">{site ? "编辑站点配置" : "添加站点"}</h2>
          </div>
          <button
            className="icon-button"
            aria-label="关闭站点编辑"
            onClick={onClose}
            disabled={busy}
          >
            <X />
          </button>
        </div>
        <form onSubmit={save}>
          <div className="modal-body">
            {error && <Notice error>{error}</Notice>}
            <div className="two-col">
              <Field label="站点名称">
                <input
                  required
                  maxLength={100}
                  value={form.name}
                  onChange={(e) => update("name", e.target.value)}
                  placeholder="我的商店"
                />
              </Field>
              <Field
                label="接入域名"
                hint="保存后仍需域名验证，当前仅创建草稿。"
              >
                <input
                  required
                  value={form.domain}
                  onChange={(e) => update("domain", e.target.value)}
                  placeholder="shop.example.com"
                />
              </Field>
            </div>
            <h3 className="section-heading">双上游路由</h3>
            <div className="route-row">
              <Field label="主上游 · 正常流量">
                <input
                  type="url"
                  required
                  value={form.primary_url}
                  onChange={(e) => update("primary_url", e.target.value)}
                  placeholder="https://origin.example.com"
                />
              </Field>
              <Field label="处理方式">
                <select
                  value={form.primary_mode}
                  onChange={(e) => update("primary_mode", e.target.value)}
                >
                  <option value="proxy">反向代理</option>
                  <option value="redirect">307 跳转</option>
                </select>
              </Field>
            </div>
            <div className="route-row">
              <Field label="机器人上游">
                <input
                  type="url"
                  required
                  value={form.bot_url}
                  onChange={(e) => update("bot_url", e.target.value)}
                  placeholder="https://public.example.com"
                />
              </Field>
              <Field label="处理方式">
                <select
                  value={form.bot_mode}
                  onChange={(e) => update("bot_mode", e.target.value)}
                >
                  <option value="proxy">反向代理</option>
                  <option value="redirect">307 跳转</option>
                </select>
              </Field>
            </div>
            <p className="hint">
              仅接受公网 HTTP/HTTPS 的 80/443 端口。跳转会向访客显示目标地址。
            </p>
            <h3 className="section-heading">网关下发</h3>
            <Field
              label="网关管理地址"
              hint="必须为解析到公网 IP 的 HTTP/HTTPS 地址；不支持本机、Docker 内网及私网地址。用于「下发配置」推送到其 /admin/config。留空则无法下发。"
            >
              <input
                type="url"
                value={form.gateway_url}
                onChange={(e) => update("gateway_url", e.target.value)}
                placeholder="https://gw1.example.com"
              />
            </Field>
            <Field
              label="网关令牌（下发必填）"
              hint="该站点网关实例的 GATEWAY_ADMIN_TOKEN。配置后下发/回滚/确认使用站点专属凭据（至少16字符）；留空时无法下发、回滚或确认配置。"
            >
              <input
                type="password"
                value={form.gateway_token ?? ""}
                onChange={(e) => update("gateway_token", e.target.value)}
                placeholder="站点专属 Bearer 令牌"
                autoComplete="new-password"
              />
            </Field>
            <h3 className="section-heading">防护配置</h3>
            <div className="preset-grid">
              {[
                ["relaxed", "宽松", "减少验证干扰"],
                ["standard", "标准", "常规流量防护"],
                ["strict", "严格", "提高验证要求"],
              ].map(([id, name, desc]) => (
                <button
                  type="button"
                  key={id}
                  className={form.preset === id ? "preset selected" : "preset"}
                  onClick={() =>
                    setForm((f) => ({
                      ...f,
                      preset: id,
                      config: {
                        ...presets[id],
                        ip_blacklist: f.config.ip_blacklist ?? [],
                        no_challenge_paths:
                          f.config.no_challenge_paths ??
                          presets[id].no_challenge_paths,
                        expected_domains:
                          f.config.expected_domains ??
                          presets[id].expected_domains,
                      },
                    }))
                  }
                >
                  <ShieldCheck size={18} />
                  <strong>{name}</strong>
                  <small>{desc}</small>
                  {form.preset === id && <Check size={14} />}
                </button>
              ))}
            </div>
            <button
              type="button"
              className="text-button advanced"
              onClick={() => setAdvanced(!advanced)}
            >
              <Settings2 size={16} />
              {advanced ? "收起" : "展开"}高级参数{" "}
              {form.preset === "custom" && "· 自定义"}
            </button>
            {advanced && (
              <div className="two-col advanced-fields">
                {(
                  [
                    ["bot_threshold", "机器人阈值", -100, 100],
                    ["suspicious_threshold", "可信流量阈值", -100, 100],
                    ["pow_difficulty", "PoW 难度（前缀零数）", 1, 6],
                    ["pow_ttl_seconds", "挑战有效期（秒）", 30, 600],
                    ["rate_limit", "每分钟频率检测阈值", 1, 10000],
                  ] as const
                ).map(([key, label, min, max]) => (
                  <Field key={key} label={label}>
                    <input
                      type="number"
                      required
                      min={min}
                      max={max}
                      value={form.config[key]}
                      onChange={(e) => config(key, Number(e.target.value))}
                    />
                  </Field>
                ))}
                <Field label="可疑流量挑战">
                  <select
                    value={String(form.config.pow_enabled)}
                    onChange={(e) =>
                      config("pow_enabled", e.target.value === "true")
                    }
                  >
                    <option value="true">启用 PoW</option>
                    <option value="false">不启用，进入机器人上游</option>
                  </select>
                </Field>
                <Field label="HTML 绝对地址重写">
                  <select
                    value={String(form.config.html_rewrite)}
                    onChange={(e) =>
                      config("html_rewrite", e.target.value === "true")
                    }
                  >
                    <option value="true">启用（资产走同源，隐藏真实源站）</option>
                    <option value="false">不启用</option>
                  </select>
                </Field>
                <Field
                  label="IP 黑名单"
                  hint="每行一个 IPv4/IPv6，最多 2000 条。命中后直接判为机器人上游；需启用并下发后生效。"
                >
                  <textarea
                    rows={6}
                    value={(form.config.ip_blacklist ?? []).join("\n")}
                    onChange={(e) =>
                      config(
                        "ip_blacklist",
                        e.target.value
                          .split("\n")
                          .map((s) => s.trim())
                          .filter(Boolean),
                      )
                    }
                    placeholder={"203.0.113.10\n2001:db8::1"}
                    spellCheck={false}
                  />
                </Field>
                <Field label="A站（真人）PoW">
                  <select
                    value={String(form.config.user_pow.enabled)}
                    onChange={(e) =>
                      config("user_pow", {
                        ...form.config.user_pow,
                        enabled: e.target.value === "true",
                      })
                    }
                  >
                    <option value="true">启用</option>
                    <option value="false">关闭</option>
                  </select>
                </Field>
                <Field label="A站 PoW 难度">
                  <input
                    type="number"
                    required
                    min={1}
                    max={6}
                    value={form.config.user_pow.difficulty}
                    onChange={(e) =>
                      config("user_pow", {
                        ...form.config.user_pow,
                        difficulty: Number(e.target.value),
                      })
                    }
                  />
                </Field>
                <Field label="B站（安全页）PoW">
                  <select
                    value={String(form.config.bot_pow.enabled)}
                    onChange={(e) =>
                      config("bot_pow", {
                        ...form.config.bot_pow,
                        enabled: e.target.value === "true",
                      })
                    }
                  >
                    <option value="true">启用（轻挑战）</option>
                    <option value="false">关闭，直接进安全站</option>
                  </select>
                </Field>
                <Field label="B站 PoW 难度">
                  <input
                    type="number"
                    required
                    min={1}
                    max={6}
                    value={form.config.bot_pow.difficulty}
                    onChange={(e) =>
                      config("bot_pow", {
                        ...form.config.bot_pow,
                        difficulty: Number(e.target.value),
                      })
                    }
                  />
                </Field>
                <Field label="粘性版本缓存">
                  <select
                    value={String(form.config.sticky.enabled)}
                    onChange={(e) =>
                      config("sticky", {
                        ...form.config.sticky,
                        enabled: e.target.value === "true",
                      })
                    }
                  >
                    <option value="true">启用（防 A/B 抖动）</option>
                    <option value="false">关闭</option>
                  </select>
                </Field>
                <Field label="粘性窗口（秒）">
                  <input
                    type="number"
                    required
                    min={10}
                    max={86400}
                    value={form.config.sticky.ttl_sec}
                    onChange={(e) =>
                      config("sticky", {
                        ...form.config.sticky,
                        ttl_sec: Number(e.target.value),
                      })
                    }
                  />
                </Field>
                <Field label="粘性归并键">
                  <select
                    value={form.config.sticky.key_by}
                    onChange={(e) =>
                      config("sticky", {
                        ...form.config.sticky,
                        key_by: e.target.value as Config["sticky"]["key_by"],
                      })
                    }
                  >
                    <option value="ip_fp">IP + 浏览器指纹</option>
                    <option value="ip_ua">IP + UA</option>
                    <option value="ip">仅 IP</option>
                  </select>
                </Field>
                <Field
                  label="PoW 豁免路径"
                  hint="每行一个路径前缀，命中后跳过挑战直接分流。常用于 /wp-login.php。"
                >
                  <textarea
                    rows={4}
                    value={(form.config.no_challenge_paths ?? []).join("\n")}
                    onChange={(e) =>
                      config(
                        "no_challenge_paths",
                        e.target.value
                          .split("\n")
                          .map((s) => s.trim())
                          .filter(Boolean),
                      )
                    }
                    placeholder={"/wp-login.php\n/wp-admin/"}
                    spellCheck={false}
                  />
                </Field>
                <Field
                  label="投放来源域名"
                  hint="广告点击 Referer 期望域名，每行一个主机名。匹配加分，明显不符扣分。"
                >
                  <textarea
                    rows={5}
                    value={(form.config.expected_domains ?? []).join("\n")}
                    onChange={(e) =>
                      config(
                        "expected_domains",
                        e.target.value
                          .split("\n")
                          .map((s) => s.trim())
                          .filter(Boolean),
                      )
                    }
                    placeholder={"facebook.com\ngoogle.com"}
                    spellCheck={false}
                  />
                </Field>
              </div>
            )}
            {versions.length > 0 && (
              <details className="versions">
                <summary>保存历史 · {versions.length} 个版本</summary>
                {versions.map((v) => (
                  <div key={v.version}>
                    <strong>v{v.version}</strong>
                    <span>{date(v.created_at)}</span>
                    <details>
                      <summary>查看配置</summary>
                      <pre>{JSON.stringify(v.config, null, 2)}</pre>
                    </details>
                  </div>
                ))}
              </details>
            )}
            <Notice>
              本次操作仅保存配置版本，不会发布到网关或变更线上流量。
            </Notice>
          </div>
          <div className="modal-actions">
            <button
              type="button"
              className="button secondary"
              disabled={busy}
              onClick={onClose}
            >
              取消
            </button>
            <button className="button primary" disabled={busy}>
              {busy ? "保存中…" : "保存配置"}
              <Check size={16} />
            </button>
          </div>
        </form>
      </section>
    </div>
  );
}
