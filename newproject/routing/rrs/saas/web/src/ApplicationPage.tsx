import {
  isHosted,
  registrationEnabled,
  fixedCodeRegistration,
} from "./runtime";
import { useState, useEffect, type FormEvent } from "react";
import { ArrowRight } from "lucide-react";
import { api } from "./api";
import { Heading, Badge, Notice, Field, date, errorText } from "./common";
import type { Me, Application } from "./types";
export function ApplicationPage({
  me,
  refresh,
}: {
  me: Me;
  refresh: () => Promise<void>;
}) {
  const [app, setApp] = useState<Application | null>(null),
    [purpose, setPurpose] = useState(""),
    [domains, setDomains] = useState(""),
    [error, setError] = useState(""),
    [busy, setBusy] = useState(false),
    [mailMessage, setMailMessage] = useState("");
  useEffect(() => {
    api<{ application: Application | null }>("/application")
      .then((r) => {
        setApp(r.application);
        if (r.application) {
          setPurpose(r.application.purpose);
          setDomains(r.application.domains.join("\n"));
        }
      })
      .catch((e) => setError(errorText(e)));
  }, []);
  async function submit(e: FormEvent) {
    e.preventDefault();
    setBusy(true);
    setError("");
    try {
      await api("/application", "POST", {
        purpose,
        domains: domains
          .split(/[\n,]/)
          .map((s) => s.trim())
          .filter(Boolean),
      });
      await refresh();
      const saved = await api<{ application: Application }>("/application");
      setApp(saved.application);
      setDomains(saved.application.domains.join("\n"));
    } catch (e) {
      setError(errorText(e));
    } finally {
      setBusy(false);
    }
  }
  async function resend() {
    setBusy(true);
    setError("");
    setMailMessage("");
    try {
      await api("/auth/resend-verification", "POST", {});
      setMailMessage(
        isHosted
          ? "新的验证邮件已发送，请检查你的邮箱。"
          : "新的验证邮件已发送，请打开本地邮件箱。",
      );
    } catch (e) {
      setError(errorText(e));
    } finally {
      setBusy(false);
    }
  }
  const registrationVerified =
    me.user.email_verified || me.user.registration_code_verified;
  const locked = ["approved", "suspended"].includes(me.tenant?.status || "");
  return (
    <>
      <Heading
        label="ACCOUNT APPLICATION"
        title="开户申请"
        description="告诉我们你的使用计划，管理员审核后开通站点额度。"
      />
      <div className="card form-card">
        <Badge value={me.tenant?.status || "pending"} />
        {app && <p className="muted">申请提交于 {date(app.submitted_at)}</p>}
        {!registrationVerified && fixedCodeRegistration && (
          <Notice>账户尚未完成注册验证，请联系管理员。</Notice>
        )}
        {!registrationVerified && !fixedCodeRegistration && (
          <Notice>
            请先在
            {isHosted ? (
              "你的邮箱中"
            ) : (
              <a href="http://127.0.0.1:18025" target="_blank" rel="noreferrer">
                本地邮件箱
              </a>
            )}
            完成邮箱验证，再提交申请。
            <button
              className="text-button"
              disabled={busy || !registrationEnabled}
              onClick={resend}
            >
              重新发送验证邮件
            </button>
          </Notice>
        )}
        {mailMessage && <Notice>{mailMessage}</Notice>}
        {error && <Notice error>{error}</Notice>}
        <form onSubmit={submit}>
          <Field label="使用用途">
            <textarea
              required
              minLength={10}
              maxLength={2000}
              rows={5}
              value={purpose}
              disabled={locked}
              onChange={(e) => setPurpose(e.target.value)}
              placeholder="例如：为自有电商站点配置自动化流量防护和双上游路由…"
            />
          </Field>
          <Field
            label="计划接入的域名"
            hint="每行填写一个域名或完整 HTTP/HTTPS 网址，保存时会自动提取域名。"
          >
            <textarea
              required
              rows={3}
              value={domains}
              disabled={locked}
              onChange={(e) => setDomains(e.target.value)}
              placeholder={"shop.example.com\nwww.example.com"}
            />
          </Field>
          <button
            disabled={busy || locked || !registrationVerified}
            className="button primary"
          >
            {busy ? "提交中…" : app ? "更新申请" : "提交申请"}
            <ArrowRight size={16} />
          </button>
        </form>
      </div>
    </>
  );
}
