import { useState } from "react";
import { Send, RotateCw, Undo2, BadgeCheck } from "lucide-react";
import { api } from "./api";
import { errorText } from "./common";
import type { Site } from "./types";

// SiteDeployControls 提供「启用配置」（选定要下发的版本）、「下发配置」
// （推送该版本到站点专属网关）、「回滚配置」（重新下发上一个旧版本）与
// 「确认生效」（查询网关实际生效版本）四个动作，并展示最近一次回执状态。
export function SiteDeployControls({
  site,
  canAct,
  onChanged,
}: {
  site: Site;
  canAct: boolean;
  onChanged: () => Promise<void>;
}) {
  const [version, setVersion] = useState(
    site.enabled_version && site.enabled_version > 0
      ? site.enabled_version
      : site.version,
  );
  const [busy, setBusy] = useState("");
  const [error, setError] = useState("");

  async function run(action: "enable" | "deploy" | "rollback" | "confirm") {
    setBusy(action);
    setError("");
    try {
      await api(
        action === "enable"
          ? `/sites/${site.id}/enable`
          : action === "rollback"
            ? `/sites/${site.id}/rollback`
            : action === "confirm"
              ? `/sites/${site.id}/confirm`
              : `/sites/${site.id}/deploy`,
        "POST",
        action === "enable"
          ? { version }
          : action === "rollback"
            ? { version: enabledVersion - 1 }
            : undefined,
      );
      await onChanged();
    } catch (e) {
      setError(errorText(e));
    } finally {
      setBusy("");
    }
  }

  const hasGatewayToken = Boolean(site.gateway_token?.trim());
  const dep = site.latest_deployment;
  const enabledVersion =
    site.enabled_version && site.enabled_version > 0 ? site.enabled_version : 0;
  const rollbackTarget = enabledVersion - 1;
  const statusText = !enabledVersion
    ? "未启用配置"
    : !dep
      ? `已启用 v${enabledVersion} · 未下发`
      : dep.status === "confirmed"
        ? `已生效 v${dep.version}`
        : dep.status === "delivered"
          ? `已下发 v${dep.version} · 未确认生效`
          : `下发失败 v${dep.version}`;

  return (
    <div className="deploy-controls">
      <div className="deploy-enable">
        <select
          value={version}
          disabled={!canAct || busy !== ""}
          aria-label={`${site.name}启用版本`}
          onChange={(e) => setVersion(Number(e.target.value))}
        >
          {Array.from({ length: site.version }, (_, i) => i + 1).map((v) => (
            <option key={v} value={v}>
              v{v}
              {v === enabledVersion ? " ✓" : ""}
            </option>
          ))}
        </select>
        <button
          type="button"
          className="text-button"
          disabled={!canAct || busy !== "" || version === enabledVersion}
          onClick={() => void run("enable")}
        >
          {busy === "enable" ? (
            <RotateCw size={14} className="spin" />
          ) : (
            "启用配置"
          )}
        </button>
      </div>
      <div className="deploy-action">
        <button
          type="button"
          className="button secondary small"
          disabled={
            !canAct ||
            busy !== "" ||
            !enabledVersion ||
            !site.gateway_url ||
            !hasGatewayToken
          }
          onClick={() => void run("deploy")}
        >
          {busy === "deploy" ? (
            <RotateCw size={14} className="spin" />
          ) : (
            <Send size={14} />
          )}
          {busy === "deploy" ? "下发中…" : "下发配置"}
        </button>
        <button
          type="button"
          className="button secondary small"
          disabled={
            !canAct ||
            busy !== "" ||
            rollbackTarget < 1 ||
            !site.gateway_url ||
            !hasGatewayToken
          }
          title={
            rollbackTarget < 1
              ? "没有可回滚的旧版本"
              : `把配置回滚到上一个已启用版本 v${rollbackTarget} 并重新下发`
          }
          onClick={() => void run("rollback")}
        >
          {busy === "rollback" ? (
            <RotateCw size={14} className="spin" />
          ) : (
            <Undo2 size={14} />
          )}
          {busy === "rollback"
            ? "回滚中…"
            : `回滚${rollbackTarget < 1 ? "" : ` v${rollbackTarget}`}`}
        </button>
        <button
          type="button"
          className="button secondary small"
          disabled={
            !canAct ||
            busy !== "" ||
            !enabledVersion ||
            !site.gateway_url ||
            !hasGatewayToken
          }
          title="查询网关实际生效版本并与已启用版本比对"
          onClick={() => void run("confirm")}
        >
          {busy === "confirm" ? (
            <RotateCw size={14} className="spin" />
          ) : (
            <BadgeCheck size={14} />
          )}
          {busy === "confirm" ? "确认中…" : "确认生效"}
        </button>
      </div>
      <small
        className={`table-note ${dep?.status === "failed" ? "error" : ""}`}
      >
        {statusText}
      </small>
      {!site.gateway_url && (
        <small className="table-note">未配置网关地址，无法下发</small>
      )}
      {!hasGatewayToken && (
        <small className="table-note">
          未配置网关令牌，无法下发、回滚或确认；仍可保存站点和启用版本
        </small>
      )}
      {error && <small className="table-note error">{error}</small>}
    </div>
  );
}
