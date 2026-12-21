package control

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"net"
	"net/http"
	"net/netip"
	"net/url"
	"sort"
	"strings"
	"time"

	"github.com/jackc/pgx/v5"
)

const maxSiteIPBlacklist = 2000

// normalizeIPBlacklist 校验并规范化站点单 IP 黑名单：拒绝 CIDR、去重、稳定排序。
func normalizeIPBlacklist(ips []string) ([]string, error) {
	if len(ips) == 0 {
		return []string{}, nil
	}
	seen := map[string]struct{}{}
	out := make([]string, 0, len(ips))
	for i, raw := range ips {
		raw = strings.TrimSpace(raw)
		if raw == "" {
			continue
		}
		if strings.Contains(raw, "/") {
			return nil, fmt.Errorf("IP 黑名单第 %d 行不支持网段，请填写单个 IP", i+1)
		}
		a, err := netip.ParseAddr(raw)
		if err != nil {
			return nil, fmt.Errorf("IP 黑名单第 %d 行无效：%s", i+1, raw)
		}
		key := a.Unmap().String()
		if _, ok := seen[key]; ok {
			continue
		}
		seen[key] = struct{}{}
		out = append(out, key)
	}
	if len(out) > maxSiteIPBlacklist {
		return nil, fmt.Errorf("IP 黑名单最多 %d 条", maxSiteIPBlacklist)
	}
	sort.Strings(out)
	return out, nil
}

// RoutePowRules 按路由覆盖 PoW（A站/B站各自开关与难度）。
type RoutePowRules struct {
	Enabled    bool `json:"enabled"`
	Difficulty int  `json:"difficulty"`
}

// StickyRules 粘性版本缓存；Enabled=nil 表示沿用网关默认（开启）。
type StickyRules struct {
	Enabled *bool  `json:"enabled"`
	TTLSec  int64  `json:"ttl_sec"`
	KeyBy   string `json:"key_by"`
}

type Rules struct {
	BotThreshold        int  `json:"bot_threshold"`
	SuspiciousThreshold int  `json:"suspicious_threshold"`
	PowEnabled          bool `json:"pow_enabled"`
	PowDifficulty       int  `json:"pow_difficulty"`
	PowTTLSeconds       int  `json:"pow_ttl_seconds"`
	RateLimit           int  `json:"rate_limit"`
	// HTMLRewrite 网关代理 HTML 绝对 URL 重写开关；nil 表示旧版本未配置，
	// 下发时按开启处理（斗篷默认行为），显式 false 才关闭。
	HTMLRewrite *bool `json:"html_rewrite"`
	// IPBlacklist 站点自定义单 IP 黑名单；命中后网关 HardBlock→bot。
	IPBlacklist []string `json:"ip_blacklist"`
	// UserPow / BotPow 按路由 PoW；nil 表示旧版本未配置，下发时不覆盖网关现有 route.pow。
	UserPow *RoutePowRules `json:"user_pow,omitempty"`
	BotPow  *RoutePowRules `json:"bot_pow,omitempty"`
	// Sticky 粘性缓存；nil 表示旧版本未配置，下发时不改网关 sticky。
	Sticky *StickyRules `json:"sticky,omitempty"`
	// NoChallengePaths 豁免 PoW 的路径前缀；nil=旧配置不下发，非 nil（含空）整体替换。
	NoChallengePaths []string `json:"no_challenge_paths"`
	// ExpectedDomains 投放来源域名（referrer.expectedDomains）；nil=不下发。
	ExpectedDomains []string `json:"expected_domains"`
}

func boolPtr(v bool) *bool { return &v }

func routePow(enabled bool, difficulty int) *RoutePowRules {
	return &RoutePowRules{Enabled: enabled, Difficulty: difficulty}
}

func stickyRules(enabled bool, ttl int64, keyBy string) *StickyRules {
	return &StickyRules{Enabled: boolPtr(enabled), TTLSec: ttl, KeyBy: keyBy}
}

var (
	defaultNoChallengePaths = []string{"/wp-json/ozab/v1/sso/", "/checkout/order-received/"}
	defaultExpectedDomains  = []string{
		"facebook.com", "m.facebook.com", "l.facebook.com", "lm.facebook.com",
		"google.com", "www.google.com", "googleadservices.com", "www.googleadservices.com", "doubleclick.net",
	}
)

const (
	maxNoChallengePaths = 50
	maxExpectedDomains  = 100
)

