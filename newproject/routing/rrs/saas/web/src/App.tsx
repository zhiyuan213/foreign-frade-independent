import { isHosted } from "./runtime";
import { useState, useEffect } from "react";
import {
  Activity,
  Database,
  ChevronRight,
  FileClock,
  LayoutDashboard,
  LogOut,
  ShieldCheck,
  Globe2,
  Users,
} from "lucide-react";
import { api, ApiError } from "./api";
import type { Me } from "./types";
import { Notice, errorText } from "./common";
import { Auth } from "./Auth";
import { Verify } from "./Verify";
import { Overview } from "./Overview";
import { ApplicationPage } from "./ApplicationPage";
import { Sites } from "./Sites";
import { Tenants } from "./Tenants";
import { AuditPage } from "./AuditPage";
import { DataUpdates } from "./DataUpdates";
export default function App() {
  const [me, setMe] = useState<Me | null>(null),
    [loading, setLoading] = useState(true),
    [page, setPage] = useState("overview"),
    [notice, setNotice] = useState("");
  const verify = new URLSearchParams(location.search).get("verify");
  async function refresh() {
    try {
      setMe(await api<Me>("/auth/me"));
      setNotice("");
    } catch (e) {
      if (e instanceof ApiError && e.status === 401) {
        setMe(null);
        setNotice("");
      } else
        setNotice("暂时无法更新账户状态，未保存的内容已保留。" + errorText(e));
    } finally {
      setLoading(false);
    }
  }
  useEffect(() => {
    void refresh();
    const onFocus = () => {
      void refresh();
    };
    window.addEventListener("focus", onFocus);
    return () => window.removeEventListener("focus", onFocus);
  }, []);
  if (loading)
    return (
      <div className="boot">
        <ShieldCheck /> 正在连接管理平台…
      </div>
    );
  if (verify) return <Verify token={verify} />;
  if (!me)
    return (
      <>
        {notice && <Notice error>{notice}</Notice>}
        <Auth onLogin={setMe} />
      </>
    );
  const admin = me.user.role === "admin";
  async function logout() {
    try {
      await api("/auth/logout", "POST");
      setMe(null);
    } catch (e) {
      setNotice(errorText(e));
    }
  }
  const nav = admin
    ? ([
        ["overview", "工作台", LayoutDashboard],
        ["tenants", "开户与租户", Users],
        ["updates", "数据更新", Database],
        ["audit", "审计记录", FileClock],
      ] as const)
    : ([
        ["overview", "工作台", LayoutDashboard],
        ["sites", "我的站点", Globe2],
        ["application", "开户申请", Users],
        ["audit", "操作记录", FileClock],
      ] as const);
  return (
    <div className="app">
      <aside className="sidebar">
        <a className="brand" href="/">
          <span>
            <ShieldCheck size={25} />
          </span>
          RRS<span className="brand-sub">CLOUD</span>
        </a>
        <div className="workspace">
          <span className="workspace-icon">{admin ? "A" : "W"}</span>
          <div>
            <strong>{admin ? "平台管理空间" : "我的工作空间"}</strong>
            <small>{admin ? "Administrator" : "Personal workspace"}</small>
          </div>
        </div>
        <div className="nav-label">控制台</div>
        <nav>
          {nav.map(([id, name, Icon]) => (
            <button
              key={id}
              className={page === id ? "active" : ""}
              onClick={() => {
                setPage(id);
                setNotice("");
              }}
            >
              <Icon size={18} />
              {name}
              {page === id && <ChevronRight size={15} />}
            </button>
          ))}
        </nav>
        <div className="sidebar-bottom">
          <div className="env">
            <span />
            {isHosted ? "托管管理平台" : "本地开发环境"}
            <small>配置保存与流量接入分开验证</small>
          </div>
          <button className="profile" onClick={logout}>
            <span className="avatar">{me.user.email[0].toUpperCase()}</span>
            <span>
              <strong>{me.user.email}</strong>
              <small>退出登录</small>
            </span>
            <LogOut size={16} />
          </button>
        </div>
      </aside>
      <div className="main">
        <header className="topbar">
          <span>
            控制台 <ChevronRight size={13} />{" "}
            {nav.find((n) => n[0] === page)?.[1]}
          </span>
          <div>
            <span className="local-dot" />
            {isHosted ? "Hosted workspace" : "Local workspace"}{" "}
            <span className="top-avatar">{admin ? "A" : "W"}</span>
            <button
              className="icon-button mobile-logout"
              aria-label="退出账户"
              onClick={logout}
            >
              <LogOut size={16} />
            </button>
          </div>
        </header>
        <main className="content">
          <div className="build-note">
            <Activity size={16} />
            <span>
              管理平台开发版 ·
              网关接入尚未启用，保存的站点配置暂不处理业务流量。
            </span>
          </div>
          {notice && <Notice error>{notice}</Notice>}
          {page === "overview" && <Overview me={me} go={setPage} />}
          {page === "sites" && <Sites me={me} refresh={refresh} />}
          {page === "application" && (
            <ApplicationPage me={me} refresh={refresh} />
          )}
          {page === "tenants" && <Tenants />}
          {page === "audit" && <AuditPage />}
          {admin && page === "updates" && <DataUpdates />}
          <footer>
            RRS Cloud <span>站点防护与流量路由管理</span>
            <span>{isHosted ? "托管部署 · v0.1" : "本地验证 · v0.1"}</span>
          </footer>
        </main>
      </div>
    </div>
  );
}
