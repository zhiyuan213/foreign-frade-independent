import { useState, useEffect, type FormEvent } from "react";
import { RefreshCw, X } from "lucide-react";
import { api } from "./api";
import {
  Heading,
  Notice,
  Empty,
  Badge,
  Field,
  date,
  errorText,
} from "./common";
import type { AdminTenant } from "./types";
import { expiryInput, expiryPayload } from "./approval";
export function Tenants() {
  const [items, setItems] = useState<AdminTenant[]>([]),
    [error, setError] = useState(""),
    [loading, setLoading] = useState(true),
    [selected, setSelected] = useState<AdminTenant | null>(null),
    [busy, setBusy] = useState(false),
    [siteLimit, setSiteLimit] = useState(3),
    [requestLimit, setRequestLimit] = useState(100000),
    [expiry, setExpiry] = useState(expiryInput(null)),
    [reason, setReason] = useState(""),
    [suspending, setSuspending] = useState(false);
  async function load() {
    try {
      setItems((await api<{ items: AdminTenant[] }>("/admin/tenants")).items);
    } catch (e) {
      setError(errorText(e));
    } finally {
      setLoading(false);
    }
  }
  useEffect(() => {
    void load();
  }, []);
  function select(t: AdminTenant, suspend = false) {
    setSelected(t);
    setSiteLimit(t.site_limit || 3);
    setRequestLimit(t.request_limit || 100000);
    setExpiry(expiryInput(t.expires_at));
    setReason("");
    setSuspending(suspend);
    setError("");
  }
  async function submit(e: FormEvent) {
    e.preventDefault();
    if (!selected) return;
    setBusy(true);
    try {
      await api(
        `/admin/tenants/${selected.id}/${suspending ? "suspend" : "approve"}`,
        "POST",
        suspending
          ? { reason }
          : {
              site_limit: siteLimit,
              request_limit: requestLimit,
              expires_at: expiryPayload(expiry, selected.expires_at),
              reason,
            },
      );
      setSelected(null);
      await load();
    } catch (e) {
      setError(errorText(e));
    } finally {
      setBusy(false);
    }
  }
  return (
    <>
      <Heading
        label="TENANT MANAGEMENT"
        title="开户与租户"
        description="审核申请，设置服务权益，每次调整都有记录。"
      />
      {error && !selected && <Notice error>{error}</Notice>}
      <section className="card">
        <div className="card-title">
          <h2>
            全部租户 <span className="count">{items.length}</span>
          </h2>
          <button className="icon-button" aria-label="刷新租户" onClick={load}>
            <RefreshCw size={17} />
          </button>
        </div>
        {loading ? (
          <p>加载中…</p>
        ) : !items.length ? (
          <Empty title="暂无开户申请">
            用户注册并提交申请后，会出现在这里。
          </Empty>
        ) : (
          <div className="table-scroll">
            <table>
              <thead>
                <tr>
                  <th>账户</th>
                  <th>状态</th>
                  <th>站点额度</th>
                  <th>有效期</th>
                  <th>管理</th>
                </tr>
              </thead>
              <tbody>
                {items.map((t) => (
                  <tr key={t.id}>
                    <td>
                      <strong>{t.email}</strong>
                      <small className="table-note">
                        {t.application?.domains.join(" · ") || "尚未提交申请"}
                      </small>
                    </td>
                    <td>
                      <Badge value={t.status} />
                    </td>
                    <td>{t.site_limit}</td>
                    <td>{date(t.expires_at)}</td>
                    <td>
                      <div className="row-actions">
                        <button
                          className="text-button"
                          disabled={
                            !["applied", "approved", "suspended"].includes(
                              t.status,
                            ) || !t.application
                          }
                          onClick={() => select(t)}
                        >
                          {t.status === "approved"
                            ? "调整权益"
                            : t.status === "suspended"
                              ? "恢复服务"
                              : "审核"}
                        </button>
                        {t.status !== "suspended" && (
                          <button
                            className="text-button danger"
                            onClick={() => select(t, true)}
                          >
                            停用
                          </button>
                        )}
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>
      {selected && (
        <div className="modal-backdrop">
          <section
            className="modal compact"
            role="dialog"
            aria-modal="true"
            aria-labelledby="tenant-title"
          >
            <div className="modal-heading">
              <h2 id="tenant-title">
                {suspending ? "停用租户" : "审核与服务权益"}
              </h2>
              <button
                className="icon-button"
                aria-label="关闭审核"
                disabled={busy}
                onClick={() => setSelected(null)}
              >
                <X />
              </button>
            </div>
            <form onSubmit={submit}>
              <div className="modal-body">
                <strong>{selected.email}</strong>
                <p className="muted">
                  {selected.application?.purpose || "未提交用途"}
                </p>
                {error && <Notice error>{error}</Notice>}
                {suspending ? (
                  <Notice error>
                    停用会阻止此账户继续修改站点配置。此开发版本尚未接入业务网关。
                  </Notice>
                ) : (
                  <>
                    <div className="two-col">
                      <Field label="站点数量上限">
                        <input
                          type="number"
                          required
                          min={1}
                          max={1000}
                          value={siteLimit}
                          onChange={(e) => setSiteLimit(Number(e.target.value))}
                        />
                      </Field>
                      <Field label="月请求额度">
                        <input
                          type="number"
                          required
                          min={1}
                          value={requestLimit}
                          onChange={(e) =>
                            setRequestLimit(Number(e.target.value))
                          }
                        />
                      </Field>
                    </div>
                    <Field label="有效期至（北京时间）">
                      <input
                        type="datetime-local"
                        step="1"
                        required
                        value={expiry}
                        onChange={(e) => setExpiry(e.target.value)}
                      />
                    </Field>
                  </>
                )}
                <Field label="操作原因">
                  <textarea
                    required
                    minLength={2}
                    maxLength={1000}
                    rows={3}
                    value={reason}
                    onChange={(e) => setReason(e.target.value)}
                    placeholder="填写审批或调整依据，用于审计记录"
                  />
                </Field>
              </div>
              <div className="modal-actions">
                <button
                  type="button"
                  className="button secondary"
                  disabled={busy}
                  onClick={() => setSelected(null)}
                >
                  取消
                </button>
                <button
                  className={`button ${suspending ? "danger-bg" : "primary"}`}
                  disabled={busy}
                >
                  {busy
                    ? "处理中…"
                    : suspending
                      ? "确认停用"
                      : "确认开通 / 更新"}
                </button>
              </div>
            </form>
          </section>
        </div>
      )}
    </>
  );
}
