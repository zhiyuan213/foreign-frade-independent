package main

import (
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"testing"

	"rrs/internal/config"
	"rrs/internal/guard"
)

func testGuard(t *testing.T) (*guard.Guard, config.ServerConfig) {
	t.Helper()
	serverCfg := config.ServerConfig{Port: 8081, Mode: "http", Host: "127.0.0.1", TrustedProxies: []string{"127.0.0.0/8"}, ClientIPHeader: "X-Forwarded-For"}
	cfg := &config.Config{
		Server: serverCfg,
		VisitorGuard: config.VGConfig{
			CookieName:    "_ses",
			TTLSec:        600,
			Secret:        "test-secret",
			Thresholds:    config.Thresholds{Bot: 0, Trusted: 30},
			PowDifficulty: 3,
			PowTTLSec:     120,
			Behavior: config.BehaviorConfig{RateLimit: struct {
				Enabled     bool   `json:"enabled"`
				WindowSec   int64  `json:"windowSec"`
				MaxRequests int    `json:"maxRequests"`
				MaxKeys     int    `json:"maxKeys"`
				KeyBy       string `json:"keyBy"`
			}{Enabled: true, WindowSec: 60, MaxRequests: 20, MaxKeys: 10000, KeyBy: "ip"}},
			RoutesRaw: map[string]json.RawMessage{
				"user": json.RawMessage(`{"target":"http://a.example/","mode":"proxy"}`),
				"bot":  json.RawMessage(`{"target":"http://b.example/","mode":"proxy"}`),
			},
		},
	}
	if err := cfg.Validate(); err != nil {
		t.Fatalf("validate config: %v", err)
	}
	g, err := guard.New(cfg)
	if err != nil {
		t.Fatalf("new guard: %v", err)
	}
	return g, serverCfg
}

func doAdmin(t *testing.T, h http.Handler, token, body string) *httptest.ResponseRecorder {
	t.Helper()
	req := httptest.NewRequest(http.MethodPost, "/admin/config", strings.NewReader(body))
	if token != "" {
		req.Header.Set("Authorization", "Bearer "+token)
	}
	w := httptest.NewRecorder()
	h.ServeHTTP(w, req)
	return w
}

func TestAdminConfigAuth(t *testing.T) {
	g, serverCfg := testGuard(t)
	_ = g
	rt := t.TempDir() + "/runtime.json"

	// 未配置令牌 → 503
	h := adminConfigHandler(g, "", rt, serverCfg)
	if w := doAdmin(t, h, "", `{"version":1}`); w.Code != 503 {
		t.Fatalf("no token: want 503 got %d", w.Code)
	}
	// 令牌但缺认证 → 401
	h = adminConfigHandler(g, "secret-token", rt, serverCfg)
	if w := doAdmin(t, h, "", `{"version":1}`); w.Code != 401 {
		t.Fatalf("missing auth: want 401 got %d", w.Code)
	}
	if w := doAdmin(t, h, "wrong-token", `{"version":1}`); w.Code != 401 {
		t.Fatalf("wrong token: want 401 got %d", w.Code)
	}
}

func TestHideOnEntryHost(t *testing.T) {
	g, serverCfg := testGuard(t)
	vg := g.CurrentVG()
	vg.Behavior.Referrer.SiteDomains = []string{"public-a.example.com", "www.public-a.example.com"}
	cfg := &config.Config{Server: serverCfg, VisitorGuard: vg}
	if err := cfg.Validate(); err != nil {
		t.Fatalf("validate: %v", err)
	}
	if err := g.Apply(cfg); err != nil {
		t.Fatalf("apply: %v", err)
	}
	inner := adminConfigHandler(g, "secret-token", t.TempDir()+"/runtime.json", serverCfg)
	h := hideOnEntryHost(g, inner)

	req := httptest.NewRequest(http.MethodPost, "/admin/config", strings.NewReader(`{"version":1}`))
	req.Host = "public-a.example.com"
	req.Header.Set("Authorization", "Bearer secret-token")
	w := httptest.NewRecorder()
	h.ServeHTTP(w, req)
	if w.Code != 404 {
		t.Fatalf("entry host: want 404 got %d body=%s", w.Code, w.Body.String())
	}

	req2 := httptest.NewRequest(http.MethodPost, "/admin/config", strings.NewReader(
		`{"version":1,"bot_threshold":0,"suspicious_threshold":30,"pow_enabled":true,"pow_difficulty":3,"pow_ttl_seconds":120,"rate_limit":20,"user_target":"http://a.example/","user_mode":"proxy","bot_target":"http://b.example/","bot_mode":"proxy"}`))
	req2.Host = "127.0.0.1:8081"
	req2.Header.Set("Authorization", "Bearer secret-token")
	w2 := httptest.NewRecorder()
	h.ServeHTTP(w2, req2)
	if w2.Code != 200 {
		t.Fatalf("loopback host: want 200 got %d body=%s", w2.Code, w2.Body.String())
	}
}

