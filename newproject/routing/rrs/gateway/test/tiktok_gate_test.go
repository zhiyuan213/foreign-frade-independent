// Package test 覆盖同入口 TikTok 渠道识别与 ttclid 门控。
package test

import (
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"io"
	"net/http"
	"strings"
	"testing"
	"time"

	"rrs/internal/config"
	"rrs/internal/pow"
)

const (
	tiktokUA = "Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 musical_ly_2023.5.0"
	// 一条形态上合格、但不是宏/占位的 ttclid 样本。
	validTTCLID = "E.C.P.abcdef1234567890ghijkl"
)

// tiktokHeaders 模拟 TikTok 站内 WebView 的页面导航。
func tiktokHeaders() http.Header {
	h := browserHeaders()
	h.Set("User-Agent", tiktokUA)
	return h
}

func boolPtr(b bool) *bool { return &b }

// applyTikTok 打开 TikTok 门控（enforce）并可选关闭渠道识别。
func applyTikTok(t *testing.T, e *testEnv, enforce bool) {
	t.Helper()
	e.cfg.VisitorGuard.TikTok.Enforce = boolPtr(enforce)
	if err := e.guard.Apply(e.cfg); err != nil {
		t.Fatalf("apply tiktok: %v", err)
	}
}

func responseBody(t *testing.T, resp *http.Response) string {
	t.Helper()
	defer resp.Body.Close()
	b, _ := io.ReadAll(resp.Body)
	return string(b)
}

// 渠道内无 ttclid 的页面导航：enforce 时必须直达 B，且不能卡在 bot PoW。
func TestTikTokGate_NoTTCLIDHardDivertToB(t *testing.T) {
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	applyTikTok(t, e, true)

	resp := doReq(t, "GET", e.srv.URL+"/", tiktokHeaders(), "")
	body := responseBody(t, resp)
	if g := resp.Header.Get("X-Visitor-Group"); g != "cloak" {
		t.Fatalf("group=%s body=%s reasons=%s", g, body, resp.Header.Get("X-Visitor-Reasons"))
	}
	if !strings.Contains(body, "UPSTREAM-B") {
		t.Fatalf("gated request must reach B, body=%s", body)
	}
	reasons := resp.Header.Get("X-Visitor-Reasons")
	if !strings.Contains(reasons, "tiktok_channel") || !strings.Contains(reasons, "tiktok_gate_no_ttclid") {
		t.Fatalf("reasons=%s", reasons)
	}
	if strings.Contains(reasons, "bot_route_challenge") {
		t.Fatalf("hard gate must skip bot PoW, reasons=%s", reasons)
	}
	if setCookie := resp.Header.Get("Set-Cookie"); strings.Contains(setCookie, "_rrs_tiktok_pass=") {
		t.Fatalf("gated request must not mint a pass cookie: %s", setCookie)
	}
}

// 渠道内有合格 ttclid：不因门控放行，继续走评分（移动端典型是挑战）。
func TestTikTokGate_ValidTTCLIDStillScored(t *testing.T) {
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	applyTikTok(t, e, true)

	resp := doReq(t, "GET", e.srv.URL+"/?ttclid="+validTTCLID+"&utm_source=tiktok", tiktokHeaders(), "")
	body := responseBody(t, resp)
	if g := resp.Header.Get("X-Visitor-Group"); g != "challenge" {
		t.Fatalf("group=%s body=%s reasons=%s", g, body, resp.Header.Get("X-Visitor-Reasons"))
	}
	reasons := resp.Header.Get("X-Visitor-Reasons")
	if !strings.Contains(reasons, "tiktok_ttclid") || strings.Contains(reasons, "tiktok_gate_no_ttclid") {
		t.Fatalf("reasons=%s", reasons)
	}
}