func normalizeNoChallengePaths(paths []string) ([]string, error) {
	out := make([]string, 0, len(paths))
	seen := map[string]bool{}
	for _, raw := range paths {
		p := strings.TrimSpace(raw)
		if p == "" {
			continue
		}
		if !strings.HasPrefix(p, "/") {
			return nil, errors.New("豁免路径必须以 / 开头")
		}
		if len(p) > 200 || strings.ContainsAny(p, " \t\r\n") {
			return nil, errors.New("豁免路径无效")
		}
		if seen[p] {
			continue
		}
		seen[p] = true
		out = append(out, p)
	}
	if len(out) > maxNoChallengePaths {
		return nil, fmt.Errorf("豁免路径最多 %d 条", maxNoChallengePaths)
	}
	return out, nil
}

func normalizeExpectedDomains(domains []string) ([]string, error) {
	out := make([]string, 0, len(domains))
	seen := map[string]bool{}
	for _, raw := range domains {
		d := strings.ToLower(strings.TrimSpace(raw))
		if d == "" {
			continue
		}
		if strings.Contains(d, "/") || strings.Contains(d, ":") || strings.Contains(d, " ") {
			return nil, errors.New("投放来源域名只需主机名，不含协议或路径")
		}
		if len(d) > 253 || !strings.Contains(d, ".") {
			return nil, errors.New("投放来源域名无效")
		}
		if seen[d] {
			continue
		}
		seen[d] = true
		out = append(out, d)
	}
	if len(out) > maxExpectedDomains {
		return nil, fmt.Errorf("投放来源域名最多 %d 条", maxExpectedDomains)
	}
	sort.Strings(out)
	return out, nil
}

func validateRoutePow(label string, p *RoutePowRules) error {
	if p == nil {
		return nil
	}
	if p.Difficulty < 1 || p.Difficulty > 6 {
		return fmt.Errorf("%s 难度需在 1–6", label)
	}
	return nil
}

func validateSticky(s *StickyRules) error {
	if s == nil {
		return nil
	}
	if s.TTLSec != 0 && (s.TTLSec < 10 || s.TTLSec > 86400) {
		return errors.New("粘性窗口需在 10–86400 秒")
	}
	switch s.KeyBy {
	case "", "ip", "ip_ua", "ip_fp":
	default:
		return errors.New("粘性键需为 ip / ip_ua / ip_fp")
	}
	return nil
}

type SiteInput struct {
	Enabled        bool   `json:"enabled"`
	EnabledVersion int    `json:"enabled_version,omitempty"`
	Name           string `json:"name"`
	Domain         string `json:"domain"`
	PrimaryURL     string `json:"primary_url"`
	BotURL         string `json:"bot_url"`
	PrimaryMode    string `json:"primary_mode"`
	BotMode        string `json:"bot_mode"`
	Preset         string `json:"preset"`
	Config         Rules  `json:"config"`
	GatewayURL     string `json:"gateway_url,omitempty"`
	GatewayToken   string `json:"gateway_token,omitempty"` // 站点级推送凭据；为空时禁止下发
	Version        int    `json:"version,omitempty"`
}
type Site struct {
	SiteInput
	ID               string            `json:"id"`
	TenantID         string            `json:"tenant_id"`
	Status           string            `json:"status"`
	DomainStatus     string            `json:"domain_status"`
	CreatedAt        time.Time         `json:"created_at"`
	UpdatedAt        time.Time         `json:"updated_at"`
	LatestDeployment *DeploymentStatus `json:"latest_deployment,omitempty"`
}

// DeploymentStatus 记录最近一次下发尝试的回执。
type DeploymentStatus struct {
	Version   int             `json:"version"`
	Status    string          `json:"status"` // delivered | failed
	Node      string          `json:"node"`
	Details   json.RawMessage `json:"details"`
	CreatedAt time.Time       `json:"created_at"`
}