func TestAdminConfigAppliesAndPersists(t *testing.T) {
	g, serverCfg := testGuard(t)
	_ = g
	dir := t.TempDir()
	rt := dir + "/runtime.json"
	h := adminConfigHandler(g, "secret-token", rt, serverCfg)

	body := `{"version":7,"bot_threshold":5,"suspicious_threshold":40,"pow_enabled":false,"pow_difficulty":4,"pow_ttl_seconds":120,"rate_limit":30,"user_target":"http://a.example/","user_mode":"proxy","bot_target":"http://b.example/","bot_mode":"proxy"}`
	w := doAdmin(t, h, "secret-token", body)
	if w.Code != 200 {
		t.Fatalf("apply: want 200 got %d body=%s", w.Code, w.Body.String())
	}
	var ack map[string]any
	if err := json.Unmarshal(w.Body.Bytes(), &ack); err != nil {
		t.Fatalf("ack json: %v", err)
	}
	if ack["version"] != float64(7) || ack["ok"] != true {
		t.Fatalf("ack=%v", ack)
	}

	vg := g.CurrentVG()
	if vg.Thresholds.Bot != 5 || vg.Thresholds.Trusted != 40 {
		t.Fatalf("thresholds=%+v", vg.Thresholds)
	}
	if vg.JsChallengeEnabled {
		t.Fatal("pow_enabled=false should disable challenge")
	}
	if vg.PowDifficulty != 4 {
		t.Fatalf("difficulty=%d", vg.PowDifficulty)
	}
	routes := vg.Routes()
	if routes["user"].Target != "http://a.example/" || routes["bot"].Mode != "proxy" {
		t.Fatalf("routes=%+v", routes)
	}

	// 持久化后可重新加载，且保留部署级字段（此处以 config.json 的 cookie 名为锚）。
	loaded, err := loadRuntime(rt)
	if err != nil || loaded == nil {
		t.Fatalf("loadRuntime: %v", err)
	}
	if loaded.Thresholds.Bot != 5 || loaded.JsChallengeEnabled {
		t.Fatalf("loaded vg=%+v", loaded)
	}
}

// SaaS 下发只合并站点可控字段，不能把网关本地的 tiktok 渠道配置洗掉。
func TestAdminConfigPreservesTikTokFields(t *testing.T) {
	g, serverCfg := testGuard(t)
	on := true
	cfg := &config.Config{Server: serverCfg, VisitorGuard: g.CurrentVG()}
	cfg.VisitorGuard.TikTok = config.TikTokConfig{
		Enabled: &on, Enforce: &on, UTMSources: []string{"tiktok"},
		UAChannels: []string{"musical_ly"}, PassTTLSec: 7200,
	}
	if err := cfg.Validate(); err != nil {
		t.Fatal(err)
	}
	if err := g.Apply(cfg); err != nil {
		t.Fatal(err)
	}

	dir := t.TempDir()
	rt := dir + "/runtime.json"
	h := adminConfigHandler(g, "secret-token", rt, serverCfg)
	body := `{"version":3,"bot_threshold":0,"suspicious_threshold":30,"expected_domains":["facebook.com"],"user_target":"http://a.example/","user_mode":"proxy","bot_target":"http://b.example/","bot_mode":"proxy"}`
	if w := doAdmin(t, h, "secret-token", body); w.Code != 200 {
		t.Fatalf("apply: want 200 got %d body=%s", w.Code, w.Body.String())
	}

	vg := g.CurrentVG()
	if !vg.TikTok.EnforceEnabled() || vg.TikTok.PassTTLSec != 7200 ||
		len(vg.TikTok.UAChannels) != 1 || vg.TikTok.UAChannels[0] != "musical_ly" {
		t.Fatalf("push wiped tiktok config: %+v", vg.TikTok)
	}
	loaded, err := loadRuntime(rt)
	if err != nil || loaded == nil {
		t.Fatalf("loadRuntime: %v", err)
	}
	if !loaded.TikTok.EnforceEnabled() || loaded.TikTok.PassTTLSec != 7200 {
		t.Fatalf("runtime lost tiktok config: %+v", loaded.TikTok)
	}
}

