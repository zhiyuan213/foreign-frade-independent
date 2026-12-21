// Package test 覆盖「按路由拆分 PoW 挑战」（A站严格 / B站轻挑战）的回归用例。
package test

import (
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"

	"rrs/internal/config"
)

// setRoutesPow 构造带 per-route pow 的 routes；pow 传 nil 表示该路由不显式配置 pow。
func setRoutesPow(cfg *config.Config, userTarget, userMode string, userPow, botPow map[string]any, botTarget, botMode string) {
	raw := func(target, mode string, pow map[string]any) json.RawMessage {
		obj := map[string]any{"target": target, "mode": mode}
		if pow != nil {
			obj["pow"] = pow
		}
		b, _ := json.Marshal(obj)
		return json.RawMessage(b)
	}
	cfg.VisitorGuard.RoutesRaw = map[string]json.RawMessage{
		"user": raw(userTarget, userMode, userPow),
		"bot":  raw(botTarget, botMode, botPow),
	}
}

// newPowEnv 构造带 mockA/mockB 上游与自定义 per-route pow 的测试环境。
func newPowEnv(t *testing.T, userPow, botPow map[string]any) *testEnv {
	t.Helper()
	mockA := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "text/plain")
		_, _ = w.Write([]byte("UPSTREAM-A"))
	}))
	mockB := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "text/plain")
		_, _ = w.Write([]byte("UPSTREAM-B"))
	}))
	cfg := mustLoadConfig(t)
	setRoutesPow(cfg, mockA.URL+"/", "proxy", userPow, botPow, mockB.URL+"/", "proxy")
	g := mustGuard(t, cfg)
	mux := http.NewServeMux()
	mux.HandleFunc("/", g.Middleware)
	srv := httptest.NewServer(mux)
	return &testEnv{srv: srv, guard: g, cfg: cfg, mockA: mockA, mockB: mockB}
}

// A站(user 路由)保持严格：suspect 挑战难度取 user 路由的 pow.difficulty。
func TestPerRoutePow_SuspectUsesUserDifficulty(t *testing.T) {
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	resp := doReq(t, "GET", e.srv.URL+"/", browserHeaders(), "")
	body, _ := io.ReadAll(resp.Body)
	resp.Body.Close()
	if g := resp.Header.Get("X-Visitor-Group"); g != "challenge" {
		t.Fatalf("group=%s body=%s", g, string(body))
	}
	if d := resp.Header.Get("X-Challenge-Difficulty"); d != "3" {
		t.Fatalf("user difficulty=%s, want 3", d)
	}
	if r := resp.Header.Get("X-Visitor-Reasons"); strings.Contains(r, "bot_route_challenge") {
		t.Fatalf("suspect should use user-route challenge, reasons=%s", r)
	}
}

// pageNavBot 构造一个「软 bot 且是页面导航」的请求：curl UA 判 bot，Accept 含
// text/html 使 IsPageNavigation() 为 true，从而触发 bot 路由的轻挑战路径。
func pageNavBot() http.Header {
	return http.Header{
		"User-Agent": []string{"curl/8.4.0"},
		"Accept":     []string{"text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8"},
	}
}

