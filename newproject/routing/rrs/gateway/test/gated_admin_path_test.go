package test

import (
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
	"time"

	"rrs/internal/pow"
)

// 软 bot 打旧 wp-login：必须走 B，不得进 A。
func TestLegacyAdmin_SoftBotGoesB(t *testing.T) {
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	resp := doReq(t, "GET", e.srv.URL+"/wp-login.php", pageNavBot(), "")
	body, _ := io.ReadAll(resp.Body)
	resp.Body.Close()
	if g := resp.Header.Get("X-Visitor-Group"); g != "cloak" {
		t.Fatalf("group=%s body=%s, want cloak", g, string(body))
	}
	if !strings.Contains(string(body), "UPSTREAM-B") {
		t.Fatalf("want B, body=%s", string(body))
	}
}

// suspect 无 cookie 打旧 wp-admin：走 B（不挑战、不进 A）。
func TestLegacyAdmin_SuspectGoesB(t *testing.T) {
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	resp := doReq(t, "GET", e.srv.URL+"/wp-admin/", browserHeaders(), "")
	body, _ := io.ReadAll(resp.Body)
	resp.Body.Close()
	if g := resp.Header.Get("X-Visitor-Group"); g != "cloak" {
		t.Fatalf("group=%s body=%s, want cloak", g, string(body))
	}
}

// verified 访问旧路径：302 到 oz。
func TestLegacyAdmin_VerifiedRedirectsToGated(t *testing.T) {
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	token, err := pow.SignToken(e.cfg.VisitorGuard.Secret, pow.PurposeVerified, "visitor", 600, time.Now())
	if err != nil {
		t.Fatal(err)
	}
	h := browserHeaders()
	h.Set("Cookie", e.cfg.VisitorGuard.CookieName+"="+token)
	resp := doReq(t, "GET", e.srv.URL+"/wp-admin/index.php", h, "")
	body, _ := io.ReadAll(resp.Body)
	resp.Body.Close()
	if resp.StatusCode != http.StatusFound {
		t.Fatalf("status=%d body=%s", resp.StatusCode, string(body))
	}
	loc := resp.Header.Get("Location")
	if !strings.HasPrefix(loc, "/oz-admin/") {
		t.Fatalf("Location=%s, want /oz-admin/", loc)
	}
}

// 软 bot 页面导航打 oz-login：挑战（不得直达 A）；解出 PoW 前看不到 A。
func TestGatedAdmin_SoftBotPageNavChallenged(t *testing.T) {
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	resp := doReq(t, "GET", e.srv.URL+"/oz-login.php", pageNavBot(), "")
	body, _ := io.ReadAll(resp.Body)
	resp.Body.Close()
	if g := resp.Header.Get("X-Visitor-Group"); g != "challenge" {
		t.Fatalf("group=%s body=%s, want challenge", g, string(body))
	}
	if strings.Contains(string(body), "UPSTREAM-A") {
		t.Fatalf("must not reach A: %s", string(body))
	}
}

// suspect 打 oz-login：挑战。
func TestGatedAdmin_SuspectChallenged(t *testing.T) {
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	resp := doReq(t, "GET", e.srv.URL+"/oz-login.php", browserHeaders(), "")
	body, _ := io.ReadAll(resp.Body)
	resp.Body.Close()
	if g := resp.Header.Get("X-Visitor-Group"); g != "challenge" {
		t.Fatalf("group=%s body=%s, want challenge", g, string(body))
	}
}