// 观察模式只打 reason，不改变路由。
func TestTikTokGate_ObservationKeepsRouting(t *testing.T) {
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	applyTikTok(t, e, false)

	resp := doReq(t, "GET", e.srv.URL+"/", tiktokHeaders(), "")
	body := responseBody(t, resp)
	if g := resp.Header.Get("X-Visitor-Group"); g != "challenge" {
		t.Fatalf("observation must not change routing: group=%s body=%s", g, body)
	}
	reasons := resp.Header.Get("X-Visitor-Reasons")
	if !strings.Contains(reasons, "tiktok_gate_would_block") || strings.Contains(reasons, "tiktok_gate_no_ttclid") {
		t.Fatalf("reasons=%s", reasons)
	}
}

// 已通过 PoW 的真人：即使无 ttclid 也必须进 A，并签发过门凭证。
func TestTikTokGate_VerifiedCookiePassesAndMints(t *testing.T) {
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	applyTikTok(t, e, true)

	token, err := pow.SignToken(e.cfg.VisitorGuard.Secret, pow.PurposeVerified, "visitor", 600, time.Now())
	if err != nil {
		t.Fatal(err)
	}
	h := tiktokHeaders()
	h.Set("Cookie", e.cfg.VisitorGuard.CookieName+"="+token)
	resp := doReq(t, "GET", e.srv.URL+"/", h, "")
	body := responseBody(t, resp)
	if g := resp.Header.Get("X-Visitor-Group"); g != "ad" {
		t.Fatalf("verified TikTok user must reach A: group=%s body=%s", g, body)
	}
	if setCookie := resp.Header.Get("Set-Cookie"); !strings.Contains(setCookie, "_rrs_tiktok_pass=") {
		t.Fatalf("verified TikTok user should get a pass cookie, got %q", setCookie)
	}
	if r := resp.Header.Get("X-Visitor-Reasons"); strings.Contains(r, "tiktok_gate_no_ttclid") {
		t.Fatalf("verified user must not be gated: %s", r)
	}
}

// 持有过门凭证的内部导航：不再被门控。
func TestTikTokGate_PassCookieBypassesGate(t *testing.T) {
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	applyTikTok(t, e, true)

	token, err := pow.SignToken(e.cfg.VisitorGuard.Secret, pow.PurposeTikTokPass, "tiktok", 3600, time.Now())
	if err != nil {
		t.Fatal(err)
	}
	h := tiktokHeaders()
	h.Set("Cookie", "_rrs_tiktok_pass="+token)
	resp := doReq(t, "GET", e.srv.URL+"/product", h, "")
	body := responseBody(t, resp)
	if g := resp.Header.Get("X-Visitor-Group"); g != "challenge" {
		t.Fatalf("pass cookie should fall back to normal scoring: group=%s body=%s", g, body)
	}
	if r := resp.Header.Get("X-Visitor-Reasons"); strings.Contains(r, "tiktok_gate_no_ttclid") {
		t.Fatalf("pass cookie must bypass gate: %s", r)
	}
}

// 支付回跳优先于门控：无 ttclid 也必须进 A。
func TestTikTokGate_PaymentReturnGoesA(t *testing.T) {
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	applyTikTok(t, e, true)

	state := strings.Repeat("ab", 32)
	resp := doReq(t, "GET", e.srv.URL+"/?ozpb_return=390&ozpb_state="+state, tiktokHeaders(), "")
	body := responseBody(t, resp)
	if g := resp.Header.Get("X-Visitor-Group"); g != "ad" {
		t.Fatalf("payment return must reach A: group=%s body=%s", g, body)
	}
	if r := resp.Header.Get("X-Visitor-Reasons"); strings.Contains(r, "tiktok_gate_no_ttclid") {
		t.Fatalf("payment return must win over gate: %s", r)
	}
}

// 与 WordPress payment-bridge 共用的签名算法（hash_hmac('sha256', ..., secret)）。
func paymentSig(secret, canonical string) string {
	mac := hmac.New(sha256.New, []byte(secret))
	_, _ = mac.Write([]byte(canonical))
	return hex.EncodeToString(mac.Sum(nil))
}

