package test

import (
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"

	"rrs/internal/config"
	"rrs/internal/guard"
)

func proxyTestGuard(t *testing.T, serverJSON, targetSuffix string) *guard.Guard {
	t.Helper()
	up := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		_ = json.NewEncoder(w).Encode(map[string]string{
			"xff": r.Header.Get("X-Forwarded-For"), "proto": r.Header.Get("X-Forwarded-Proto"),
			"host": r.Header.Get("X-Forwarded-Host"), "forwarded": r.Header.Get("Forwarded"),
			"cfip": r.Header.Get("CF-Connecting-IP"), "trueclient": r.Header.Get("True-Client-IP"),
			"uri": r.RequestURI,
		})
	}))
	t.Cleanup(up.Close)
	cfg := mustLoadConfig(t)
	if err := json.Unmarshal([]byte(`{"server":`+serverJSON+`}`), cfg); err != nil {
		t.Fatal(err)
	}
	setRoutes(cfg, up.URL+targetSuffix, "proxy", up.URL+targetSuffix, "proxy")
	return mustGuard(t, cfg)
}

func mustGuard(t *testing.T, cfg *config.Config) *guard.Guard {
	t.Helper()
	g, err := guard.New(cfg)
	if g != nil {
		g.UpstreamTransport = http.DefaultTransport
	}
	if err != nil {
		t.Fatalf("initialize guard: %v", err)
	}
	return g
}

func TestProxyForwardedHeaders(t *testing.T) {
	cases := []struct {
		name, server, url, remote, wantIP, wantProto string
		headers                                      http.Header
	}{
		{"tls_to_http", `{}`, "https://gateway.example/", "198.51.100.20:1234", "198.51.100.20", "https", nil},
		{"untrusted_spoof", `{}`, "http://gateway.example/", "198.51.100.20:1234", "198.51.100.20", "http", http.Header{"X-Forwarded-For": {"203.0.113.9"}, "X-Forwarded-Proto": {"https"}, "Forwarded": {"for=203.0.113.9;proto=https"}}},
		{"trusted_cf", `{"trustedProxies":["192.0.2.0/24"],"clientIPHeader":"CF-Connecting-IP"}`, "http://gateway.example/", "192.0.2.5:1234", "203.0.113.9", "https", http.Header{"Cf-Connecting-Ip": {"203.0.113.9"}, "X-Forwarded-Proto": {"https"}}},
		{"xff_chain", `{"trustedProxies":["192.0.2.0/24"]}`, "http://gateway.example/", "192.0.2.5:1234", "203.0.113.9", "http", http.Header{"X-Forwarded-For": {"198.51.100.99, 203.0.113.9, 192.0.2.6"}}},
		{"multiple_proto", `{"trustedProxies":["192.0.2.0/24"]}`, "http://gateway.example/", "192.0.2.5:1234", "192.0.2.5", "http", http.Header{"X-Forwarded-Proto": {"https", "http"}}},
		{"connection_nominated_headers", `{}`, "https://gateway.example/", "198.51.100.20:1234", "198.51.100.20", "https", http.Header{"Connection": {"X-Forwarded-For, X-Forwarded-Proto"}}},
	}
	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			g := proxyTestGuard(t, tc.server, "/")
			r := httptest.NewRequest(http.MethodGet, tc.url, nil)
			r.RemoteAddr = tc.remote
			r.Header = tc.headers.Clone()
			if r.Header == nil {
				r.Header = make(http.Header)
			}
			r.Header.Set("User-Agent", "curl/8")
			w := httptest.NewRecorder()
			g.Middleware(w, r)
			var got map[string]string
			if err := json.Unmarshal(w.Body.Bytes(), &got); err != nil {
				t.Fatalf("not proxied: %v body=%s", err, w.Body.String())
			}
			if got["xff"] != tc.wantIP || got["proto"] != tc.wantProto || got["host"] != "gateway.example" || got["forwarded"] != "" {
				t.Fatalf("headers=%v want IP=%s proto=%s host=gateway.example forwarded empty", got, tc.wantIP, tc.wantProto)
			}
			if got["cfip"] != "" || got["trueclient"] != "" {
				t.Fatalf("cloudflare client headers leaked to upstream: cfip=%q trueclient=%q", got["cfip"], got["trueclient"])
			}
		})
	}
}

