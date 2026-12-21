import { useState, useEffect } from "react";
import { FileClock } from "lucide-react";
import { api } from "./api";
import { Heading, Notice, Empty, date, errorText } from "./common";
import type { Audit } from "./types";
export function AuditPage() {
  const [items, setItems] = useState<Audit[]>([]),
    [error, setError] = useState(""),
    [loading, setLoading] = useState(true);
  useEffect(() => {
    api<{ items: Audit[] }>("/audit")
      .then((r) => setItems(r.items))
      .catch((e) => setError(errorText(e)))
      .finally(() => setLoading(false));
  }, []);
  return (
    <>
      <Heading
        label="ACTIVITY LOG"
        title="操作记录"
        description="追踪开户审批和配置变更，了解每次操作的来龙去脉。"
      />
      {error && <Notice error>{error}</Notice>}
      <section className="card">
        <div className="card-title">
          <h2>最近操作</h2>
          <span className="muted">最多显示 200 条</span>
        </div>
        {loading ? (
          <p>加载中…</p>
        ) : !items.length ? (
          <Empty title="暂无操作记录">
            提交申请或保存站点后，相关操作会记录在这里。
          </Empty>
        ) : (
          <div className="table-scroll">
            <table>
              <thead>
                <tr>
                  <th>操作</th>
                  <th>时间</th>
                  <th>详情</th>
                </tr>
              </thead>
              <tbody>
                {items.map((a) => (
                  <tr key={a.id}>
                    <td>
                      <span className="audit-action">
                        <FileClock size={17} />
                        {a.action}
                      </span>
                    </td>
                    <td>{date(a.created_at)}</td>
                    <td>
                      <details>
                        <summary>查看详情</summary>
                        <pre>{JSON.stringify(a.details, null, 2)}</pre>
                      </details>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>
    </>
  );
}
