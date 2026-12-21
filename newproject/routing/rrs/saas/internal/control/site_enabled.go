package control

import (
	"encoding/json"
	"net/http"
	"time"

	"github.com/jackc/pgx/v5"
)

// setSiteEnabled changes desired configuration state only; deployment remains draft.
func (a *App) setSiteEnabled(w http.ResponseWriter, r *http.Request, u identity, id string) {
	var input struct {
		Enabled *bool `json:"enabled"`
		Version int   `json:"version"`
	}
	if !decode(w, r, &input) {
		return
	}
	if input.Enabled == nil || input.Version < 1 {
		fail(w, 400, "请提供启用状态和有效配置版本")
		return
	}
	ctx := r.Context()
	tx, err := a.db.Begin(ctx)
	if err != nil {
		dbError(w, err)
		return
	}
	defer tx.Rollback(ctx)
	// Same lock order as config editing and tenant approval prevents lost updates.
	var status string
	var expires *time.Time
	err = tx.QueryRow(ctx, "SELECT status,expires_at FROM tenants WHERE id=$1 FOR UPDATE", u.TenantID).Scan(&status, &expires)
	if err != nil {
		dbError(w, err)
		return
	}
	site, err := scanSite(tx.QueryRow(ctx, "SELECT "+siteColumns+" FROM sites WHERE id=$1 AND tenant_id=$2", id, u.TenantID))
	if err == pgx.ErrNoRows {
		fail(w, 404, "站点不存在")
		return
	}
	if err != nil {
		dbError(w, err)
		return
	}
	if status != "approved" || expires == nil || !expires.After(time.Now()) {
		fail(w, 403, "账户未批准、已停用或已到期")
		return
	}
	if site.Version != input.Version {
		fail(w, 409, "配置已更新，请刷新后重试")
		return
	}
	if site.Enabled == *input.Enabled {
		write(w, 200, site)
		return
	}
	previous := site.Enabled
	site.Enabled = *input.Enabled
	site.Version++
	raw, err := json.Marshal(site.SiteInput)
	if err == nil {
		_, err = tx.Exec(ctx, "UPDATE sites SET data=$3,version=$4,updated_at=now() WHERE id=$1 AND tenant_id=$2", id, u.TenantID, raw, site.Version)
	}
	if err == nil {
		_, err = tx.Exec(ctx, "INSERT INTO config_versions(site_id,version,config) VALUES($1,$2,$3)", id, site.Version, raw)
	}
	action := "site.disable"
	if site.Enabled {
		action = "site.enable"
	}
	if err == nil {
		err = auditTx(ctx, tx, u, u.TenantID, action, map[string]any{"site_id": id, "version": site.Version, "before": previous, "enabled": site.Enabled})
	}
	if err != nil {
		dbError(w, err)
		return
	}
	site, err = scanSite(tx.QueryRow(ctx, "SELECT "+siteColumns+" FROM sites WHERE id=$1 AND tenant_id=$2", id, u.TenantID))
	if err == nil {
		err = tx.Commit(ctx)
	}
	if err != nil {
		dbError(w, err)
		return
	}
	write(w, 200, site)
}
