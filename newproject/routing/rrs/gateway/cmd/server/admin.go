package main

import (
	"crypto/subtle"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log"
	"net/http"
	"os"
	"path/filepath"
	"time"

	"rrs/internal/config"
	"rrs/internal/guard"
)

// runtimeFile 存下发的完整 visitorGuard 快照与最近一次下发版本，
// 重启后据此恢复，避免管理端短暂离线期间网关回到启动时的旧配置。
type runtimeFile struct {
	VisitorGuard config.VGConfig `json:"visitorGuard"`
	Version      int             `json:"version,omitempty"`    // 最近一次下发的站点配置版本
	AppliedAt    string          `json:"applied_at,omitempty"` // 最近一次下发生效时间（UTC RFC3339）
}

func loadRuntime(path string) (*config.VGConfig, error) {
	rf, err := loadRuntimeFile(path)
	if err != nil || rf == nil {
		return nil, err
	}
	return &rf.VisitorGuard, nil
}

func loadRuntimeFile(path string) (*runtimeFile, error) {
	b, err := os.ReadFile(path)
	if errors.Is(err, os.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, fmt.Errorf("read runtime config: %w", err)
	}
	var rf runtimeFile
	if err := json.Unmarshal(b, &rf); err != nil {
		return nil, fmt.Errorf("parse runtime config: %w", err)
	}
	return &rf, nil
}

func persistRuntime(path string, vg config.VGConfig, version int, appliedAt string) error {
	dir := filepath.Dir(path)
	if err := os.MkdirAll(dir, 0o700); err != nil {
		return err
	}
	b, err := json.MarshalIndent(runtimeFile{VisitorGuard: vg, Version: version, AppliedAt: appliedAt}, "", "  ")
	if err != nil {
		return err
	}
	tmp := path + ".tmp"
	if err := os.WriteFile(tmp, b, 0o600); err != nil {
		return err
	}
	return os.Rename(tmp, path)
}

// routePowPush 按路由覆盖 PoW；对象缺省表示不下发、保留网关现有 route.pow。
type routePowPush struct {
	Enabled    *bool `json:"enabled"`
	Difficulty *int  `json:"difficulty"`
}

// stickyPush 粘性版本缓存；对象缺省表示不下发。maxEntries 仍由网关本地配置，
// 避免 SaaS 误改进程容量。
type stickyPush struct {
	Enabled *bool   `json:"enabled"`
	TTLSec  *int64  `json:"ttl_sec"`
	KeyBy   *string `json:"key_by"`
}

// siteConfigPush 是管理端下发的部分配置：只携带站点控制的字段，
// 网关在现有 visitorGuard 之上合并，保留部署级 secret / cookie / 网络数据等。
type siteConfigPush struct {
	Version             int           `json:"version"`
	BotThreshold        *int          `json:"bot_threshold"`
	SuspiciousThreshold *int          `json:"suspicious_threshold"`
	PowEnabled          *bool         `json:"pow_enabled"`
	PowDifficulty       *int          `json:"pow_difficulty"`
	PowTTLSeconds       *int          `json:"pow_ttl_seconds"`
	RateLimit           *int          `json:"rate_limit"`
	HTMLRewriteEnabled  *bool         `json:"html_rewrite"`
	IPBlacklist         *[]string     `json:"ip_blacklist"` // nil=不下发不改；非 nil（含空切片）整体替换
	UserTarget          string        `json:"user_target"`
	UserMode            string        `json:"user_mode"`
	BotTarget           string        `json:"bot_target"`
	BotMode             string        `json:"bot_mode"`
	UserPow             *routePowPush `json:"user_pow"`
	BotPow              *routePowPush `json:"bot_pow"`
	Sticky              *stickyPush   `json:"sticky"`
	NoChallengePaths    *[]string     `json:"no_challenge_paths"` // nil=不改；非 nil 整体替换
	ExpectedDomains     *[]string     `json:"expected_domains"`   // nil=不改；非 nil 整体替换 referrer.expectedDomains
}