// 配置共享密钥后：带正确签名的支付回跳仍优先于门控。
func TestTikTokGate_SignedPaymentReturnGoesA(t *testing.T) {
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	const secret = "test-payment-secret-0123456789"
	e.cfg.Server.PaymentReturnSecret = secret
	applyTikTok(t, e, true)

	state := strings.Repeat("ab", 32)
	sig := paymentSig(secret, "return|390|"+state)
	resp := doReq(t, "GET", e.srv.URL+"/?ozpb_return=390&ozpb_state="+state+"&ozpb_sig="+sig, tiktokHeaders(), "")
	body := responseBody(t, resp)
	if g := resp.Header.Get("X-Visitor-Group"); g != "ad" {
		t.Fatalf("signed payment return must reach A: group=%s body=%s", g, body)
	}
}

// 配置共享密钥后：无签名/坏签名的回跳不再享受豁免，TikTok 渠道按门控进 B。
func TestTikTokGate_UnsignedPaymentReturnIsGated(t *testing.T) {
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	e.cfg.Server.PaymentReturnSecret = "test-payment-secret-0123456789"
	applyTikTok(t, e, true)

	state := strings.Repeat("ab", 32)
	for _, q := range []string{
		"/?ozpb_return=390&ozpb_state=" + state,
		"/?ozpb_return=390&ozpb_state=" + state + "&ozpb_sig=" + strings.Repeat("0", 64),
	} {
		resp := doReq(t, "GET", e.srv.URL+q, tiktokHeaders(), "")
		body := responseBody(t, resp)
		if g := resp.Header.Get("X-Visitor-Group"); g != "cloak" {
			t.Fatalf("%s: unsigned return must be gated: group=%s body=%s", q, g, body)
		}
		if r := resp.Header.Get("X-Visitor-Reasons"); !strings.Contains(r, "tiktok_gate_no_ttclid") {
			t.Fatalf("%s: reasons=%s", q, r)
		}
	}
}

// 轮换期：上一版密钥签出的旧链接仍然可用。
func TestTikTokGate_PreviousPaymentSecretAccepted(t *testing.T) {
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	const oldSecret = "test-payment-secret-0123456789"
	e.cfg.Server.PaymentReturnSecret = "new-payment-secret-0123456789"
	e.cfg.Server.PaymentReturnSecretPrevious = oldSecret
	applyTikTok(t, e, true)

	state := strings.Repeat("ab", 32)
	sig := paymentSig(oldSecret, "return|390|"+state)
	resp := doReq(t, "GET", e.srv.URL+"/?ozpb_return=390&ozpb_state="+state+"&ozpb_sig="+sig, tiktokHeaders(), "")
	body := responseBody(t, resp)
	if g := resp.Header.Get("X-Visitor-Group"); g != "ad" {
		t.Fatalf("previous secret link must reach A: group=%s body=%s", g, body)
	}
}

// 显式 noChallengePaths（如付款成功页）同样优先于门控。
func TestTikTokGate_NoChallengePathGoesA(t *testing.T) {
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	e.cfg.VisitorGuard.NoChallengePaths = []string{"/checkout/order-received/"}
	applyTikTok(t, e, true)

	resp := doReq(t, "GET", e.srv.URL+"/checkout/order-received/1", tiktokHeaders(), "")
	body := responseBody(t, resp)
	if g := resp.Header.Get("X-Visitor-Group"); g != "ad" {
		t.Fatalf("noChallengePath must reach A: group=%s body=%s", g, body)
	}
	if r := resp.Header.Get("X-Visitor-Reasons"); strings.Contains(r, "tiktok_gate_no_ttclid") {
		t.Fatalf("noChallengePath must win over gate: %s", r)
	}
}

// 门控只作用于页面导航：子资源不因渠道被硬送 B。
func TestTikTokGate_SubresourceNotGated(t *testing.T) {
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	applyTikTok(t, e, true)

	h := tiktokHeaders()
	h.Set("Sec-Fetch-Dest", "script")
	h.Set("Sec-Fetch-Mode", "no-cors")
	h.Set("Accept", "*/*")
	resp := doReq(t, "GET", e.srv.URL+"/app.js", h, "")
	_ = responseBody(t, resp)
	reasons := resp.Header.Get("X-Visitor-Reasons")
	if strings.Contains(reasons, "tiktok_gate_no_ttclid") {
		t.Fatalf("subresource must not be gated: %s", reasons)
	}
	if !strings.Contains(reasons, "tiktok_channel") {
		t.Fatalf("subresource should still carry channel label: %s", reasons)
	}
}

