package guard

import (
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"

	"rrs/internal/config"
)

func TestProductionHidesVisitorHeadersAndAddsSecurity(t *testing.T) {
	cfg, err := config.Load("../../testdata/config.test.json")
	if err != nil {
		t.Fatalf("load: %v", err)
	}
	cfg.VisitorGuard.Network.Enabled = false
	off := false
	cfg.VisitorGuard.Sticky.Enabled = &off
	cfg.VisitorGuard.ExposeVisitorHeaders = nil // 生产默认：不暴露
	cfg.VisitorGuard.RoutesRaw = map[string]json.RawMessage{
		"user": json.RawMessage(`{"target":"","mode":"local"}`),
		"bot":  json.RawMessage(`{"target":"","mode":"local"}`),
	}
	g, err := New(cfg)
	if err != nil {
		t.Fatalf("new: %v", err)
	}

	req := httptest.NewRequest(http.MethodGet, "http://public-a.example.com/", nil)
	req.Header.Set("User-Agent", "curl/8.0")
	req.Header.Set("X-Forwarded-Proto", "https")
	req.RemoteAddr = "127.0.0.1:12345"
	w := httptest.NewRecorder()
	g.Middleware(w, req)

	for _, h := range []string{
		"X-Visitor-Group", "X-Visitor-Reasons", "X-Visitor-Score",
		"X-Visitor-Sticky", "X-Challenge-Difficulty", "X-Proxied-Target",
	} {
		if got := w.Header().Get(h); got != "" {
			t.Fatalf("%s leaked: %q", h, got)
		}
	}
	if w.Header().Get("Strict-Transport-Security") == "" {
		t.Fatal("missing HSTS")
	}
	if w.Header().Get("X-Content-Type-Options") != "nosniff" {
		t.Fatalf("nosniff=%q", w.Header().Get("X-Content-Type-Options"))
	}
	if w.Header().Get("Referrer-Policy") == "" {
		t.Fatal("missing Referrer-Policy")
	}
	if w.Header().Get("X-Frame-Options") != "SAMEORIGIN" {
		t.Fatalf("frame=%q", w.Header().Get("X-Frame-Options"))
	}
}

func TestHTTPForwardedRedirectsToHTTPS(t *testing.T) {
	cfg, err := config.Load("../../testdata/config.test.json")
	if err != nil {
		t.Fatalf("load: %v", err)
	}
	cfg.VisitorGuard.Network.Enabled = false
	off := false
	cfg.VisitorGuard.Sticky.Enabled = &off
	cfg.VisitorGuard.RoutesRaw = map[string]json.RawMessage{
		"bot": json.RawMessage(`{"target":"","mode":"local"}`),
	}
	g, err := New(cfg)
	if err != nil {
		t.Fatalf("new: %v", err)
	}

	req := httptest.NewRequest(http.MethodGet, "http://public-a.example.com/cart/?x=1", nil)
	req.Host = "public-a.example.com"
	req.Header.Set("X-Forwarded-Proto", "http")
	req.RemoteAddr = "127.0.0.1:12345"
	w := httptest.NewRecorder()
	g.Middleware(w, req)

	if w.Code != http.StatusMovedPermanently {
		t.Fatalf("status=%d body=%s", w.Code, w.Body.String())
	}
	loc := w.Header().Get("Location")
	if loc != "https://public-a.example.com/cart/?x=1" {
		t.Fatalf("Location=%q", loc)
	}
	if strings.Contains(strings.ToLower(w.Header().Get("X-Visitor-Group")), "cloak") {
		t.Fatal("visitor headers must not appear on HTTPS redirect")
	}
}

func TestNoForwardedProtoDoesNotForceHTTPS(t *testing.T) {
	cfg, err := config.Load("../../testdata/config.test.json")
	if err != nil {
		t.Fatalf("load: %v", err)
	}
	cfg.VisitorGuard.Network.Enabled = false
	off := false
	cfg.VisitorGuard.Sticky.Enabled = &off
	cfg.VisitorGuard.RoutesRaw = map[string]json.RawMessage{
		"bot": json.RawMessage(`{"target":"","mode":"local"}`),
	}
	g, err := New(cfg)
	if err != nil {
		t.Fatalf("new: %v", err)
	}

	req := httptest.NewRequest(http.MethodGet, "http://127.0.0.1/", nil)
	req.RemoteAddr = "127.0.0.1:12345"
	w := httptest.NewRecorder()
	g.Middleware(w, req)
	if w.Code == http.StatusMovedPermanently {
		t.Fatalf("unexpected redirect to %s", w.Header().Get("Location"))
	}
}