// B站轻挑战端到端：页面导航软 bot 拿到 difficulty=1 的挑战后，按该难度解题必须通过
// /ses/ok（不得因全局 powDifficulty=3 而 pow_failed）。
func TestPerRoutePow_SoftBotLightChallengeVerify(t *testing.T) {
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	// 全局难度保持 3，与 bot 路由 1 形成差，暴露 verify 绑错难度的回归。
	e.cfg.VisitorGuard.PowDifficulty = 3
	if err := e.guard.Apply(e.cfg); err != nil {
		t.Fatalf("apply: %v", err)
	}

	resp := doReq(t, "GET", e.srv.URL+"/", pageNavBot(), "")
	body, _ := io.ReadAll(resp.Body)
	resp.Body.Close()
	if g := resp.Header.Get("X-Visitor-Group"); g != "challenge" {
		t.Fatalf("group=%s body=%s", g, string(body))
	}
	if d := resp.Header.Get("X-Challenge-Difficulty"); d != "1" {
		t.Fatalf("bot difficulty=%s, want 1", d)
	}
	seed := extractBetween(string(body), `var SEED = "`, `"`)
	if seed == "" {
		t.Fatalf("no seed in body: %s", body)
	}
	nonce := findNonce(seed, 1)
	if nonce == "" {
		t.Fatal("failed to mine nonce at difficulty 1")
	}
	vbody, _ := json.Marshal(map[string]string{"seed": seed, "nonce": nonce})
	vresp := doReq(t, "POST", e.srv.URL+"/ses/ok", http.Header{"Content-Type": []string{"application/json"}}, string(vbody))
	vb, _ := io.ReadAll(vresp.Body)
	setCookie := vresp.Header.Get("Set-Cookie")
	vresp.Body.Close()
	if vresp.StatusCode != http.StatusOK {
		t.Fatalf("verify status=%d body=%s cookie=%q", vresp.StatusCode, string(vb), setCookie)
	}
	if setCookie == "" {
		t.Fatalf("expected verified Set-Cookie, body=%s", string(vb))
	}
	cookie := strings.Split(setCookie, ";")[0]
	h := pageNavBot()
	h.Set("Cookie", cookie)
	resp2 := doReq(t, "GET", e.srv.URL+"/", h, "")
	b2, _ := io.ReadAll(resp2.Body)
	resp2.Body.Close()
	// 已验证 cookie 应放行 user/ad（HardBlock 未命中），不得因失败标记走 cloak。
	if g := resp2.Header.Get("X-Visitor-Group"); g != "ad" {
		t.Fatalf("after verify group=%s body=%s", g, string(b2))
	}
	if !strings.Contains(string(b2), "UPSTREAM-A") {
		t.Fatalf("expected UPSTREAM-A after light PoW, body=%s", string(b2))
	}
}

// B站(bot 路由)轻挑战：软 bot 命中 bot.pow.enabled 时按低难度挑战，不直达安全站。
func TestPerRoutePow_SoftBotLightChallenge(t *testing.T) {
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	resp := doReq(t, "GET", e.srv.URL+"/", pageNavBot(), "")
	body, _ := io.ReadAll(resp.Body)
	resp.Body.Close()
	if g := resp.Header.Get("X-Visitor-Group"); g != "challenge" {
		t.Fatalf("group=%s body=%s", g, string(body))
	}
	if d := resp.Header.Get("X-Challenge-Difficulty"); d != "1" {
		t.Fatalf("bot difficulty=%s, want 1", d)
	}
	if r := resp.Header.Get("X-Visitor-Reasons"); !strings.Contains(r, "bot_route_challenge") {
		t.Fatalf("reasons=%s, want bot_route_challenge", r)
	}
	if strings.Contains(string(body), "UPSTREAM-B") {
		t.Fatalf("soft bot should be challenged, not dispatched to B; body=%s", string(body))
	}
}

// 未显式配置 bot.pow 时保持既有行为：软 bot 直达安全站(B站)，不挑战。
func TestPerRoutePow_BotPowUnsetDirectToB(t *testing.T) {
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, nil)
	defer e.close()
	resp := doReq(t, "GET", e.srv.URL+"/", pageNavBot(), "")
	body, _ := io.ReadAll(resp.Body)
	resp.Body.Close()
	if g := resp.Header.Get("X-Visitor-Group"); g != "cloak" {
		t.Fatalf("group=%s body=%s", g, string(body))
	}
	if !strings.Contains(string(body), "UPSTREAM-B") {
		t.Fatalf("expected UPSTREAM-B, body=%s", string(body))
	}
}