func (a *App) validateSite(ctx context.Context, b *SiteInput) error {
	b.Name = strings.TrimSpace(b.Name)
	if len(b.Name) < 1 || len(b.Name) > 100 {
		return errors.New("站点名称需1–100字节")
	}
	d, e := normalizeDomain(b.Domain)
	if e != nil {
		return e
	}
	b.Domain = d
	base, _ := url.Parse(a.cfg.BaseURL)
	if d == base.Hostname() {
		return errors.New("不能绑定控制台域名")
	}
	for _, s := range []string{b.PrimaryURL, b.BotURL} {
		if e = validateUpstream(s); e != nil {
			return e
		}
		u, _ := url.Parse(s)
		if u.Hostname() == base.Hostname() {
			return errors.New("不能将控制台作为上游")
		}
		lookupCtx, cancel := context.WithTimeout(ctx, 3*time.Second)
		ips, err := net.DefaultResolver.LookupIPAddr(lookupCtx, u.Hostname())
		cancel()
		if err != nil || len(ips) == 0 {
			return errors.New("无法解析上游公网地址")
		}
		for _, ip := range ips {
			if !publicAddress(ip.IP) {
				return errors.New("上游解析包含内部网络地址")
			}
		}
	}
	if (b.PrimaryMode != "proxy" && b.PrimaryMode != "redirect") || (b.BotMode != "proxy" && b.BotMode != "redirect") {
		return errors.New("路由模式无效")
	}
	keptBlacklist := b.Config.IPBlacklist
	normalizedBL, err := normalizeIPBlacklist(keptBlacklist)
	if err != nil {
		return err
	}
	keptPaths := b.Config.NoChallengePaths
	if keptPaths == nil {
		keptPaths = append([]string(nil), defaultNoChallengePaths...)
	}
	normalizedPaths, err := normalizeNoChallengePaths(keptPaths)
	if err != nil {
		return err
	}
	keptDomains := b.Config.ExpectedDomains
	if keptDomains == nil {
		keptDomains = append([]string(nil), defaultExpectedDomains...)
	}
	normalizedDomains, err := normalizeExpectedDomains(keptDomains)
	if err != nil {
		return err
	}
	keptUserPow, keptBotPow, keptSticky := b.Config.UserPow, b.Config.BotPow, b.Config.Sticky
	switch b.Preset {
	case "relaxed":
		b.Config = Rules{
			BotThreshold: -20, SuspiciousThreshold: 20, PowEnabled: true, PowDifficulty: 2, PowTTLSeconds: 120, RateLimit: 40,
			HTMLRewrite: boolPtr(true), IPBlacklist: normalizedBL,
			UserPow: routePow(true, 2), BotPow: routePow(true, 1), Sticky: stickyRules(true, 2700, "ip_fp"),
			NoChallengePaths: normalizedPaths, ExpectedDomains: normalizedDomains,
		}
	case "standard":
		b.Config = Rules{
			BotThreshold: 0, SuspiciousThreshold: 30, PowEnabled: true, PowDifficulty: 3, PowTTLSeconds: 120, RateLimit: 20,
			HTMLRewrite: boolPtr(true), IPBlacklist: normalizedBL,
			UserPow: routePow(true, 3), BotPow: routePow(true, 1), Sticky: stickyRules(true, 2700, "ip_fp"),
			NoChallengePaths: normalizedPaths, ExpectedDomains: normalizedDomains,
		}
	case "strict":
		b.Config = Rules{
			BotThreshold: 10, SuspiciousThreshold: 50, PowEnabled: true, PowDifficulty: 4, PowTTLSeconds: 120, RateLimit: 10,
			HTMLRewrite: boolPtr(true), IPBlacklist: normalizedBL,
			UserPow: routePow(true, 4), BotPow: routePow(true, 1), Sticky: stickyRules(true, 2700, "ip_fp"),
			NoChallengePaths: normalizedPaths, ExpectedDomains: normalizedDomains,
		}
	case "custom":
		c := b.Config
		if c.BotThreshold < -100 || c.BotThreshold > 100 || c.SuspiciousThreshold < -100 || c.SuspiciousThreshold > 100 || c.BotThreshold >= c.SuspiciousThreshold || c.PowDifficulty < 1 || c.PowDifficulty > 6 || c.PowTTLSeconds < 30 || c.PowTTLSeconds > 600 || c.RateLimit < 1 || c.RateLimit > 10000 {
			return errors.New("防护参数超出允许范围")
		}
		if err := validateRoutePow("A站 PoW", keptUserPow); err != nil {
			return err
		}
		if err := validateRoutePow("B站 PoW", keptBotPow); err != nil {
			return err
		}
		if err := validateSticky(keptSticky); err != nil {
			return err
		}
		b.Config.IPBlacklist = normalizedBL
		b.Config.NoChallengePaths = normalizedPaths
		b.Config.ExpectedDomains = normalizedDomains
		b.Config.UserPow = keptUserPow
		b.Config.BotPow = keptBotPow
		b.Config.Sticky = keptSticky
	default:
		return errors.New("预设无效")
	}
	if b.GatewayURL != "" {
		gu, e := url.Parse(strings.TrimSpace(b.GatewayURL))
		if e != nil || (gu.Scheme != "http" && gu.Scheme != "https") || gu.Host == "" || gu.User != nil || strings.Contains(b.GatewayURL, "#") {
			return errors.New("网关地址需为 http/https 且不含凭据或片段")
		}
		if gu.Path != "" && gu.Path != "/" {
			return errors.New("网关地址不应带路径")
		}
		lookupCtx, cancel := context.WithTimeout(ctx, 3*time.Second)
		ips, err := net.DefaultResolver.LookupIPAddr(lookupCtx, gu.Hostname())
		cancel()
		if err != nil || len(ips) == 0 {
			return errors.New("无法解析网关公网地址")
		}
		for _, ip := range ips {
			if ip.Zone != "" || !publicAddress(ip.IP) {
				return errors.New("网关地址必须解析到公网 IP，不支持本机或内网地址")
			}
		}
		b.GatewayURL = strings.TrimSuffix(gu.Scheme+"://"+gu.Host, "/")
	}
	b.GatewayToken = strings.TrimSpace(b.GatewayToken)
	if b.GatewayToken != "" && len(b.GatewayToken) < 16 {
		return errors.New("网关令牌至少16字符")
	}
	return nil
}
func scanSite(row pgx.Row) (Site, error) {
	var s Site
	var raw []byte
	var version int
	e := row.Scan(&s.ID, &s.TenantID, &raw, &version, &s.CreatedAt, &s.UpdatedAt)
	if e == nil {
		e = json.Unmarshal(raw, &s.SiteInput)
	}
	s.Version = version
	s.Status = "draft"
	s.DomainStatus = "pending"
	return s, e
}

