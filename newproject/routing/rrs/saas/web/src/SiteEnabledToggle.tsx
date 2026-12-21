export function SiteEnabledToggle({
  name,
  enabled,
  busy,
  disabled,
  onToggle,
}: {
  name: string;
  enabled: boolean;
  busy: boolean;
  disabled: boolean;
  onToggle: () => void;
}) {
  return (
    <div className="site-enabled">
      <button
        type="button"
        className="site-toggle"
        role="switch"
        aria-checked={enabled}
        aria-label={`${name}配置启用`}
        aria-busy={busy}
        disabled={disabled || busy}
        onClick={onToggle}
      >
        <span className="site-toggle-track" aria-hidden="true">
          <span />
        </span>
        <span>{busy ? "保存中…" : enabled ? "已启用" : "已停用"}</span>
      </button>
      <small className="table-note">尚未下发</small>
    </div>
  );
}
