import { useState, useEffect } from "react";
import { Plus, RefreshCw, Globe2, ArrowRight } from "lucide-react";
import { api } from "./api";
import { Heading, Notice, Empty, date, errorText } from "./common";
import type { Me, Site } from "./types";
import { SiteDeployControls } from "./SiteDeployControls";
import { SiteEditor } from "./SiteEditor";
export function Sites({
  me,
  refresh,
}: {
  me: Me;
  refresh: () => Promise<void>;
}) {
  const [sites, setSites] = useState<Site[]>([]),
    [loading, setLoading] = useState(true),
    [error, setError] = useState(""),
    [editing, setEditing] = useState<Site | null | undefined>(undefined);
  async function load() {
    setLoading(true);
    setError("");
    try {
      await refresh();
      setSites((await api<{ items: Site[] }>("/sites")).items);
    } catch (e) {
      setError(errorText(e));
    } finally {
      setLoading(false);
    }
  }
  useEffect(() => {
    void load();
  }, []);
  const enabled =
    me.tenant?.status === "approved" &&
    !!me.tenant.expires_at &&
    new Date(me.tenant.expires_at).getTime() > Date.now();
  return (
    <>
      <Heading
        label="YOUR SITES"
        title="我的站点"
        description="一处管理域名、双上游和防护规则。"
        action={
          <button
            className="button primary"
            disabled={!enabled}
            onClick={() => setEditing(null)}
          >
            <Plus size={17} />
            添加站点
          </button>
        }
      />
      {!enabled && (
        <Notice>
          账户尚未开通、已停用或已到期，暂不能修改站点配置。请在开户申请页查看状态。
        </Notice>
      )}
      <Notice>
        先「启用配置」选定要下发的版本，再「下发配置」推送到站点专属网关。
        启用与下发均会记录审计与下发回执。
      </Notice>
      {error && <Notice error>{error}</Notice>}
      <section className="card">
        <div className="card-title">
          <h2>
            全部站点 <span className="count">{sites.length}</span>
          </h2>
          <button
            className="icon-button"
            aria-label="刷新站点"
            disabled={loading}
            onClick={load}
          >
            <RefreshCw size={17} />
          </button>
        </div>
        {loading ? (
          <p className="muted">正在加载站点…</p>
        ) : !sites.length ? (
          <Empty title="还没有站点">
            开户后添加第一个域名，配置你的流量规则。
          </Empty>
        ) : (
          <div className="table-scroll">
            <table>
              <thead>
                <tr>
                  <th>站点 / 域名</th>
                  <th>启用配置 / 下发配置</th>
                  <th>防护策略</th>
                  <th>最近修改</th>
                  <th />
                </tr>
              </thead>
              <tbody>
                {sites.map((s) => (
                  <tr key={s.id}>
                    <td>
                      <div className="site-name">
                        <span>
                          <Globe2 size={18} />
                        </span>
                        <div>
                          <strong>{s.name}</strong>
                          <small>{s.domain}</small>
                        </div>
                      </div>
                    </td>
                    <td>
                      <SiteDeployControls
                        site={s}
                        canAct={enabled && !loading}
                        onChanged={load}
                      />
                    </td>
                    <td>
                      {
                        {
                          relaxed: "宽松",
                          standard: "标准",
                          strict: "严格",
                          custom: "自定义",
                        }[s.preset]
                      }
                    </td>
                    <td>{date(s.updated_at)}</td>
                    <td>
                      <button
                        className="text-button"
                        onClick={() => setEditing(s)}
                      >
                        配置 <ArrowRight size={14} />
                      </button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>
      {editing !== undefined && (
        <SiteEditor
          site={editing}
          onClose={() => setEditing(undefined)}
          saved={() => {
            setEditing(undefined);
            void load();
          }}
        />
      )}
    </>
  );
}
