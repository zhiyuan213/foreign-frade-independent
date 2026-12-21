package control

import (
	"bytes"
	"context"
	"encoding/json"
	"io"
	"net/http"
	"strings"
	"time"

	"github.com/jackc/pgx/v5"
)

// enableSite 把某个已保存的配置版本标记为待下发版本（启用=选定要下发的版本）。
// 这只改变选择，不产生新的配置版本，也不递增站点版本号。
func (a *App) enableSite(w http.ResponseWriter, r *http.Request, u identity, id string) {
	var input struct {
		Version int `json:"version"`
	}
	if !decode(w, r, &input) {
		return
	}
	if input.Version < 1 {
		fail(w, 400, "请提供要启用的配置版本")
		return
	}
	ctx := r.Context()
	tx, err := a.db.Begin(ctx)
	if err != nil {
		dbError(w, err)
		return
	}
	defer tx.Rollback(ctx)
	// 与配置编辑相同的加锁顺序，避免丢更新。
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
	if input.Version > site.Version {
		fail(w, 400, "要启用的版本不存在")
		return
	}
	var exists bool
	err = tx.QueryRow(ctx, "SELECT EXISTS(SELECT 1 FROM config_versions WHERE site_id=$1 AND version=$2)", id, input.Version).Scan(&exists)
	if err != nil {
		dbError(w, err)
		return
	}
	if !exists {
		fail(w, 400, "要启用的版本不存在")
		return
	}
	site.Enabled = true
	site.EnabledVersion = input.Version
	raw, err := json.Marshal(site.SiteInput)
	if err == nil {
		_, err = tx.Exec(ctx, "UPDATE sites SET data=$3,updated_at=now() WHERE id=$1 AND tenant_id=$2", id, u.TenantID, raw)
	}
	if err == nil {
		err = auditTx(ctx, tx, u, u.TenantID, "site.enable", map[string]any{"site_id": id, "version": input.Version, "domain": site.Domain})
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

// deploySite 把已启用的配置版本下发给该站点专属网关实例的管理接口，
// 记录回执（delivered/failed）与审计。
func (a *App) deploySite(w http.ResponseWriter, r *http.Request, u identity, id string) {
	ctx := r.Context()
	site, err := scanSite(a.db.QueryRow(ctx, "SELECT "+siteColumns+" FROM sites WHERE id=$1 AND tenant_id=$2", id, u.TenantID))
	if err == pgx.ErrNoRows {
		fail(w, 404, "站点不存在")
		return
	}
	if err != nil {
		dbError(w, err)
		return
	}
	var status string
	var expires *time.Time
	if err = a.db.QueryRow(ctx, "SELECT status,expires_at FROM tenants WHERE id=$1", u.TenantID).Scan(&status, &expires); err != nil {
		dbError(w, err)
		return
	}
	if status != "approved" || expires == nil || !expires.After(time.Now()) {
		fail(w, 403, "账户未批准、已停用或已到期")
		return
	}
	if !site.Enabled || site.EnabledVersion < 1 {
		fail(w, 400, "请先启用一个配置版本再下发")
		return
	}
	if site.GatewayURL == "" {
		fail(w, 400, "站点未配置网关地址，无法下发")
		return
	}
	if a.gatewayToken(site) == "" {
		fail(w, 503, "网关推送未启用（请配置站点专属网关令牌；平台共享令牌不再用于下发）")
		return
	}
	statusCode, detail, deployStatus, err := a.pushSiteConfig(ctx, site, site.EnabledVersion)
	if err != nil {
		dbError(w, err)
		return
	}
	detailJSON, _ := json.Marshal(detail)
	// 记录回执与审计放在推送之后的小事务里，避免网络调用占用行锁。
	if err = a.recordDeployment(ctx, u, id, site.EnabledVersion, deployStatus, site.GatewayURL, detailJSON, "site.deploy"); err != nil {
		dbError(w, err)
		return
	}
	write(w, 200, map[string]any{"site_id": id, "version": site.EnabledVersion, "status": deployStatus, "node": site.GatewayURL, "http_status": statusCode, "detail": detail})
}

// rollbackSite 把已启用版本之前的某个旧版本重新下发给网关并记录回执，
// 同时把 enabled_version 切回该旧版本。推送失败时网关仍保留原配置，回执记 failed。
func (a *App) rollbackSite(w http.ResponseWriter, r *http.Request, u identity, id string) {
	ctx := r.Context()
	site, err := scanSite(a.db.QueryRow(ctx, "SELECT "+siteColumns+" FROM sites WHERE id=$1 AND tenant_id=$2", id, u.TenantID))
	if err == pgx.ErrNoRows {
		fail(w, 404, "站点不存在")
		return
	}
	if err != nil {
		dbError(w, err)
		return
	}
	var status string
	var expires *time.Time
	if err = a.db.QueryRow(ctx, "SELECT status,expires_at FROM tenants WHERE id=$1", u.TenantID).Scan(&status, &expires); err != nil {
		dbError(w, err)
		return
	}
	if status != "approved" || expires == nil || !expires.After(time.Now()) {
		fail(w, 403, "账户未批准、已停用或已到期")
		return
	}
	if site.EnabledVersion < 2 {
		fail(w, 400, "没有可回滚的旧版本（需先启用过至少两个版本）")
		return
	}
	if site.GatewayURL == "" {
		fail(w, 400, "站点未配置网关地址，无法回滚")
		return
	}
	if a.gatewayToken(site) == "" {
		fail(w, 503, "网关推送未启用（请配置站点专属网关令牌；平台共享令牌不再用于下发）")
		return
	}
	// 目标版本：默认上一个版本；显式 {version} 必须严格早于当前已启用版本。
	target := site.EnabledVersion - 1
	body, err := io.ReadAll(io.LimitReader(r.Body, 1024))
	if err != nil {
		fail(w, 400, "请求体读取失败")
		return
	}
	if len(bytes.TrimSpace(body)) > 0 {
		var input struct {
			Version int `json:"version"`
		}
		if err = json.Unmarshal(body, &input); err != nil || input.Version < 1 {
			fail(w, 400, "回滚版本无效")
			return
		}
		if input.Version >= site.EnabledVersion {
			fail(w, 400, "回滚目标必须严格早于当前已启用版本")
			return
		}
		target = input.Version
	}
	var exists bool
	if err = a.db.QueryRow(ctx, "SELECT EXISTS(SELECT 1 FROM config_versions WHERE site_id=$1 AND version=$2)", id, target).Scan(&exists); err != nil {
		dbError(w, err)
		return
	}
	if !exists {
		fail(w, 400, "回滚目标版本不存在")
		return
	}
	from := site.EnabledVersion
	statusCode, detail, deployStatus, err := a.pushSiteConfig(ctx, site, target)
	if err != nil {
		dbError(w, err)
		return
	}
	// 无论推送成败，都记录期望状态：enabled_version 指向回滚目标，回执记录实际结果。
	site.EnabledVersion = target
	site.Enabled = true
	raw, err := json.Marshal(site.SiteInput)
	if err == nil {
		_, err = a.db.Exec(ctx, "UPDATE sites SET data=$3,updated_at=now() WHERE id=$1 AND tenant_id=$2", id, u.TenantID, raw)
	}
	if err != nil {
		dbError(w, err)
		return
	}
	detailJSON, _ := json.Marshal(detail)
	if err = a.recordDeployment(ctx, u, id, target, deployStatus, site.GatewayURL, detailJSON, "site.rollback"); err != nil {
		dbError(w, err)
		return
	}
	write(w, 200, map[string]any{"site_id": id, "from_version": from, "to_version": target, "status": deployStatus, "node": site.GatewayURL, "http_status": statusCode, "detail": detail})
}

// pushSiteConfig 读取指定版本快照、构造网关载荷并推送，返回 HTTP 状态码、
// 网关响应详情与回执状态（delivered/failed）。
func (a *App) pushSiteConfig(ctx context.Context, site Site, version int) (int, map[string]any, string, error) {
	var raw []byte
	err := a.db.QueryRow(ctx, "SELECT config FROM config_versions WHERE site_id=$1 AND version=$2", site.ID, version).Scan(&raw)
	if err != nil {
		return 0, nil, "", err
	}
	var snap SiteInput
	if err = json.Unmarshal(raw, &snap); err != nil {
		return 0, nil, "", err
	}
	// HTML 绝对 URL 重写开关：旧版本（无该字段）默认开启，显式 false 才关闭。
	htmlRewrite := true
	if snap.Config.HTMLRewrite != nil {
		htmlRewrite = *snap.Config.HTMLRewrite
	}
	ipBlacklist := snap.Config.IPBlacklist
	if ipBlacklist == nil {
		ipBlacklist = []string{}
	}
	payload := map[string]any{
		"version":              version,
		"bot_threshold":        snap.Config.BotThreshold,
		"suspicious_threshold": snap.Config.SuspiciousThreshold,
		"pow_enabled":          snap.Config.PowEnabled,
		"pow_difficulty":       snap.Config.PowDifficulty,
		"pow_ttl_seconds":      snap.Config.PowTTLSeconds,
		"rate_limit":           snap.Config.RateLimit,
		"html_rewrite":         htmlRewrite,
		"ip_blacklist":         ipBlacklist,
		"user_target":          snap.PrimaryURL,
		"user_mode":            snap.PrimaryMode,
		"bot_target":           snap.BotURL,
		"bot_mode":             snap.BotMode,
	}
	if snap.Config.UserPow != nil {
		payload["user_pow"] = map[string]any{
			"enabled":    snap.Config.UserPow.Enabled,
			"difficulty": snap.Config.UserPow.Difficulty,
		}
	}
	if snap.Config.BotPow != nil {
		payload["bot_pow"] = map[string]any{
			"enabled":    snap.Config.BotPow.Enabled,
			"difficulty": snap.Config.BotPow.Difficulty,
		}
	}
	if snap.Config.Sticky != nil {
		st := map[string]any{
			"ttl_sec": snap.Config.Sticky.TTLSec,
			"key_by":  snap.Config.Sticky.KeyBy,
		}
		if snap.Config.Sticky.Enabled != nil {
			st["enabled"] = *snap.Config.Sticky.Enabled
		}
		payload["sticky"] = st
	}
	if snap.Config.NoChallengePaths != nil {
		payload["no_challenge_paths"] = snap.Config.NoChallengePaths
	}
	if snap.Config.ExpectedDomains != nil {
		payload["expected_domains"] = snap.Config.ExpectedDomains
	}
	body, err := json.Marshal(payload)
	if err != nil {
		return 0, nil, "", err
	}
	statusCode, detail := a.pushToGateway(site.GatewayURL, body, a.gatewayToken(site))
	deployStatus := "failed"
	if statusCode >= 200 && statusCode < 300 {
		deployStatus = "delivered"
	}
	return statusCode, detail, deployStatus, nil
}

// gatewayToken 仅使用站点凭据，禁止向租户指定地址发送平台共享令牌。
func (a *App) gatewayToken(site Site) string {
	if site.GatewayToken != "" {
		return site.GatewayToken
	}
	return ""
}

// pushToGateway 向网关 /admin/config 发送 Bearer 认证的配置下发请求，返回 HTTP 状态码与详情。
func (a *App) pushToGateway(baseURL string, body []byte, token string) (int, map[string]any) {
	endpoint := strings.TrimSuffix(baseURL, "/") + "/admin/config"
	req, err := http.NewRequest(http.MethodPost, endpoint, bytes.NewReader(body))
	if err != nil {
		return 0, map[string]any{"error": "构造请求失败"}
	}
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("Authorization", "Bearer "+token)
	client := &http.Client{Timeout: 10 * time.Second, Transport: a.gatewayHTTPTransport(), CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }}
	resp, err := client.Do(req)
	if err != nil {
		return 0, map[string]any{"error": truncateDetail(err.Error())}
	}
	defer resp.Body.Close()
	detail := map[string]any{"http_status": resp.StatusCode}
	var out map[string]any
	if err = json.NewDecoder(io.LimitReader(resp.Body, 65536)).Decode(&out); err == nil {
		if e, ok := out["error"].(string); ok {
			detail["error"] = truncateDetail(e)
		} else if okv, ok := out["ok"].(bool); ok {
			detail["ok"] = okv
		}
		if v, ok := out["applied_at"].(string); ok {
			detail["applied_at"] = v
		}
	}
	return resp.StatusCode, detail
}

// confirmSite 查询网关 /admin/config/status 的实际生效版本，与期望的
// enabled_version 比对后记录回执（confirmed/failed）与审计 site.confirm。
// 只有网关 2xx 且版本匹配才记 confirmed；其余（超时、401、版本不一致）记 failed。
func (a *App) confirmSite(w http.ResponseWriter, r *http.Request, u identity, id string) {
	ctx := r.Context()
	site, err := scanSite(a.db.QueryRow(ctx, "SELECT "+siteColumns+" FROM sites WHERE id=$1 AND tenant_id=$2", id, u.TenantID))
	if err == pgx.ErrNoRows {
		fail(w, 404, "站点不存在")
		return
	}
	if err != nil {
		dbError(w, err)
		return
	}
	var status string
	var expires *time.Time
	if err = a.db.QueryRow(ctx, "SELECT status,expires_at FROM tenants WHERE id=$1", u.TenantID).Scan(&status, &expires); err != nil {
		dbError(w, err)
		return
	}
	if status != "approved" || expires == nil || !expires.After(time.Now()) {
		fail(w, 403, "账户未批准、已停用或已到期")
		return
	}
	if site.EnabledVersion < 1 {
		fail(w, 400, "请先启用一个配置版本再确认")
		return
	}
	if site.GatewayURL == "" {
		fail(w, 400, "站点未配置网关地址，无法确认")
		return
	}
	if a.gatewayToken(site) == "" {
		fail(w, 503, "网关推送未启用（请配置站点专属网关令牌；平台共享令牌不再用于下发）")
		return
	}
	statusCode, detail := a.queryGatewayStatus(site.GatewayURL, a.gatewayToken(site))
	gwVersion := 0
	if v, ok := detail["version"].(int); ok {
		gwVersion = v
	}
	detail["expected_version"] = site.EnabledVersion
	deployStatus := "failed"
	if statusCode >= 200 && statusCode < 300 && gwVersion == site.EnabledVersion {
		deployStatus = "confirmed"
	}
	detailJSON, _ := json.Marshal(detail)
	if err = a.recordDeployment(ctx, u, id, gwVersion, deployStatus, site.GatewayURL, detailJSON, "site.confirm"); err != nil {
		dbError(w, err)
		return
	}
	write(w, 200, map[string]any{"site_id": id, "expected_version": site.EnabledVersion, "version": gwVersion, "status": deployStatus, "node": site.GatewayURL, "http_status": statusCode, "detail": detail})
}

// queryGatewayStatus 查询网关 /admin/config/status，返回 HTTP 状态码与详情。
func (a *App) queryGatewayStatus(baseURL, token string) (int, map[string]any) {
	endpoint := strings.TrimSuffix(baseURL, "/") + "/admin/config/status"
	req, err := http.NewRequest(http.MethodGet, endpoint, nil)
	if err != nil {
		return 0, map[string]any{"error": "构造请求失败"}
	}
	req.Header.Set("Authorization", "Bearer "+token)
	client := &http.Client{Timeout: 10 * time.Second, Transport: a.gatewayHTTPTransport(), CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }}
	resp, err := client.Do(req)
	if err != nil {
		return 0, map[string]any{"error": truncateDetail(err.Error())}
	}
	defer resp.Body.Close()
	detail := map[string]any{"http_status": resp.StatusCode}
	var out map[string]any
	if err = json.NewDecoder(io.LimitReader(resp.Body, 65536)).Decode(&out); err == nil {
		if e, ok := out["error"].(string); ok {
			detail["error"] = truncateDetail(e)
		}
		if v, ok := out["version"].(float64); ok {
			detail["version"] = int(v)
		}
		if v, ok := out["applied_at"].(string); ok {
			detail["applied_at"] = v
		}
	}
	return resp.StatusCode, detail
}