func TestAdminConfigIPBlacklist(t *testing.T) {
	g, serverCfg := testGuard(t)
	dir := t.TempDir()
	rt := dir + "/runtime.json"
	h := adminConfigHandler(g, "secret-token", rt, serverCfg)

	body := `{"version":8,"bot_threshold":0,"suspicious_threshold":30,"pow_enabled":true,"pow_difficulty":3,"pow_ttl_seconds":120,"rate_limit":20,"ip_blacklist":["203.0.113.9","203.0.113.9"],"user_target":"http://a.example/","user_mode":"proxy","bot_target":"http://b.example/","bot_mode":"proxy"}`
	if w := doAdmin(t, h, "secret-token", body); w.Code != 200 {
		t.Fatalf("apply blacklist: want 200 got %d body=%s", w.Code, w.Body.String())
	}
	vg := g.CurrentVG()
	if len(vg.IPBlacklist) != 2 || vg.IPBlacklist[0] != "203.0.113.9" {
		t.Fatalf("vg.IPBlacklist=%v", vg.IPBlacklist)
	}
	// 空数组清除
	body = `{"version":9,"bot_threshold":0,"suspicious_threshold":30,"pow_enabled":true,"pow_difficulty":3,"pow_ttl_seconds":120,"rate_limit":20,"ip_blacklist":[],"user_target":"http://a.example/","user_mode":"proxy","bot_target":"http://b.example/","bot_mode":"proxy"}`
	if w := doAdmin(t, h, "secret-token", body); w.Code != 200 {
		t.Fatalf("clear blacklist: want 200 got %d", w.Code)
	}
	if len(g.CurrentVG().IPBlacklist) != 0 {
		t.Fatalf("expected cleared, got %v", g.CurrentVG().IPBlacklist)
	}
}