// adminConfigHandler 提供带 Bearer 认证的配置下发接口。
// 它只替换站点控制的参数与路由，不触碰签名 secret、cookie 名称、
// 可信代理链和 L0 网络数据路径，避免一次下发使所有访客失效或泄露密钥。
func adminConfigHandler(g *guard.Guard, token, runtimePath string, serverCfg config.ServerConfig) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		if r.Method != http.MethodPost {
			w.Header().Set("Allow", http.MethodPost)
			writeAdminError(w, http.StatusMethodNotAllowed, "method_not_allowed")
			return
		}
		if token == "" {
			writeAdminError(w, http.StatusServiceUnavailable, "config_push_not_enabled")
			return
		}
		auth := r.Header.Get("Authorization")
		if auth != "Bearer "+token || subtle.ConstantTimeCompare([]byte(auth), []byte("Bearer "+token)) != 1 {
			writeAdminError(w, http.StatusUnauthorized, "unauthorized")
			return
		}
		var p siteConfigPush
		if err := decodeAdmin(w, r, &p); err != nil {
			writeAdminError(w, http.StatusBadRequest, "bad_json")
			return
		}
		// prev 是回滚锚点；vg 是独立副本，合并字段不会影响运行中的快照。
		prev := g.CurrentVG()
		vg := prev.Clone()
		if p.BotThreshold != nil {
			vg.Thresholds.Bot = *p.BotThreshold
		}
		if p.SuspiciousThreshold != nil {
			vg.Thresholds.Trusted = *p.SuspiciousThreshold
		}
		if p.PowEnabled != nil {
			vg.JsChallengeEnabled = *p.PowEnabled
		}
		if p.PowDifficulty != nil {
			vg.PowDifficulty = *p.PowDifficulty
		}
		if p.PowTTLSeconds != nil {
			vg.PowTTLSec = int64(*p.PowTTLSeconds)
		}
		if p.RateLimit != nil {
			vg.Behavior.RateLimit.Enabled = true
			vg.Behavior.RateLimit.MaxRequests = *p.RateLimit
		}
		if p.HTMLRewriteEnabled != nil {
			vg.HTMLRewrite.Enabled = *p.HTMLRewriteEnabled
		}
		if p.IPBlacklist != nil {
			vg.IPBlacklist = append([]string(nil), (*p.IPBlacklist)...)
		}
		if p.NoChallengePaths != nil {
			vg.NoChallengePaths = append([]string(nil), (*p.NoChallengePaths)...)
		}
		if p.ExpectedDomains != nil {
			vg.Behavior.Referrer.ExpectedDomains = append([]string(nil), (*p.ExpectedDomains)...)
		}
		if p.Sticky != nil {
			st := vg.Sticky
			if p.Sticky.Enabled != nil {
				st.Enabled = p.Sticky.Enabled
			}
			if p.Sticky.TTLSec != nil {
				st.TTLSec = *p.Sticky.TTLSec
			}
			if p.Sticky.KeyBy != nil {
				st.KeyBy = *p.Sticky.KeyBy
			}
			vg.Sticky = st
		}
		if vg.RoutesRaw == nil {
			vg.RoutesRaw = map[string]json.RawMessage{}
		}
		routePow := map[string]*routePowPush{
			"user": p.UserPow,
			"bot":  p.BotPow,
		}
		for key, item := range map[string]struct{ target, mode string }{
			"user": {p.UserTarget, p.UserMode},
			"bot":  {p.BotTarget, p.BotMode},
		} {
			if item.target == "" {
				continue
			}
			route := config.Route{Target: item.target, Mode: item.mode}
			// 默认保留该路由已有 pow；SaaS 显式下发 user_pow/bot_pow 时覆盖。
			if cur, ok := vg.Routes()[key]; ok {
				route.Pow = cur.Pow
			}
			if rp := routePow[key]; rp != nil {
				route.Pow = &config.RoutePow{Enabled: rp.Enabled, Difficulty: rp.Difficulty}
			}
			raw, err := json.Marshal(route)
			if err != nil {
				writeAdminError(w, http.StatusInternalServerError, "encode_failed")
				return
			}
			vg.RoutesRaw[key] = raw
		}
		cfg := &config.Config{Server: serverCfg, VisitorGuard: vg}
		if err := cfg.Validate(); err != nil {
			writeAdminError(w, http.StatusBadRequest, "invalid_config: "+err.Error())
			return
		}
		// 先应用再持久化：只有真正生效的配置才能写入 runtime/status，
		// 否则一次失败的 Apply 会让管理端误以为新版本已经生效。
		if err := g.Apply(cfg); err != nil {
			writeAdminError(w, http.StatusInternalServerError, "apply_failed")
			return
		}
		appliedAt := time.Now().UTC().Format(time.RFC3339)
		if err := persistRuntime(runtimePath, vg, p.Version, appliedAt); err != nil {
			// 落盘失败时回滚到下发前的配置，保持 status 与实际生效版本一致。
			log.Printf("[admin] persist runtime failed, rolling back: %v", err)
			if rbErr := g.Apply(&config.Config{Server: serverCfg, VisitorGuard: prev}); rbErr != nil {
				log.Printf("[admin] rollback after persist failure: %v", rbErr)
			}
			writeAdminError(w, http.StatusInternalServerError, "persist_failed")
			return
		}
		writeAdminOK(w, map[string]any{"ok": true, "version": p.Version, "applied_at": appliedAt})
	}
}