func (a *App) recordDeployment(ctx context.Context, u identity, siteID string, version int, status, node string, detail []byte, action string) error {
	tx, err := a.db.Begin(ctx)
	if err != nil {
		return err
	}
	defer tx.Rollback(ctx)
	_, err = tx.Exec(ctx, "INSERT INTO site_deployments(site_id,version,status,node,details) VALUES($1,$2,$3,$4,$5)", siteID, version, status, node, detail)
	if err == nil {
		err = auditTx(ctx, tx, u, u.TenantID, action, map[string]any{"site_id": siteID, "version": version, "status": status, "node": node})
	}
	if err != nil {
		return err
	}
	return tx.Commit(ctx)
}

// siteDeployments 返回站点下发历史，最新在前。
func (a *App) siteDeployments(w http.ResponseWriter, r *http.Request, u identity, id string) {
	ctx := r.Context()
	var owned bool
	if err := a.db.QueryRow(ctx, "SELECT EXISTS(SELECT 1 FROM sites WHERE id=$1 AND tenant_id=$2)", id, u.TenantID).Scan(&owned); err != nil {
		dbError(w, err)
		return
	}
	if !owned {
		fail(w, 404, "站点不存在")
		return
	}

	rows, err := a.db.Query(ctx, "SELECT d.version,d.status,d.node,d.details,d.created_at FROM site_deployments d JOIN sites s ON s.id=d.site_id WHERE d.site_id=$1 AND s.tenant_id=$2 ORDER BY d.id DESC LIMIT 100", id, u.TenantID)
	if err != nil {
		dbError(w, err)
		return
	}
	defer rows.Close()
	items := []DeploymentStatus{}
	for rows.Next() {
		var d DeploymentStatus
		var raw []byte
		if err = rows.Scan(&d.Version, &d.Status, &d.Node, &raw, &d.CreatedAt); err != nil {
			dbError(w, err)
			return
		}
		d.Details = raw
		items = append(items, d)
	}
	if rows.Err() != nil {
		dbError(w, rows.Err())
		return
	}
	write(w, 200, map[string]any{"items": items})
}

func truncateDetail(s string) string {
	if len(s) <= 300 {
		return s
	}
	return s[:300] + "…"
}

func (a *App) gatewayHTTPTransport() http.RoundTripper {
	if a.gatewayTransport != nil {
		return a.gatewayTransport
	}
	return publicTransport
}