// 同入口的普通/Meta/Google 流量零变化。
func TestTikTokGate_MetaGoogleTrafficUntouched(t *testing.T) {
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	applyTikTok(t, e, true)

	for _, h := range []http.Header{browserHeaders(), func() http.Header {
		x := browserHeaders()
		x.Set("User-Agent", "Mozilla/5.0 (iPhone) [FBAN/FBIOS;FBAV/400.0]")
		return x
	}()} {
		resp := doReq(t, "GET", e.srv.URL+"/?utm_source=facebook", h, "")
		_ = responseBody(t, resp)
		if g := resp.Header.Get("X-Visitor-Group"); g != "challenge" {
			t.Fatalf("non-TikTok traffic changed: group=%s reasons=%s", g, resp.Header.Get("X-Visitor-Reasons"))
		}
		if r := resp.Header.Get("X-Visitor-Reasons"); strings.Contains(r, "tiktok") {
			t.Fatalf("non-TikTok traffic labeled tiktok: %s", r)
		}
	}
}

// 关闭渠道识别后连 reason 都不出现。
func TestTikTokGate_DisabledDetectionNoChange(t *testing.T) {
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	e.cfg.VisitorGuard.TikTok.Enabled = boolPtr(false)
	applyTikTok(t, e, true)

	resp := doReq(t, "GET", e.srv.URL+"/", tiktokHeaders(), "")
	_ = responseBody(t, resp)
	if r := resp.Header.Get("X-Visitor-Reasons"); strings.Contains(r, "tiktok") {
		t.Fatalf("disabled detection still labeled: %s", r)
	}
}

// 门控硬证据必须压过「先前被粘成 user」的缓存，且不改写 sticky。
func TestTikTokGate_BeatsStickyUserCache(t *testing.T) {
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	e.cfg.VisitorGuard.Thresholds.Trusted = 5 // TikTok UA(+8) 即可进 user
	enableSticky(t, e.cfg, 2700, "ip_fp")
	applyTikTok(t, e, true)

	first := doReq(t, "GET", e.srv.URL+"/?ttclid="+validTTCLID, tiktokHeaders(), "")
	_ = responseBody(t, first)
	if g := first.Header.Get("X-Visitor-Group"); g != "ad" {
		t.Fatalf("first request should be user/A: group=%s reasons=%s", g, first.Header.Get("X-Visitor-Reasons"))
	}

	second := doReq(t, "GET", e.srv.URL+"/", tiktokHeaders(), "")
	body := responseBody(t, second)
	if g := second.Header.Get("X-Visitor-Group"); g != "cloak" {
		t.Fatalf("gate must beat sticky user cache: group=%s body=%s reasons=%s", g, body, second.Header.Get("X-Visitor-Reasons"))
	}
	reasons := second.Header.Get("X-Visitor-Reasons")
	if strings.Contains(reasons, "sticky_hit") {
		t.Fatalf("gated request must skip sticky: %s", reasons)
	}
}

// verified 过期不触发门控：允许重新挑战，避免把老访客直接送 B。
func TestTikTokGate_ExpiredVerifiedCanReverify(t *testing.T) {
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	applyTikTok(t, e, true)

	token, err := pow.SignToken(e.cfg.VisitorGuard.Secret, pow.PurposeVerified, "visitor", 600, time.Now().Add(-time.Hour))
	if err != nil {
		t.Fatal(err)
	}
	h := tiktokHeaders()
	h.Set("Cookie", e.cfg.VisitorGuard.CookieName+"="+token)
	resp := doReq(t, "GET", e.srv.URL+"/", h, "")
	_ = responseBody(t, resp)
	if g := resp.Header.Get("X-Visitor-Group"); g != "challenge" {
		t.Fatalf("expired verified should re-challenge, group=%s", g)
	}
	if r := resp.Header.Get("X-Visitor-Reasons"); strings.Contains(r, "tiktok_gate_no_ttclid") {
		t.Fatalf("expired verified must not be gated: %s", r)
	}
}

