package test

import (
	"io"
	"net/http"
	"strings"
	"testing"
	"time"

	"rrs/internal/pow"
)

// 已过 PoW 的访客即使高频访问也不应被「访问过于频繁」拦住（管理端资源密集）。
func TestRateLimit_VerifiedNotBlocked(t *testing.T) {
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	e.cfg.VisitorGuard.Behavior.RateLimit.Enabled = true
	e.cfg.VisitorGuard.Behavior.RateLimit.WindowSec = 60
	e.cfg.VisitorGuard.Behavior.RateLimit.MaxRequests = 5
	if err := e.guard.Apply(e.cfg); err != nil {
		t.Fatal(err)
	}
	token, err := pow.SignToken(e.cfg.VisitorGuard.Secret, pow.PurposeVerified, "visitor", 600, time.Now())
	if err != nil {
		t.Fatal(err)
	}
	h := browserHeaders()
	h.Set("Cookie", e.cfg.VisitorGuard.CookieName+"="+token)
	var lastG, lastBody string
	for i := 0; i < 12; i++ {
		resp := doReq(t, "GET", e.srv.URL+"/oz-admin/", h, "")
		b, _ := io.ReadAll(resp.Body)
		lastG = resp.Header.Get("X-Visitor-Group")
		lastBody = string(b)
		resp.Body.Close()
		if resp.StatusCode == http.StatusTooManyRequests || strings.Contains(lastBody, "访问过于频繁") {
			t.Fatalf("verified admin hit rate limit at i=%d group=%s", i, lastG)
		}
	}
	if lastG == "rate_limited" {
		t.Fatalf("group=%s", lastG)
	}
}

// 未验证访客仍会限流。
func TestRateLimit_UnverifiedStillBlocked(t *testing.T) {
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	e.cfg.VisitorGuard.Behavior.RateLimit.Enabled = true
	e.cfg.VisitorGuard.Behavior.RateLimit.WindowSec = 60
	e.cfg.VisitorGuard.Behavior.RateLimit.MaxRequests = 5
	// 避免首页挑战干扰：打普通路径用软 bot 非页面导航也可；这里用带 Accept 的 bot 打 /
	// 但 gated 会挑战。改打 /product 且关闭 sticky 干扰。
	e.cfg.VisitorGuard.GatedAdminPaths = []string{"/oz-login.php", "/oz-admin/"}
	if err := e.guard.Apply(e.cfg); err != nil {
		t.Fatal(err)
	}
	var sawLimit bool
	for i := 0; i < 20; i++ {
		resp := doReq(t, "GET", e.srv.URL+"/product", browserHeaders(), "")
		b, _ := io.ReadAll(resp.Body)
		resp.Body.Close()
		if resp.StatusCode == http.StatusTooManyRequests || strings.Contains(string(b), "访问过于频繁") ||
			resp.Header.Get("X-Visitor-Group") == "rate_limited" {
			sawLimit = true
			break
		}
	}
	if !sawLimit {
		t.Fatal("expected unverified traffic to hit rate limit")
	}
}
