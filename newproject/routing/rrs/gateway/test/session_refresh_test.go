package test

import (
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"rrs/internal/guard"
	"rrs/internal/pow"
	"strings"
	"testing"
	"time"
)

func TestRefreshRouting(t *testing.T) {
	for _, tc := range []struct {
		name, token string
		status      int
		group       string
	}{
		{"expired", "expired", 200, "challenge"},
		{"forged", "forged", 200, "cloak"},
		{"challenge-purpose", "challenge", 200, "cloak"},
		{"too-old", "old", 200, "cloak"},
		{"grace-exact-end", "boundary", 200, "cloak"},
		{"grace-before-end", "within-boundary", 200, "challenge"},
	} {
		t.Run(tc.name, func(t *testing.T) {
			c := mustLoadConfig(t)
			c.VisitorGuard.Behavior.RateLimit.Enabled = false
			c.VisitorGuard.RoutesRaw = nil
			g := mustGuard(t, c)
			purpose := pow.PurposeVerified
			at := time.Now().Add(-time.Hour)
			if tc.token == "challenge" {
				purpose = pow.PurposeChallenge
			}
			if tc.token == "old" {
				at = time.Now().Add(-48 * time.Hour)
			}
			if tc.token == "boundary" {
				at = time.Now().Add(-24*time.Hour - 600*time.Second)
			}
			if tc.token == "within-boundary" {
				at = time.Now().Add(-24*time.Hour - 595*time.Second)
			}
			token, err := pow.SignToken(c.VisitorGuard.Secret, purpose, "visitor", 600, at)
			if err != nil {
				t.Fatal(err)
			}
			if tc.token == "forged" {
				token = "forged"
			}
			req := httptest.NewRequest("GET", "https://public-a.example.com/", nil)
			req.Header = browserHeaders()
			req.Header.Set("Referer", "https://untrusted.example/")
			req.AddCookie(&http.Cookie{Name: c.VisitorGuard.CookieName, Value: token})
			rr := httptest.NewRecorder()
			g.Middleware(rr, req)
			if rr.Code != tc.status || rr.Header().Get("X-Visitor-Group") != tc.group {
				t.Fatalf("status=%d group=%s", rr.Code, rr.Header().Get("X-Visitor-Group"))
			}
		})
	}
}

func TestOwnSiteRefreshRequiresChallenge(t *testing.T) {
	c := mustLoadConfig(t)
	c.VisitorGuard.Behavior.RateLimit.Enabled = false
	c.VisitorGuard.RoutesRaw = nil
	if err := json.Unmarshal([]byte(`{"referrer":{"siteDomains":["public-a.example.com","www.public-a.example.com"]}}`), &c.VisitorGuard.Behavior); err != nil {
		t.Fatal(err)
	}
	g := mustGuard(t, c)
	for _, host := range []string{"public-a.example.com", "www.public-a.example.com", "public-a.example.com.evil.example"} {
		req := httptest.NewRequest("GET", "https://public-a.example.com/", nil)
		req.Header = browserHeaders()
		req.Header.Set("Referer", "https://"+host+"/")
		rr := httptest.NewRecorder()
		g.Middleware(rr, req)
		want := "challenge"
		if strings.Contains(host, "evil") {
			want = "cloak"
		}
		if rr.Header().Get("X-Visitor-Group") != want {
			t.Errorf("host=%s group=%s want %s", host, rr.Header().Get("X-Visitor-Group"), want)
		}
	}
}

func TestPageRateLimitSeparateFromAssets(t *testing.T) {
	c := mustLoadConfig(t)
	c.VisitorGuard.Behavior.RateLimit.Enabled = true
	c.VisitorGuard.Behavior.RateLimit.MaxRequests = 2
	c.VisitorGuard.RoutesRaw = nil
	g, err := guard.New(c)
	if g != nil {
		g.UpstreamTransport = http.DefaultTransport
	}
	if err != nil {
		t.Fatal(err)
	}
	request := func(path, dest, ip string) *httptest.ResponseRecorder {
		req := httptest.NewRequest("GET", "https://public-a.example.com"+path, nil)
		req.Header = browserHeaders()
		req.Header.Set("Sec-Fetch-Dest", dest)
		req.RemoteAddr = ip + ":1234"
		if dest == "script" {
			req.Header.Set("Accept", "*/*")
		}
		rr := httptest.NewRecorder()
		g.Middleware(rr, req)
		io.Copy(io.Discard, rr.Result().Body)
		return rr
	}
	for i := 0; i < 10; i++ {
		request("/script.js", "script", "192.0.2.1")
	}
	for i := 0; i < 2; i++ {
		if r := request("/", "document", "192.0.2.1"); r.Header().Get("X-Visitor-Group") != "challenge" {
			t.Fatalf("assets consumed page quota: %d %s", r.Code, r.Header().Get("X-Visitor-Group"))
		}
	}
	if r := request("/", "document", "192.0.2.1"); r.Code != 429 || r.Header().Get("Retry-After") == "" {
		t.Fatalf("want explicit 429, got %d", r.Code)
	}
	if r := request("/", "document", "192.0.2.2"); r.Code != 200 {
		t.Fatalf("separate visitor limited: %d", r.Code)
	}
}