// verified 打 oz-login：进 A，且上游收到 /wp-login.php。
func TestGatedAdmin_VerifiedMapsUpstream(t *testing.T) {
	var gotPath string
	mockA := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		gotPath = r.URL.Path
		w.Header().Set("Content-Type", "text/plain")
		_, _ = w.Write([]byte("UPSTREAM-A"))
	}))
	defer mockA.Close()
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	setRoutesPow(e.cfg, mockA.URL+"/", "proxy", map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1}, e.mockB.URL+"/", "proxy")
	if err := e.guard.Apply(e.cfg); err != nil {
		t.Fatal(err)
	}
	token, err := pow.SignToken(e.cfg.VisitorGuard.Secret, pow.PurposeVerified, "visitor", 600, time.Now())
	if err != nil {
		t.Fatal(err)
	}
	h := browserHeaders()
	h.Set("Cookie", e.cfg.VisitorGuard.CookieName+"="+token)
	resp := doReq(t, "GET", e.srv.URL+"/oz-login.php", h, "")
	body, _ := io.ReadAll(resp.Body)
	resp.Body.Close()
	if g := resp.Header.Get("X-Visitor-Group"); g != "ad" {
		t.Fatalf("group=%s body=%s", g, string(body))
	}
	if gotPath != "/wp-login.php" {
		t.Fatalf("upstream path=%s, want /wp-login.php", gotPath)
	}
}

// SSO establish 成功响应附带 vguard_ok。
func TestSSOEstablish_MintsVguard(t *testing.T) {
	mockA := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		http.SetCookie(w, &http.Cookie{Name: "wordpress_logged_in_abc", Value: "1", Path: "/"})
		http.Redirect(w, r, "/oz-admin/", http.StatusFound)
	}))
	defer mockA.Close()
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	setRoutesPow(e.cfg, mockA.URL+"/", "proxy", map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1}, e.mockB.URL+"/", "proxy")
	if err := e.guard.Apply(e.cfg); err != nil {
		t.Fatal(err)
	}
	resp := doReq(t, "GET", e.srv.URL+"/wp-json/ozab/v1/sso/establish?ticket=x", pageNavBot(), "")
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusFound {
		t.Fatalf("status=%d", resp.StatusCode)
	}
	found := false
	for _, c := range resp.Header.Values("Set-Cookie") {
		if strings.HasPrefix(c, e.cfg.VisitorGuard.CookieName+"=") {
			found = true
			val := strings.SplitN(strings.Split(c, ";")[0], "=", 2)[1]
			if pow.VerifyToken(e.cfg.VisitorGuard.Secret, pow.PurposeVerified, val, time.Now()) == "" {
				t.Fatalf("vguard not verified: %s", c)
			}
		}
	}
	if !found {
		t.Fatalf("missing vguard Set-Cookie: %v", resp.Header.Values("Set-Cookie"))
	}
}

// 同 IP 先软 bot 再浏览器打 oz-login：不受 sticky 锁死，应挑战而非 B。
func TestGatedAdmin_NotStickyLockedByPriorBot(t *testing.T) {
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	_ = doReq(t, "GET", e.srv.URL+"/oz-login.php", pageNavBot(), "")
	resp := doReq(t, "GET", e.srv.URL+"/oz-login.php", browserHeaders(), "")
	body, _ := io.ReadAll(resp.Body)
	resp.Body.Close()
	if g := resp.Header.Get("X-Visitor-Group"); g != "challenge" {
		t.Fatalf("group=%s body=%s, want challenge (not sticky B)", g, string(body))
	}
}

// establish 失败（无 wordpress_logged_in）不发 vguard。
func TestSSOEstablish_FailedNoVguard(t *testing.T) {
	mockA := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		http.Redirect(w, r, "/oz-login.php?ozab_sso=0", http.StatusFound)
	}))
	defer mockA.Close()
	e := newPowEnv(t, map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1})
	defer e.close()
	setRoutesPow(e.cfg, mockA.URL+"/", "proxy", map[string]any{"enabled": true, "difficulty": 3}, map[string]any{"enabled": true, "difficulty": 1}, e.mockB.URL+"/", "proxy")
	if err := e.guard.Apply(e.cfg); err != nil {
		t.Fatal(err)
	}
	resp := doReq(t, "GET", e.srv.URL+"/wp-json/ozab/v1/sso/establish?ticket=bad", pageNavBot(), "")
	defer resp.Body.Close()
	for _, c := range resp.Header.Values("Set-Cookie") {
		if strings.HasPrefix(c, e.cfg.VisitorGuard.CookieName+"=") {
			t.Fatalf("must not mint vguard: %s", c)
		}
	}
}