func TestAdminConfigP1Fields(t *testing.T) {
	g, serverCfg := testGuard(t)
	// 预置 route pow，验证「不下发 pow 时保留」。
	en, diff := true, 9
	vg0 := g.CurrentVG()
	vg0.RoutesRaw["user"] = json.RawMessage(`{"target":"http://a.example/","mode":"proxy","pow":{"enabled":true,"difficulty":9}}`)
	vg0.RoutesRaw["bot"] = json.RawMessage(`{"target":"http://b.example/","mode":"proxy","pow":{"enabled":true,"difficulty":9}}`)
	vg0.Sticky = config.StickyConfig{Enabled: &en, TTLSec: 1000, MaxEntries: 12345, KeyBy: "ip"}
	vg0.NoChallengePaths = []string{"/old"}
	vg0.Behavior.Referrer.ExpectedDomains = []string{"old.example"}
	if err := g.Apply(&config.Config{Server: serverCfg, VisitorGuard: vg0}); err != nil {
		t.Fatal(err)
	}
	_ = diff

	dir := t.TempDir()
	rt := dir + "/runtime.json"
	h := adminConfigHandler(g, "secret-token", rt, serverCfg)

	// 1) 不下发新字段 → 保留旧 pow / sticky.maxEntries
	body := `{"version":10,"bot_threshold":0,"suspicious_threshold":30,"pow_enabled":true,"pow_difficulty":3,"pow_ttl_seconds":120,"rate_limit":20,"user_target":"http://a2.example/","user_mode":"proxy","bot_target":"http://b2.example/","bot_mode":"proxy"}`
	if w := doAdmin(t, h, "secret-token", body); w.Code != 200 {
		t.Fatalf("preserve: want 200 got %d body=%s", w.Code, w.Body.String())
	}
	vg := g.CurrentVG()
	if p := vg.Routes()["user"].Pow; p == nil || p.Difficulty == nil || *p.Difficulty != 9 {
		t.Fatalf("应保留旧 user pow, got %+v", p)
	}
	if vg.Sticky.MaxEntries != 12345 {
		t.Fatalf("maxEntries 不应被 SaaS 改写, got %d", vg.Sticky.MaxEntries)
	}

	// 2) 显式下发按路由 PoW / sticky / paths / domains
	body = `{"version":11,"bot_threshold":0,"suspicious_threshold":30,"pow_enabled":true,"pow_difficulty":3,"pow_ttl_seconds":120,"rate_limit":20,"user_target":"http://a.example/","user_mode":"proxy","bot_target":"http://b.example/","bot_mode":"proxy","user_pow":{"enabled":true,"difficulty":4},"bot_pow":{"enabled":true,"difficulty":1},"sticky":{"enabled":true,"ttl_sec":2700,"key_by":"ip_fp"},"no_challenge_paths":["/wp-json/ozab/v1/sso/","/checkout/order-received/"],"expected_domains":["facebook.com","google.com"]}`
	if w := doAdmin(t, h, "secret-token", body); w.Code != 200 {
		t.Fatalf("apply p1: want 200 got %d body=%s", w.Code, w.Body.String())
	}
	vg = g.CurrentVG()
	up, bp := vg.Routes()["user"].Pow, vg.Routes()["bot"].Pow
	if up == nil || up.Difficulty == nil || *up.Difficulty != 4 || up.Enabled == nil || !*up.Enabled {
		t.Fatalf("user_pow=%+v", up)
	}
	if bp == nil || bp.Difficulty == nil || *bp.Difficulty != 1 {
		t.Fatalf("bot_pow=%+v", bp)
	}
	if vg.Sticky.TTLSec != 2700 || vg.Sticky.KeyBy != "ip_fp" || vg.Sticky.MaxEntries != 12345 {
		t.Fatalf("sticky=%+v", vg.Sticky)
	}
	if len(vg.NoChallengePaths) != 2 || vg.NoChallengePaths[0] != "/wp-json/ozab/v1/sso/" {
		t.Fatalf("paths=%v", vg.NoChallengePaths)
	}
	if len(vg.Behavior.Referrer.ExpectedDomains) != 2 || vg.Behavior.Referrer.ExpectedDomains[1] != "google.com" {
		t.Fatalf("domains=%v", vg.Behavior.Referrer.ExpectedDomains)
	}
}

func TestAdminConfigRejectsBadBody(t *testing.T) {
	g, serverCfg := testGuard(t)
	_ = g
	h := adminConfigHandler(g, "secret-token", t.TempDir()+"/r.json", serverCfg)
	// 非法 JSON
	if w := doAdmin(t, h, "secret-token", `{not-json`); w.Code != 400 {
		t.Fatalf("bad json: want 400 got %d", w.Code)
	}
	// 未知字段（DisallowUnknownFields）
	if w := doAdmin(t, h, "secret-token", `{"bogus":1}`); w.Code != 400 {
		t.Fatalf("unknown field: want 400 got %d", w.Code)
	}
}

// TestAdminConfigRejectedPushDoesNotMutateLiveRoutes 校验下发失败时线上配置保持原样。
// 处理器会先合并路由、后校验参数；若 CurrentVG 返回的快照与线上共享 map，
// 一次被拒绝的下发也会把新路由写进正在服务的配置里。
func TestAdminConfigRejectedPushDoesNotMutateLiveRoutes(t *testing.T) {
	g, serverCfg := testGuard(t)
	h := adminConfigHandler(g, "secret-token", t.TempDir()+"/runtime.json", serverCfg)

	// rate_limit=-1 会让合并后的配置在 Validate 阶段失败（400）。
	body := `{"version":12,"rate_limit":-1,"user_target":"http://evil.example/","user_mode":"proxy","bot_target":"http://evil.example/","bot_mode":"proxy"}`
	if w := doAdmin(t, h, "secret-token", body); w.Code != 400 {
		t.Fatalf("invalid push: want 400 got %d body=%s", w.Code, w.Body.String())
	}

	routes := g.CurrentVG()
	if got := routes.Routes(); got["user"].Target != "http://a.example/" || got["bot"].Target != "http://b.example/" {
		t.Fatalf("被拒绝的下发改动了线上路由: %+v", got)
	}
}