// 编译期确认 config 字段存在（避免测试误用旧结构）。
var _ = config.TikTokConfig{}

func TestTikTokObserveDoesNotSetPassCookie(t *testing.T) {
	e := newPowEnv(t, nil, nil)
	defer e.close()
	e.cfg.VisitorGuard.Thresholds.Trusted = 5
	applyTikTok(t, e, false)
	resp := doReq(t, "GET", e.srv.URL+"/", tiktokHeaders(), "")
	defer resp.Body.Close()
	for _, c := range resp.Cookies() {
		if c.Name == "_ttp" || c.Name == "_rrs_tiktok_pass" {
			t.Fatalf("observation set pass cookie %s", c.Name)
		}
	}
}

func TestTikTokGatePageAndResourceShareRoute(t *testing.T) {
	e := newPowEnv(t, nil, nil)
	defer e.close()
	e.cfg.VisitorGuard.Thresholds.Trusted = 5
	enableSticky(t, e.cfg, 2700, "ip_fp")
	applyTikTok(t, e, true)
	first := doReq(t, "GET", e.srv.URL+"/?ttclid="+validTTCLID, tiktokHeaders(), "")
	_ = responseBody(t, first)
	page := doReq(t, "GET", e.srv.URL+"/", tiktokHeaders(), "")
	if body := responseBody(t, page); !strings.Contains(body, "UPSTREAM-B") {
		t.Fatalf("page=%s", body)
	}
	h := tiktokHeaders()
	h.Set("Sec-Fetch-Dest", "script")
	h.Set("Sec-Fetch-Mode", "no-cors")
	h.Set("Accept", "*/*")
	asset := doReq(t, "GET", e.srv.URL+"/app.js", h, "")
	if body := responseBody(t, asset); !strings.Contains(body, "UPSTREAM-B") {
		t.Fatalf("asset=%s", body)
	}
}

func TestTikTokGateCacheClearsOnDisable(t *testing.T) {
	e := newPowEnv(t, nil, nil)
	defer e.close()
	e.cfg.VisitorGuard.Thresholds.Trusted = 5
	enableSticky(t, e.cfg, 2700, "ip_fp")
	applyTikTok(t, e, true)
	r := doReq(t, "GET", e.srv.URL+"/", tiktokHeaders(), "")
	_ = responseBody(t, r)
	applyTikTok(t, e, false)
	r = doReq(t, "GET", e.srv.URL+"/", tiktokHeaders(), "")
	if body := responseBody(t, r); !strings.Contains(body, "UPSTREAM-A") {
		t.Fatalf("after disable: %s", body)
	}
}

func TestTikTokObservationCounters(t *testing.T) {
	e := newPowEnv(t, nil, nil)
	defer e.close()
	applyTikTok(t, e, false)
	r := doReq(t, "GET", e.srv.URL+"/", tiktokHeaders(), "")
	_ = responseBody(t, r)
	stats := e.guard.TikTokStats()
	if stats["channel"] != 1 || stats["would_block"] != 1 || stats["enforced"] != 0 {
		t.Fatalf("stats=%v", stats)
	}
}

func TestTikTokGateCacheClearsForValidClick(t *testing.T) {
	e := newPowEnv(t, nil, nil)
	defer e.close()
	e.cfg.VisitorGuard.Thresholds.Trusted = 5
	enableSticky(t, e.cfg, 2700, "ip_fp")
	applyTikTok(t, e, true)
	r := doReq(t, "GET", e.srv.URL+"/", tiktokHeaders(), "")
	_ = responseBody(t, r)
	r = doReq(t, "GET", e.srv.URL+"/?ttclid="+validTTCLID, tiktokHeaders(), "")
	if body := responseBody(t, r); !strings.Contains(body, "UPSTREAM-A") {
		t.Fatalf("valid click remained blocked: %s", body)
	}
}
