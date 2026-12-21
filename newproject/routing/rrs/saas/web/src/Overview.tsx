import { isHosted, fixedCodeRegistration } from "./runtime";
import { useState, useEffect } from "react";
import {
  Globe2,
  Users,
  Plus,
  ShieldCheck,
  Activity,
  Check,
  ArrowUpRight,
  ArrowRight,
  Clock3,
} from "lucide-react";
import { api } from "./api";
import { Heading, Notice, date, statusNames, errorText } from "./common";
import type { Me } from "./types";
export function Overview({ me, go }: { me: Me; go: (s: string) => void }) {
  const [count, setCount] = useState<number | null>(null),
    [err, setErr] = useState("");
  const admin = me.user.role === "admin";
  useEffect(() => {
    api<{ items: unknown[] }>(admin ? "/admin/tenants" : "/sites")
      .then((r) => setCount(r.items.length))
      .catch((e) => setErr(errorText(e)));
  }, [admin]);
  return (
    <>
      <Heading
        label="WORKSPACE OVERVIEW"
        title="一切，从这里开始。"
        description={
          admin
            ? "审核开户申请，管理租户权益与操作记录。"
            : "管理站点配置，清楚了解每一步接入状态。"
        }
        action={
          <button
            className="button primary"
            onClick={() => go(admin ? "tenants" : "sites")}
          >
            {admin ? <Users size={17} /> : <Plus size={17} />}{" "}
            {admin ? "查看开户申请" : "管理站点"}
          </button>
        }
      />
      {err && <Notice error>{err}</Notice>}
      <div className="stats">
        <div className="stat">
          <span>
            {admin ? "租户数量" : "我的站点"}
            <Globe2 size={18} />
          </span>
          <strong>
            {count ?? "—"}
            {!admin && <small> / {me.tenant?.site_limit ?? 0}</small>}
          </strong>
          <p>{admin ? "已注册的平台租户" : "已创建站点 / 开通额度"}</p>
        </div>
        <div className="stat">
          <span>
            {admin ? "管理权限" : "开户状态"}
            <ShieldCheck size={18} />
          </span>
          <strong className="stat-text">
            {admin ? "平台管理员" : statusNames[me.tenant?.status || "pending"]}
          </strong>
          <p>{admin ? "审核操作会保留审计记录" : "由平台管理员人工审核"}</p>
        </div>
        <div className="stat">
          <span>
            月请求额度
            <Activity size={18} />
          </span>
          <strong>
            {admin ? "—" : (me.tenant?.request_limit ?? 0).toLocaleString()}
          </strong>
          <p>当前仅保存权益，尚未开始流量计量</p>
        </div>
      </div>
      <div className="overview-grid">
        <section className="card">
          <div className="card-title">
            <h2>{admin ? "管理工作流" : "接入你的第一个站点"}</h2>
            <span className="pill">快速开始</span>
          </div>
          <p className="muted">配置准备完成后，再进入网关接入阶段。</p>
          {(admin
            ? [
                ["查看开户申请", "核对用户用途和计划接入域名", "tenants"],
                ["开通服务权益", "设置有效期、站点数和请求额度", "tenants"],
                ["追踪配置变更", "通过审计记录了解操作时间和内容", "audit"],
              ]
            : [
                [
                  fixedCodeRegistration ? "完成注册验证" : "完成邮箱验证",
                  fixedCodeRegistration
                    ? "使用注册验证码完成注册"
                    : isHosted
                      ? "在邮箱中确认账户邮箱"
                      : "在本地邮件箱中确认账户邮箱",
                  "application",
                ],
                [
                  "提交开户申请",
                  "填写用途和域名，等待管理员审核",
                  "application",
                ],
                [
                  "创建并配置站点",
                  "设置双上游及防护规则，保存配置版本",
                  "sites",
                ],
              ]
          ).map(([t, d, p], i) => (
            <button className="step" key={t} onClick={() => go(p)}>
              <span className="step-number">
                {i === 0 &&
                !admin &&
                (me.user.email_verified ||
                  me.user.registration_code_verified) ? (
                  <Check size={16} />
                ) : (
                  String(i + 1).padStart(2, "0")
                )}
              </span>
              <span>
                <strong>{t}</strong>
                <small>{d}</small>
              </span>
              <ArrowUpRight size={18} />
            </button>
          ))}
        </section>
        <section className="card dark-card">
          <ShieldCheck size={30} />
          <span className="eyebrow">CLEAR CONFIGURATION</span>
          <h2>
            规则有版本，
            <br />
            修改有记录。
          </h2>
          <p>
            每次保存站点配置都会生成新版本。你可以查看历史上游和参数，理解发生了什么变化。
          </p>
          <button className="button light" onClick={() => go("audit")}>
            查看操作记录 <ArrowRight size={16} />
          </button>
        </section>
      </div>
      <div className="card entitlement">
        <Clock3 size={20} />
        <div>
          <strong>{admin ? "平台部署状态" : "账户有效期"}</strong>
          <p>
            {admin
              ? isHosted
                ? fixedCodeRegistration
                  ? "注册已开放，当前使用临时验证码；邮箱验证服务待接入。"
                  : "独立数据库；验证邮件服务尚未配置，注册暂未开放。"
                : "当前使用独立 PostgreSQL 和开发邮件箱。"
              : date(me.tenant?.expires_at)}
          </p>
        </div>
        <span className="muted">业务流量接入尚未启用</span>
      </div>
    </>
  );
}