// 硬拦截 bot（站点 IP 黑名单）即使 bot.pow 开启也必须跳过挑战直达安全站（广告审核关键路径）。
func TestPerRoutePow_HardBlockBypassesBotChallenge(t *testing.T) {
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	// 站点单 IP 黑名单 → HardBlock（Network.Enabled=false 也生效）。
	e.cfg.VisitorGuard.IPBlacklist = []string{"1.2.3.4"}
	if err := e.guard.Apply(e.cfg); err != nil {
		t.Fatalf("apply blacklist: %v", err)
	}
	curl := http.Header{
		"User-Agent":     []string{"curl/8.4.0"},
		"Accept":         []string{"*/*"},
		"X-Forwarded-For": []string{"1.2.3.4"},
	}
	resp := doReq(t, "GET", e.srv.URL+"/", curl, "")
	body, _ := io.ReadAll(resp.Body)
	resp.Body.Close()
	if g := resp.Header.Get("X-Visitor-Group"); g != "cloak" {
		t.Fatalf("group=%s body=%s", g, string(body))
	}
	if !strings.Contains(string(body), "UPSTREAM-B") {
		t.Fatalf("hardblock bot must reach B directly, body=%s", string(body))
	}
	if r := resp.Header.Get("X-Visitor-Reasons"); !strings.Contains(r, "site_blacklist") {
		t.Fatalf("reasons=%s, want site_blacklist", r)
	}
}

// 路由级 pow 变更可热切换生效：bot 从「不挑战」切到「轻挑战」。
func TestPerRoutePow_ApplySwitchesBotChallenge(t *testing.T) {
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, nil)
	defer e.close()

	// 未开启 bot.pow：页面导航软 bot 直达 B站。
	resp1 := doReq(t, "GET", e.srv.URL+"/", pageNavBot(), "")
	b1, _ := io.ReadAll(resp1.Body)
	resp1.Body.Close()
	if g1 := resp1.Header.Get("X-Visitor-Group"); g1 != "cloak" {
		t.Fatalf("phase1 group=%s body=%s", g1, string(b1))
	}

	// 开启 bot.pow 轻挑战。
	e.cfg.VisitorGuard.RoutesRaw["bot"] = json.RawMessage(`{"target":"` + e.mockB.URL + `/","mode":"proxy","pow":{"enabled":true,"difficulty":2}}`)
	if err := e.guard.Apply(e.cfg); err != nil {
		t.Fatalf("apply bot pow: %v", err)
	}
	resp2 := doReq(t, "GET", e.srv.URL+"/", pageNavBot(), "")
	b2, _ := io.ReadAll(resp2.Body)
	resp2.Body.Close()
	if g2 := resp2.Header.Get("X-Visitor-Group"); g2 != "challenge" {
		t.Fatalf("phase2 group=%s body=%s", g2, string(b2))
	}
	if d2 := resp2.Header.Get("X-Challenge-Difficulty"); d2 != "2" {
		t.Fatalf("phase2 difficulty=%s, want 2", d2)
	}
}

// 确保 Guard.CurrentVG 的 routes 解析保留 per-route pow，供管理端合并下发不丢失。
func TestPerRoutePow_RoutesCarryPow(t *testing.T) {
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	vg := e.guard.CurrentVG()
	r := vg.Routes()
	user, ok := r["user"]
	if !ok || user.Pow == nil || user.Pow.Enabled == nil || *user.Pow.Enabled != true || user.Pow.Difficulty == nil || *user.Pow.Difficulty != 3 {
		t.Fatalf("user route pow missing: %+v", user)
	}
	bot, ok := r["bot"]
	if !ok || bot.Pow == nil || bot.Pow.Enabled == nil || *bot.Pow.Enabled != true || bot.Pow.Difficulty == nil || *bot.Pow.Difficulty != 1 {
		t.Fatalf("bot route pow missing: %+v", bot)
	}
}