func TestProxyStripsCloudflareClientHeaders(t *testing.T) {
	g := proxyTestGuard(t, `{"trustedProxies":["192.0.2.0/24"],"clientIPHeader":"CF-Connecting-IP"}`, "/")
	r := httptest.NewRequest(http.MethodGet, "http://gateway.example/", nil)
	r.RemoteAddr = "192.0.2.5:1234"
	r.Header.Set("User-Agent", "curl/8")
	r.Header.Set("CF-Connecting-IP", "203.0.113.9")
	r.Header.Set("True-Client-IP", "203.0.113.9")
	r.Header.Set("CF-Ray", "abc123-SYD")
	r.Header.Set("X-Forwarded-Proto", "https")
	w := httptest.NewRecorder()
	g.Middleware(w, r)
	var got map[string]string
	if err := json.Unmarshal(w.Body.Bytes(), &got); err != nil {
		t.Fatalf("not proxied: %v body=%s", err, w.Body.String())
	}
	if got["xff"] != "203.0.113.9" {
		t.Fatalf("xff=%q want client IP", got["xff"])
	}
	if got["cfip"] != "" || got["trueclient"] != "" {
		t.Fatalf("CF headers must not reach upstream: %v", got)
	}
}

func TestProxyPreservesEncodedPath(t *testing.T) {
	g := proxyTestGuard(t, `{}`, "/base%2Fprefix?target=ignored")
	r := httptest.NewRequest(http.MethodGet, "http://gateway.example/item%2Fpart?from=ad", nil)
	r.Header.Set("User-Agent", "curl/8")
	w := httptest.NewRecorder()
	g.Middleware(w, r)
	var got map[string]string
	if err := json.Unmarshal(w.Body.Bytes(), &got); err != nil {
		t.Fatal(err)
	}
	if got["uri"] != "/base%2Fprefix/item%2Fpart?from=ad" {
		t.Fatalf("path semantics changed: %q", got["uri"])
	}
}

func TestTrustedClientIPsHaveIndependentRateCounts(t *testing.T) {
	cfg := mustLoadConfig(t)
	if err := json.Unmarshal([]byte(`{"server":{"trustedProxies":["192.0.2.0/24"],"clientIPHeader":"CF-Connecting-IP"}}`), cfg); err != nil {
		t.Fatal(err)
	}
	cfg.VisitorGuard.Thresholds.Trusted = 1
	cfg.VisitorGuard.Behavior.RateLimit.MaxRequests = 1
	setRoutes(cfg, "", "proxy", "", "proxy")
	g := mustGuard(t, cfg)
	for i, tc := range []struct{ ip, group string }{
		{"203.0.113.1", "ad"}, {"203.0.113.1", "rate_limited"}, {"203.0.113.2", "ad"},
	} {
		r := httptest.NewRequest(http.MethodGet, "http://gateway.example/", nil)
		r.RemoteAddr = "192.0.2.5:1234"
		r.Header = browserHeaders()
		r.Header.Set("CF-Connecting-IP", tc.ip)
		w := httptest.NewRecorder()
		g.Middleware(w, r)
		resp := w.Result()
		_, _ = io.Copy(io.Discard, resp.Body)
		resp.Body.Close()
		if got := resp.Header.Get("X-Visitor-Group"); got != tc.group {
			t.Errorf("request %d IP %s: group=%s want=%s reasons=%s", i, tc.ip, got, tc.group, resp.Header.Get("X-Visitor-Reasons"))
		}
		if i == 2 && strings.Contains(resp.Header.Get("X-Visitor-Reasons"), "l3_rate_limited") {
			t.Error("different client inherited proxy rate count")
		}
	}
}

func TestUntrustedClientCannotRotateRateKeyWithHeaders(t *testing.T) {
	cfg := mustLoadConfig(t)
	cfg.VisitorGuard.Thresholds.Trusted = 1
	cfg.VisitorGuard.Behavior.RateLimit.MaxRequests = 1
	setRoutes(cfg, "", "proxy", "", "proxy")
	g := mustGuard(t, cfg)
	for i, want := range []string{"ad", "rate_limited"} {
		r := httptest.NewRequest(http.MethodGet, "http://gateway.example/", nil)
		r.RemoteAddr = "192.0.2.5:1234"
		r.Header = browserHeaders()
		ip := []string{"203.0.113.1", "203.0.113.2"}[i]
		r.Header.Set("CF-Connecting-IP", ip)
		r.Header.Set("X-Forwarded-For", ip)
		w := httptest.NewRecorder()
		g.Middleware(w, r)
		if got := w.Header().Get("X-Visitor-Group"); got != want {
			t.Errorf("request %d group=%s want=%s", i, got, want)
		}
	}
}

func TestGuardRejectsInvalidConfigurationBeforeServing(t *testing.T) {
	for _, patch := range []string{
		`{"server":{"trustedProxies":["bad"]}}`,
		`{"server":{"clientIPHeader":"X-Real-IP"}}`,
		`{"visitorGuard":{"behavior":{"rateLimit":{"maxKeys":0}}}}`,
	} {
		cfg := mustLoadConfig(t)
		if err := json.Unmarshal([]byte(patch), cfg); err != nil {
			t.Fatal(err)
		}
		if g, err := guard.New(cfg); err == nil || g != nil {
			if g != nil {
				g.UpstreamTransport = http.DefaultTransport
			}
			t.Errorf("invalid config produced a working guard: error=%v", err)
		}
	}
}
