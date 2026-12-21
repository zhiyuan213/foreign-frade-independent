import {
  isHosted,
  registrationEnabled,
  fixedCodeRegistration,
} from "./runtime";
import { useState, type FormEvent } from "react";
import { ArrowRight, ShieldCheck, Globe2, Activity } from "lucide-react";
import { api } from "./api";
import { Field, Notice, errorText } from "./common";
import type { Me } from "./types";
export function Auth({ onLogin }: { onLogin: (m: Me) => void }) {
  const [mode, setMode] = useState("login"),
    [email, setEmail] = useState(""),
    [password, setPassword] = useState(""),
    [verificationCode, setVerificationCode] = useState(""),
    [busy, setBusy] = useState(false),
    [error, setError] = useState(""),
    [sent, setSent] = useState(false);
  async function submit(e: FormEvent) {
    e.preventDefault();
    setBusy(true);
    setError("");
    try {
      if (mode === "login")
        onLogin(await api<Me>("/auth/login", "POST", { email, password }));
      else {
        await api("/auth/register", "POST", {
          email,
          password,
          ...(fixedCodeRegistration
            ? { verification_code: verificationCode }
            : {}),
        });
        setSent(true);
        setPassword("");
        if (fixedCodeRegistration) {
          setMode("login");
          setVerificationCode("");
        }
      }
    } catch (e) {
      setError(errorText(e));
    } finally {
      setBusy(false);
    }
  }
  return (
    <div className="auth-layout">
      <section className="auth-story">
        <div className="brand">
          <ShieldCheck /> RRS CLOUD
        </div>
        <span className="eyebrow">YOUR TRAFFIC. YOUR RULES.</span>
        <h1>
          让每个站点，
          <br />
          有清晰的流量规则。
        </h1>
        <p>
          集中管理站点、上游与防护配置。
          <br />
          从一次申请开始，建立你的工作空间。
        </p>
        <div className="flow-art">
          <div>
            <Globe2 />
            <span>你的站点</span>
          </div>
          <span className="flow-line" />
          <div className="flow-center">
            <ShieldCheck />
            <span>RRS 网关</span>
          </div>
          <span className="flow-line" />
          <div>
            <Activity />
            <span>双上游</span>
          </div>
        </div>
        <small>
          {isHosted
            ? "管理平台 · 网关功能正在分阶段建设"
            : "本地管理平台预览 · 网关功能正在分阶段建设"}
        </small>
      </section>
      <section className="auth-panel">
        <div className="auth-form">
          <span className="eyebrow">WELCOME TO RRS</span>
          <h2>{mode === "login" ? "登录工作空间" : "创建你的账户"}</h2>
          <p className="muted">
            {mode === "login"
              ? "继续管理你的站点和防护配置。"
              : fixedCodeRegistration
                ? "填写注册验证码，注册后提交开户申请。"
                : "验证邮箱后，提交开户申请即可开始。"}
          </p>
          {sent && fixedCodeRegistration && (
            <Notice>注册成功，请登录后提交开户申请。</Notice>
          )}
          {sent && !fixedCodeRegistration && (
            <Notice>
              验证邮件已发送。请在
              {isHosted ? (
                "你的邮箱中"
              ) : (
                <a
                  href="http://127.0.0.1:18025"
                  target="_blank"
                  rel="noreferrer"
                >
                  本地邮件箱
                </a>
              )}
              打开验证链接，然后登录。
            </Notice>
          )}
          {error && <Notice error>{error}</Notice>}
          <form onSubmit={submit}>
            <Field label="邮箱地址">
              <input
                type="email"
                autoComplete="email"
                value={email}
                onChange={(e) => setEmail(e.target.value)}
                required
                placeholder="you@company.com"
              />
            </Field>
            <Field
              label="密码"
              hint={mode === "register" ? "使用至少 12 个字符。" : undefined}
            >
              <input
                type="password"
                autoComplete={
                  mode === "login" ? "current-password" : "new-password"
                }
                minLength={mode === "register" ? 12 : 1}
                maxLength={72}
                value={password}
                onChange={(e) => setPassword(e.target.value)}
                required
                placeholder="输入账户密码"
              />
            </Field>
            {mode === "register" && fixedCodeRegistration && (
              <Field label="验证码" hint="请输入管理员提供的注册验证码。">
                <input
                  value={verificationCode}
                  onChange={(e) => setVerificationCode(e.target.value)}
                  inputMode="numeric"
                  autoComplete="one-time-code"
                  pattern="[0-9]{6}"
                  maxLength={6}
                  required
                  placeholder="输入 6 位验证码"
                />
              </Field>
            )}
            <button className="button primary full" disabled={busy}>
              {busy ? "处理中…" : mode === "login" ? "登录" : "创建账户"}
              <ArrowRight size={17} />
            </button>
          </form>
          {registrationEnabled ? (
            <p className="auth-switch">
              {mode === "login" ? "还没有账户？" : "已有账户？"}{" "}
              <button
                onClick={() => {
                  setMode(mode === "login" ? "register" : "login");
                  setError("");
                  setSent(false);
                }}
              >
                {mode === "login" ? "注册账户" : "返回登录"}
              </button>
            </p>
          ) : (
            <Notice>
              注册暂未开放：平台尚未配置验证邮件服务，请联系管理员。
            </Notice>
          )}
          <div className="auth-local">
            <span className="local-dot" />
            {isHosted
              ? "RRS Cloud 管理平台"
              : "本地验证环境 · 不会发送真实邮件"}
          </div>
        </div>
      </section>
    </div>
  );
}
