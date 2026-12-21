// Package test 覆盖支付回跳 / 显式 noChallengePaths / SSO 豁免。
// 旧 wp-login/wp-admin 门控见 gated_admin_path_test.go。
package test

import (
	"io"
	"strings"
	"testing"
)

// 显式 noChallengePaths（非 legacy/gated）仍可让 suspect 直达 A。
func TestNoChallengePath_CustomPathGoesA(t *testing.T) {
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	e.cfg.VisitorGuard.NoChallengePaths = []string{"/checkout/order-received/"}
	if err := e.guard.Apply(e.cfg); err != nil {
		t.Fatalf("apply: %v", err)
	}
	resp := doReq(t, "GET", e.srv.URL+"/checkout/order-received/1", browserHeaders(), "")
	body, _ := io.ReadAll(resp.Body)
	resp.Body.Close()
	if g := resp.Header.Get("X-Visitor-Group"); g != "ad" {
		t.Fatalf("group=%s body=%s, want ad", g, string(body))
	}
}

// SSO 路径：软 bot 跳过挑战进 A。
func TestSSOPath_SoftBotGoesA(t *testing.T) {
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	resp := doReq(t, "GET", e.srv.URL+"/wp-json/ozab/v1/sso/check", pageNavBot(), "")
	body, _ := io.ReadAll(resp.Body)
	resp.Body.Close()
	if g := resp.Header.Get("X-Visitor-Group"); g != "ad" {
		t.Fatalf("group=%s body=%s, want ad", g, string(body))
	}
	if strings.Contains(string(body), "UPSTREAM-B") {
		t.Fatalf("sso must reach A, got B")
	}
}

// 非豁免路径：suspect 仍挑战。
func TestNoChallengePath_NonExemptSuspectStillChallenged(t *testing.T) {
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	e.cfg.VisitorGuard.NoChallengePaths = []string{"/checkout/order-received/"}
	if err := e.guard.Apply(e.cfg); err != nil {
		t.Fatalf("apply: %v", err)
	}
	resp := doReq(t, "GET", e.srv.URL+"/product", browserHeaders(), "")
	body, _ := io.ReadAll(resp.Body)
	resp.Body.Close()
	if g := resp.Header.Get("X-Visitor-Group"); g != "challenge" {
		t.Fatalf("group=%s body=%s, want challenge", g, string(body))
	}
}

// 支付回跳 query（ozpb_return + 64-hex state）即使被评为软 bot，也跳过挑战并送 A。
func TestPaymentReturn_SoftBotGoesA(t *testing.T) {
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	state := strings.Repeat("ab", 32)
	resp := doReq(t, "GET", e.srv.URL+"/?ozpb_return=390&ozpb_state="+state, pageNavBot(), "")
	body, _ := io.ReadAll(resp.Body)
	resp.Body.Close()
	if g := resp.Header.Get("X-Visitor-Group"); g != "ad" {
		t.Fatalf("group=%s body=%s, want ad (A站)", g, string(body))
	}
	if strings.Contains(string(body), "UPSTREAM-B") {
		t.Fatalf("payment return must reach A, got B; body=%s", string(body))
	}
	if r := resp.Header.Get("X-Visitor-Reasons"); strings.Contains(r, "bot_route_challenge") {
		t.Fatalf("payment return must not challenge, reasons=%s", r)
	}
}

// 裸 ozpb_* 占位（无合法 token/state）不得跳过挑战，否则成斗篷旁路。
func TestPaymentReturn_BareFlagStillChallenged(t *testing.T) {
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	for _, path := range []string{"/?ozpb_pay=1", "/?ozpb_fly=1", "/?ozpb_return=390", "/?ozpb_return=390&ozpb_state=short"} {
		resp := doReq(t, "GET", e.srv.URL+path, pageNavBot(), "")
		body, _ := io.ReadAll(resp.Body)
		resp.Body.Close()
		if g := resp.Header.Get("X-Visitor-Group"); g == "ad" {
			t.Fatalf("%s must not skip cloak as ad; group=%s body=%s", path, g, string(body))
		}
		if r := resp.Header.Get("X-Visitor-Reasons"); strings.Contains(r, "no_challenge_user") || strings.Contains(r, "payment_return") {
			t.Fatalf("%s must not grant payment-return exemption, reasons=%s", path, r)
		}
	}
}