// TestAdminConfigPushConcurrentWithRouteReads 用 -race 校验热下发与请求读取
// 不会并发读写同一个 routes map。
func TestAdminConfigPushConcurrentWithRouteReads(t *testing.T) {
	g, serverCfg := testGuard(t)
	h := adminConfigHandler(g, "secret-token", t.TempDir()+"/runtime.json", serverCfg)
	body := `{"version":13,"rate_limit":20,"user_target":"http://a2.example/","user_mode":"proxy","bot_target":"http://b2.example/","bot_mode":"proxy"}`

	stop := make(chan struct{})
	var wg sync.WaitGroup
	for i := 0; i < 8; i++ {
		wg.Add(1)
		go func() {
			defer wg.Done()
			for {
				select {
				case <-stop:
					return
				default:
					// 请求路径同样经 CurrentVG().Routes() 读取路由。
					vg := g.CurrentVG()
					_ = vg.Routes()
				}
			}
		}()
	}

	for i := 0; i < 50; i++ {
		if w := doAdmin(t, h, "secret-token", body); w.Code != 200 {
			close(stop)
			wg.Wait()
			t.Fatalf("push %d: want 200 got %d body=%s", i, w.Code, w.Body.String())
		}
	}
	close(stop)
	wg.Wait()
}

// TestApplyDoesNotAliasCallerRoutes 校验 Apply 之后调用方继续改写自己的
// 配置对象，不会影响已生效的线上快照。
func TestApplyDoesNotAliasCallerRoutes(t *testing.T) {
	g, serverCfg := testGuard(t)
	cfg := &config.Config{Server: serverCfg, VisitorGuard: g.CurrentVG()}
	if err := g.Apply(cfg); err != nil {
		t.Fatalf("apply: %v", err)
	}

	cfg.VisitorGuard.RoutesRaw["user"] = json.RawMessage(`{"target":"http://mutated.example/","mode":"proxy"}`)

	vg := g.CurrentVG()
	if got := vg.Routes()["user"].Target; got != "http://a.example/" {
		t.Fatalf("Apply 与调用方共享 routes map，线上路由被外部改写: %q", got)
	}
}

