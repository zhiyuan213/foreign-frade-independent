import { useEffect, useRef, useState } from "react";
import { Database, RefreshCw } from "lucide-react";
import { api } from "./api";
import { Heading, Notice, Empty, date, errorText } from "./common";
import type { L0UpdateRun } from "./types";

const statusNames = { success: "成功", partial: "部分失败", failed: "失败" };
const datasetNames: Record<string, string> = {
  facebook: "Facebook 网络",
  google: "Google 爬虫",
  datacenter: "数据中心",
  vpn: "VPN / 代理",
  blacklist: "恶意 IP 黑名单",
  tor: "Tor 出口",
  tiktok: "TikTok / ByteDance 网段",
  geo: "GeoIP 国家库",
};
const count = (n: number | null) =>
  n === null ? "—" : n.toLocaleString("zh-CN");
export const writtenTotal = (run: L0UpdateRun) =>
  run.datasets.reduce((n, d) => n + d.updated_count, 0);
function Status({ status }: { status: keyof typeof statusNames }) {
  return (
    <span
      className={`badge ${status === "success" ? "green" : status === "failed" ? "red" : ""}`}
    >
      <i />
      {statusNames[status]}
    </span>
  );
}
export function UpdateRun({ run }: { run: L0UpdateRun }) {
  return (
    <article className="update-run">
      <div className="update-run-header">
        <div>
          <strong>{run.source}</strong>
          <small>
            {run.recovered ? "中断恢复于" : "完成于"} {date(run.finished_at)}
          </small>
        </div>
        <Status status={run.status} />
        <span className="muted">
          {run.datasets.filter((d) => d.status === "success").length} /{" "}
          {run.datasets.length} 项成功
        </span>
        <span>
          写入 <strong>{count(writtenTotal(run))}</strong> 条
        </span>
      </div>
      <details>
        <summary>查看数据集与失败原因</summary>
        <div className="update-times muted">
          开始：{date(run.started_at)} · 平台收到：{date(run.received_at)}
        </div>
        <div className="table-scroll">
          <table>
            <thead>
              <tr>
                <th>数据集</th>
                <th>结果</th>
                <th>更新前条数</th>
                <th>更新后条数</th>
                <th>实际写入</th>
                <th>失败原因</th>
              </tr>
            </thead>
            <tbody>
              {run.datasets.map((d) => (
                <tr key={d.name}>
                  <td>{datasetNames[d.name] || d.name}</td>
                  <td>
                    <Status status={d.status} />
                  </td>
                  <td>{count(d.previous_count)}</td>
                  <td>{count(d.current_count)}</td>
                  <td>{count(d.updated_count)}</td>
                  <td className="update-error">{d.error || "—"}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        <small className="muted update-run-id">批次：{run.run_id}</small>
      </details>
    </article>
  );
}
export function DataUpdates() {
  const [items, setItems] = useState<L0UpdateRun[]>([]);
  const [status, setStatus] = useState("");
  const [next, setNext] = useState("");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const request = useRef(0);
  async function load(filter: string, before = "") {
    const id = ++request.current;
    setLoading(true);
    setError("");
    try {
      const query = new URLSearchParams({ limit: "50" });
      if (filter) query.set("status", filter);
      if (before) query.set("before", before);
      const result = await api<{ items: L0UpdateRun[]; next_cursor: string }>(
        `/admin/l0-updates?${query}`,
      );
      if (id !== request.current) return;
      setItems((old) => (before ? [...old, ...result.items] : result.items));
      setNext(result.next_cursor);
    } catch (e) {
      if (id === request.current) setError(errorText(e));
    } finally {
      if (id === request.current) setLoading(false);
    }
  }
  useEffect(() => {
    setItems([]);
    setNext("");
    void load(status);
    return () => {
      request.current++;
    };
  }, [status]);
  return (
    <>
      <Heading
        label="DATA UPDATE HISTORY"
        title="数据更新"
        description="查看网络名单和 GeoIP 数据的更新结果，及时发现失败与数据量变化。"
        action={
          <button
            className="button"
            disabled={loading}
            onClick={() => void load(status)}
          >
            <RefreshCw size={16} />
            刷新记录
          </button>
        }
      />
      <div className="stats">
        <div className="stat">
          <span>
            已加载批次
            <Database size={18} />
          </span>
          <strong>{items.length}</strong>
          <p>按平台接收顺序展示，最新在前</p>
        </div>
        <div className="stat">
          <span>全部成功</span>
          <strong>{items.filter((r) => r.status === "success").length}</strong>
          <p>当前列表中的成功批次</p>
        </div>
        <div className="stat">
          <span>需要关注</span>
          <strong>{items.filter((r) => r.status !== "success").length}</strong>
          <p>包含部分失败与全部失败</p>
        </div>
      </div>
      {error && <Notice error>{error}</Notice>}
      <section className="card">
        <div className="card-title update-toolbar">
          <h2>更新记录</h2>
          <select
            aria-label="更新状态"
            value={status}
            onChange={(e) => setStatus(e.target.value)}
          >
            <option value="">全部状态</option>
            <option value="success">成功</option>
            <option value="partial">部分失败</option>
            <option value="failed">失败</option>
          </select>
        </div>
        <p className="muted">
          实际写入为成功发布的完整名单条数，不是新增 IP
          数；失败时显示保留的数据量，无法读取时显示“—”。网关需重新加载才能使用更新后的数据。
        </p>
        {items.map((run) => (
          <UpdateRun key={run.id} run={run} />
        ))}
        {loading && <p role="status">正在加载更新记录…</p>}
        {!loading && !error && !items.length && (
          <Empty title={status ? "暂无符合条件的更新记录" : "尚未收到更新记录"}>
            {status
              ? "切换状态查看其他更新结果。"
              : "更新器接入平台上报后，每次运行的结果会显示在这里。"}
          </Empty>
        )}
        {next && (
          <button
            className="button"
            disabled={loading}
            onClick={() => void load(status, next)}
          >
            加载更多
          </button>
        )}
      </section>
    </>
  );
}