func TestExpiredCookieDoesNotAuthorizePostOrResources(t *testing.T) {
	c := mustLoadConfig(t)
	c.VisitorGuard.Behavior.RateLimit.Enabled = false
	c.VisitorGuard.RoutesRaw = nil
	token, _ := pow.SignToken(c.VisitorGuard.Secret, pow.PurposeVerified, "visitor", 600, time.Now().Add(-time.Hour))
	g := mustGuard(t, c)
	for _, tc := range []struct{ method, dest string }{{"POST", "document"}, {"GET", "script"}} {
		req := httptest.NewRequest(tc.method, "https://public-a.example.com/", nil)
		req.Header = browserHeaders()
		req.Header.Set("Sec-Fetch-Dest", tc.dest)
		req.AddCookie(&http.Cookie{Name: c.VisitorGuard.CookieName, Value: token})
		rr := httptest.NewRecorder()
		g.Middleware(rr, req)
		if rr.Code != 401 || rr.Header().Get("Cache-Control") != "no-store" {
			t.Fatalf("%s/%s got %d", tc.method, tc.dest, rr.Code)
		}
	}
}

func TestRetainedCookieStillExpiresCryptographically(t *testing.T) {
	e := newEnv(t, "proxy")
	defer e.close()
	body := verificationJSON(t, challengeSeed(t, e))
	before := time.Now()
	r := doReq(t, http.MethodPost, e.srv.URL+"/ses/ok", nil, body)
	defer r.Body.Close()
	if len(r.Cookies()) != 1 {
		t.Fatal("no cookie")
	}
	cookie := r.Cookies()[0]
	if int64(cookie.MaxAge) != e.cfg.VisitorGuard.TTLSec+86400 {
		t.Fatal("retention must include grace")
	}
	if pow.VerifyToken(e.cfg.VisitorGuard.Secret, pow.PurposeVerified, cookie.Value, before) == "" {
		t.Fatal("fresh token rejected")
	}
	if pow.VerifyToken(e.cfg.VisitorGuard.Secret, pow.PurposeVerified, cookie.Value, before.Add(time.Duration(e.cfg.VisitorGuard.TTLSec+1)*time.Second)) != "" {
		t.Fatal("retention extended access")
	}
}

// 已过 PoW 的访客跳过限流（管理端资源密集）；未验证仍由 TestT9 / TestRateLimit_UnverifiedStillBlocked 覆盖。
func TestVerifiedSkipsRateLimit(t *testing.T) {
	c := mustLoadConfig(t)
	c.VisitorGuard.Behavior.RateLimit.Enabled = true
	c.VisitorGuard.Behavior.RateLimit.MaxRequests = 2
	c.VisitorGuard.RoutesRaw = nil
	token, _ := pow.SignToken(c.VisitorGuard.Secret, pow.PurposeVerified, "visitor", 600, time.Now())
	g := mustGuard(t, c)
	for i := 1; i <= 25; i++ {
		req := httptest.NewRequest("GET", "https://public-a.example.com/app.js", nil)
		req.Header = browserHeaders()
		req.Header.Set("Sec-Fetch-Dest", "script")
		req.AddCookie(&http.Cookie{Name: c.VisitorGuard.CookieName, Value: token})
		rr := httptest.NewRecorder()
		g.Middleware(rr, req)
		if rr.Code == http.StatusTooManyRequests {
			t.Fatalf("verified asset %d must not rate-limit", i)
		}
	}
	for i := 1; i <= 5; i++ {
		req := httptest.NewRequest("GET", "https://public-a.example.com/", nil)
		req.Header = browserHeaders()
		req.AddCookie(&http.Cookie{Name: c.VisitorGuard.CookieName, Value: token})
		rr := httptest.NewRecorder()
		g.Middleware(rr, req)
		if rr.Code == http.StatusTooManyRequests {
			t.Fatalf("verified page %d must not rate-limit", i)
		}
	}
}

func TestExpiredHTMLWithoutFetchMetadata(t *testing.T) {
	c := mustLoadConfig(t)
	c.VisitorGuard.Behavior.RateLimit.Enabled = false
	c.VisitorGuard.RoutesRaw = nil
	token, _ := pow.SignToken(c.VisitorGuard.Secret, pow.PurposeVerified, "visitor", 600, time.Now().Add(-time.Hour))
	g := mustGuard(t, c)
	req := httptest.NewRequest("GET", "https://public-a.example.com/", nil)
	req.Header.Set("Accept", "text/html")
	req.AddCookie(&http.Cookie{Name: c.VisitorGuard.CookieName, Value: token})
	rr := httptest.NewRecorder()
	g.Middleware(rr, req)
	if rr.Header().Get("X-Visitor-Group") != "challenge" {
		t.Fatalf("group=%s", rr.Header().Get("X-Visitor-Group"))
	}
}