// adminStatusHandler 提供 GET /admin/config/status：返回网关当前生效的
// 下发版本（来自持久化的运行时文件），供 SaaS 侧做「已生效」确认。
func adminStatusHandler(g *guard.Guard, token, runtimePath string) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		if r.Method != http.MethodGet {
			w.Header().Set("Allow", http.MethodGet)
			writeAdminError(w, http.StatusMethodNotAllowed, "method_not_allowed")
			return
		}
		if token == "" {
			writeAdminError(w, http.StatusServiceUnavailable, "config_push_not_enabled")
			return
		}
		auth := r.Header.Get("Authorization")
		if auth != "Bearer "+token || subtle.ConstantTimeCompare([]byte(auth), []byte("Bearer "+token)) != 1 {
			writeAdminError(w, http.StatusUnauthorized, "unauthorized")
			return
		}
		rf, err := loadRuntimeFile(runtimePath)
		if err != nil {
			writeAdminError(w, http.StatusInternalServerError, "read_runtime_failed")
			return
		}
		version := 0
		appliedAt := ""
		if rf != nil {
			version = rf.Version
			appliedAt = rf.AppliedAt
		}
		enabled, entries, hits, misses := g.StickyStats()
		writeAdminOK(w, map[string]any{
			"ok": true, "version": version, "applied_at": appliedAt,
			"tiktok": g.TikTokStats(),
			"sticky": map[string]any{
				"enabled": enabled,
				"entries": entries,
				"hits":    hits,
				"misses":  misses,
			},
		})
	}
}

// hideOnEntryHost 在请求 Host 属于斗篷公网入口（siteDomains）时返回 404，
// 避免 Cloudflare Tunnel 把 /admin、/health 挂到顾客域名上。
func hideOnEntryHost(g *guard.Guard, next http.HandlerFunc) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		if g.IsEntryHost(r.Host) {
			http.NotFound(w, r)
			return
		}
		next(w, r)
	}
}

func writeAdminOK(w http.ResponseWriter, v any) {
	w.Header().Set("Content-Type", "application/json; charset=utf-8")
	w.WriteHeader(http.StatusOK)
	_ = json.NewEncoder(w).Encode(v)
}
func writeAdminError(w http.ResponseWriter, status int, msg string) {
	w.Header().Set("Content-Type", "application/json; charset=utf-8")
	w.WriteHeader(status)
	_ = json.NewEncoder(w).Encode(map[string]any{"ok": false, "error": msg})
}
func decodeAdmin(w http.ResponseWriter, r *http.Request, v any) error {
	r.Body = http.MaxBytesReader(w, r.Body, 65536)
	d := json.NewDecoder(r.Body)
	d.DisallowUnknownFields()
	if err := d.Decode(v); err != nil {
		return err
	}
	var rest any
	if d.Decode(&rest) != io.EOF {
		return errors.New("extra json")
	}
	return nil
}