const siteColumns = "id,tenant_id,data,version,created_at,updated_at"

// scanSiteWithDeploy 额外读取站点最近一次下发回执（可能为 NULL）。
func scanSiteWithDeploy(row pgx.Row) (Site, error) {
	var s Site
	var raw []byte
	var version int
	var depRaw []byte
	e := row.Scan(&s.ID, &s.TenantID, &raw, &version, &s.CreatedAt, &s.UpdatedAt, &depRaw)
	if e == nil {
		e = json.Unmarshal(raw, &s.SiteInput)
	}
	if e == nil && depRaw != nil {
		var dep DeploymentStatus
		if e = json.Unmarshal(depRaw, &dep); e == nil {
			s.LatestDeployment = &dep
		}
	}
	s.Version = version
	s.Status = "draft"
	s.DomainStatus = "pending"
	return s, e
}

func (a *App) sites(w http.ResponseWriter, r *http.Request, u identity) {
	ctx := r.Context()
	if u.TenantID == "" {
		fail(w, 403, "管理员不能以租户身份编辑站点")
		return
	}
	parts := strings.Split(strings.Trim(r.URL.Path, "/"), "/")
	id := ""
	if len(parts) > 2 {
		id = parts[2]
	}
	if len(parts) > 4 {
		fail(w, 404, "站点不存在")
		return
	}
	if len(parts) == 4 && parts[3] == "enabled" && r.Method == "PATCH" {
		a.setSiteEnabled(w, r, u, id)
		return
	}
	if len(parts) == 4 && parts[3] == "enable" && r.Method == "POST" {
		a.enableSite(w, r, u, id)
		return
	}
	if len(parts) == 4 && parts[3] == "deploy" && r.Method == "POST" {
		a.deploySite(w, r, u, id)
		return
	}
	if len(parts) == 4 && parts[3] == "deployments" && r.Method == "GET" {
		a.siteDeployments(w, r, u, id)
		return
	}
	if len(parts) == 4 && parts[3] == "rollback" && r.Method == "POST" {
		a.rollbackSite(w, r, u, id)
		return
	}
	if len(parts) == 4 && parts[3] == "confirm" && r.Method == "POST" {
		a.confirmSite(w, r, u, id)
		return
	}
	if r.Method == "GET" {
		if id == "" {
			rows, e := a.db.Query(ctx, `SELECT s.id,s.tenant_id,s.data,s.version,s.created_at,s.updated_at,
				(SELECT jsonb_build_object('version',d.version,'status',d.status,'node',d.node,'details',d.details,'created_at',d.created_at)
				 FROM site_deployments d WHERE d.site_id=s.id ORDER BY d.id DESC LIMIT 1)
				FROM sites s WHERE s.tenant_id=$1 ORDER BY s.created_at DESC`, u.TenantID)
			if e != nil {
				dbError(w, e)
				return
			}
			defer rows.Close()
			items := []Site{}
			for rows.Next() {
				s, e := scanSiteWithDeploy(rows)
				if e != nil {
					dbError(w, e)
					return
				}
				items = append(items, s)
			}
			if rows.Err() != nil {
				dbError(w, rows.Err())
				return
			}
			write(w, 200, map[string]any{"items": items})
			return
		}
		s, e := scanSite(a.db.QueryRow(ctx, "SELECT "+siteColumns+" FROM sites WHERE id=$1 AND tenant_id=$2", id, u.TenantID))
		if e == pgx.ErrNoRows {
			fail(w, 404, "站点不存在")
			return
		}
		if e != nil {
			dbError(w, e)
			return
		}
		if len(parts) == 4 {
			if parts[3] != "versions" {
				fail(w, 404, "接口不存在")
				return
			}
			rows, e := a.db.Query(ctx, "SELECT version,config,created_at FROM config_versions WHERE site_id=$1 ORDER BY version DESC", id)
			if e != nil {
				dbError(w, e)
				return
			}
			defer rows.Close()
			items := []map[string]any{}
			for rows.Next() {
				var v int
				var raw []byte
				var at time.Time
				if e = rows.Scan(&v, &raw, &at); e != nil {
					dbError(w, e)
					return
				}
				items = append(items, map[string]any{"version": v, "config": json.RawMessage(raw), "created_at": at})
			}
			if rows.Err() != nil {
				dbError(w, rows.Err())
				return
			}
			write(w, 200, map[string]any{"items": items})
			return
		}
		write(w, 200, s)
		return
	}
	if len(parts) > 3 || !(r.Method == "POST" && id == "" || r.Method == "PUT" && id != "") {
		fail(w, 405, "方法不支持")
		return
	}
	var b SiteInput
	if !decode(w, r, &b) {
		return
	}
	if e := a.validateSite(ctx, &b); e != nil {
		fail(w, 400, e.Error())
		return
	}
	tx, e := a.db.Begin(ctx)
	if e != nil {
		dbError(w, e)
		return
	}
	defer tx.Rollback(ctx)
	var status string
	var limit int
	var expires *time.Time
	e = tx.QueryRow(ctx, "SELECT status,site_limit,expires_at FROM tenants WHERE id=$1 FOR UPDATE", u.TenantID).Scan(&status, &limit, &expires)
	if e != nil {
		dbError(w, e)
		return
	}
	if id != "" {
		var existing int
		var raw []byte
		e = tx.QueryRow(ctx, "SELECT version,data FROM sites WHERE id=$1 AND tenant_id=$2", id, u.TenantID).Scan(&existing, &raw)
		if e == pgx.ErrNoRows {
			fail(w, 404, "站点不存在")
			return
		}
		if e != nil {
			dbError(w, e)
			return
		}
		var previous SiteInput
		if e = json.Unmarshal(raw, &previous); e != nil {
			dbError(w, e)
			return
		}
		b.Enabled = previous.Enabled
		b.EnabledVersion = previous.EnabledVersion
		if existing != b.Version {
			fail(w, 409, "配置已更新，请刷新后重试")
			return
		}
	}
	if status != "approved" || expires == nil || !expires.After(time.Now()) {
		fail(w, 403, "账户未批准、已停用或已到期")
		return
	}
	httpStatus := 200
	action := "site.update"
	if id == "" {
		var count int
		e = tx.QueryRow(ctx, "SELECT count(*) FROM sites WHERE tenant_id=$1", u.TenantID).Scan(&count)
		if e != nil {
			dbError(w, e)
			return
		}
		if count >= limit {
			fail(w, 409, "站点数量已达额度上限")
			return
		}
		id = random()
		b.Version = 1
		b.Enabled = false
		httpStatus = 201
		action = "site.create"
	} else {
		b.Version++
	}
	raw, _ := json.Marshal(b)
	if httpStatus == 201 {
		_, e = tx.Exec(ctx, "INSERT INTO sites(id,tenant_id,domain,data,version) VALUES($1,$2,$3,$4,$5)", id, u.TenantID, b.Domain, raw, b.Version)
	} else {
		_, e = tx.Exec(ctx, "UPDATE sites SET domain=$3,data=$4,version=$5,updated_at=now() WHERE id=$1 AND tenant_id=$2", id, u.TenantID, b.Domain, raw, b.Version)
	}
	if e == nil {
		_, e = tx.Exec(ctx, "INSERT INTO config_versions(site_id,version,config) VALUES($1,$2,$3)", id, b.Version, raw)
	}
	if e == nil {
		e = auditTx(ctx, tx, u, u.TenantID, action, map[string]any{"site_id": id, "version": b.Version, "domain": b.Domain})
	}
	if e != nil {
		dbError(w, e)
		return
	}
	s, e := scanSite(tx.QueryRow(ctx, "SELECT "+siteColumns+" FROM sites WHERE id=$1 AND tenant_id=$2", id, u.TenantID))
	if e == nil {
		e = tx.Commit(ctx)
	}
	if e != nil {
		dbError(w, e)
		return
	}
	write(w, httpStatus, s)
}