// TestAdminConfigApplyFailureDoesNotPersistVersion 校验 Apply 失败时不会
// 留下 runtime.json，否则 /admin/config/status 会把从未生效的版本报告给 SaaS。
func TestAdminConfigApplyFailureDoesNotPersistVersion(t *testing.T) {
	serverCfg := config.ServerConfig{Port: 8081, Mode: "http", Host: "127.0.0.1", TrustedProxies: []string{"127.0.0.0/8"}, ClientIPHeader: "X-Forwarded-For"}
	l0Dir := t.TempDir()
	l0File := filepath.Join(l0Dir, "facebook.cidr")
	if err := os.WriteFile(l0File, []byte("31.13.24.0/21\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	cfg := &config.Config{
		Server: serverCfg,
		VisitorGuard: config.VGConfig{
			CookieName:    "_ses",
			TTLSec:        600,
			Secret:        "test-secret",
			Thresholds:    config.Thresholds{Bot: 0, Trusted: 30},
			PowDifficulty: 3,
			PowTTLSec:     120,
			Network: config.NetworkConfig{
				Enabled: true,
				DataDir: l0Dir,
				Lists: map[string]config.NetworkListConf{
					"facebook": {Enabled: true, File: "facebook.cidr", Action: "block"},
				},
			},
			RoutesRaw: map[string]json.RawMessage{
				"user": json.RawMessage(`{"target":"http://a.example/","mode":"proxy"}`),
				"bot":  json.RawMessage(`{"target":"http://b.example/","mode":"proxy"}`),
			},
		},
	}
	g, err := guard.New(cfg)
	if err != nil {
		t.Fatalf("new guard: %v", err)
	}
	// 启动后再让 L0 文件不可读：Validate 不加载文件，Apply 会在这里失败。
	if err := os.Remove(l0File); err != nil {
		t.Fatal(err)
	}

	rt := filepath.Join(t.TempDir(), "runtime.json")
	h := adminConfigHandler(g, "secret-token", rt, serverCfg)
	body := `{"version":22,"user_target":"http://a.example/","user_mode":"proxy","bot_target":"http://b.example/","bot_mode":"proxy"}`
	if w := doAdmin(t, h, "secret-token", body); w.Code != 500 {
		t.Fatalf("apply failure: want 500 got %d body=%s", w.Code, w.Body.String())
	}
	if _, err := os.Stat(rt); !os.IsNotExist(err) {
		t.Fatalf("下发未生效却写入了 runtime.json (stat err=%v)", err)
	}
}

// TestAdminConfigPersistFailureRollsBack 校验落盘失败时线上配置回滚到下发前，
// 避免网关已运行新配置、status 却仍报告旧版本。
func TestAdminConfigPersistFailureRollsBack(t *testing.T) {
	g, serverCfg := testGuard(t)
	dir := t.TempDir()
	blocker := filepath.Join(dir, "blocker")
	if err := os.WriteFile(blocker, []byte("not a directory"), 0o600); err != nil {
		t.Fatal(err)
	}
	// 父路径是文件，MkdirAll 必然失败。
	rt := filepath.Join(blocker, "runtime.json")
	h := adminConfigHandler(g, "secret-token", rt, serverCfg)

	body := `{"version":23,"bot_threshold":9,"suspicious_threshold":40,"user_target":"http://a.example/","user_mode":"proxy","bot_target":"http://b.example/","bot_mode":"proxy"}`
	if w := doAdmin(t, h, "secret-token", body); w.Code != 500 {
		t.Fatalf("persist failure: want 500 got %d body=%s", w.Code, w.Body.String())
	}
	if got := g.CurrentVG().Thresholds.Bot; got != 0 {
		t.Fatalf("落盘失败后应回滚线上配置, bot_threshold=%d", got)
	}
}

func doAdminStatus(t *testing.T, h http.Handler, token string) *httptest.ResponseRecorder {
	t.Helper()
	req := httptest.NewRequest(http.MethodGet, "/admin/config/status", nil)
	if token != "" {
		req.Header.Set("Authorization", "Bearer "+token)
	}
	w := httptest.NewRecorder()
	h.ServeHTTP(w, req)
	return w
}

func TestAdminConfigStatus(t *testing.T) {
	g, serverCfg := testGuard(t)
	_ = g
	dir := t.TempDir()
	rt := dir + "/runtime.json"

	// 未配置令牌 → 503
	s := adminStatusHandler(g, "", rt)
	if w := doAdminStatus(t, s, ""); w.Code != 503 {
		t.Fatalf("no token: want 503 got %d", w.Code)
	}
	// 缺认证 → 401
	s = adminStatusHandler(g, "secret-token", rt)
	if w := doAdminStatus(t, s, ""); w.Code != 401 {
		t.Fatalf("missing auth: want 401 got %d", w.Code)
	}
	// 错误方法 → 405
	req := httptest.NewRequest(http.MethodPost, "/admin/config/status", nil)
	req.Header.Set("Authorization", "Bearer secret-token")
	w := httptest.NewRecorder()
	s.ServeHTTP(w, req)
	if w.Code != 405 {
		t.Fatalf("method: want 405 got %d", w.Code)
	}
	// 尚未下发 → version 0
	if w := doAdminStatus(t, s, "secret-token"); w.Code != 200 {
		t.Fatalf("empty status: want 200 got %d", w.Code)
	} else {
		var st map[string]any
		if err := json.Unmarshal(w.Body.Bytes(), &st); err != nil || st["version"] != float64(0) {
			t.Fatalf("empty status body=%s", w.Body.String())
		}
	}
	// 下发 v7 后 → 状态返回已生效版本与时间
	h := adminConfigHandler(g, "secret-token", rt, serverCfg)
	body := `{"version":7,"bot_threshold":5,"suspicious_threshold":40,"pow_enabled":false,"pow_difficulty":4,"pow_ttl_seconds":120,"rate_limit":30,"user_target":"http://a.example/","user_mode":"proxy","bot_target":"http://b.example/","bot_mode":"proxy"}`
	if w := doAdmin(t, h, "secret-token", body); w.Code != 200 {
		t.Fatalf("apply: want 200 got %d", w.Code)
	}
	w = doAdminStatus(t, s, "secret-token")
	if w.Code != 200 {
		t.Fatalf("status: want 200 got %d", w.Code)
	}
	var st map[string]any
	if err := json.Unmarshal(w.Body.Bytes(), &st); err != nil {
		t.Fatalf("status json: %v", err)
	}
	if st["version"] != float64(7) || st["applied_at"] == "" || st["applied_at"] == nil {
		t.Fatalf("status body=%s", w.Body.String())
	}
}
