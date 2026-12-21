package config

import (
	"encoding/json"
	"os"
	"path/filepath"
	"testing"
)

func loadJSON(t *testing.T, raw string) (*Config, error) {
	t.Helper()
	p := filepath.Join(t.TempDir(), "config.json")
	if err := os.WriteFile(p, []byte(raw), 0600); err != nil {
		t.Fatal(err)
	}
	return Load(p)
}

func TestRejectInvalidProxyConfiguration(t *testing.T) {
	for _, raw := range []string{
		`{"server":{"trustedProxies":["not-a-cidr"]}}`,
		`{"server":{"trustedProxies":["127.0.0.1"]}}`,
		`{"server":{"trustedProxies":["::ffff:127.0.0.1/128"]}}`,
		`{"server":{"clientIPHeader":"X-Real-IP"}}`,
	} {
		if _, err := loadJSON(t, raw); err == nil {
			t.Errorf("invalid proxy config accepted: %s", raw)
		}
	}
}

func TestRejectInvalidEnabledRateConfiguration(t *testing.T) {
	for _, rate := range []string{
		`{"enabled":true,"windowSec":0,"maxRequests":20,"maxKeys":10000}`,
		`{"enabled":true,"windowSec":-1,"maxRequests":20,"maxKeys":10000}`,
		`{"enabled":true,"windowSec":9223372037,"maxRequests":20,"maxKeys":10000}`,
		`{"enabled":true,"windowSec":60,"maxRequests":0,"maxKeys":10000}`,
		`{"enabled":true,"windowSec":60,"maxRequests":-1,"maxKeys":10000}`,
		`{"enabled":true,"windowSec":60,"maxRequests":20,"maxKeys":0}`,
		`{"enabled":true,"windowSec":60,"maxRequests":20,"maxKeys":-1}`,
	} {
		raw := `{"visitorGuard":{"behavior":{"rateLimit":` + rate + `}}}`
		if _, err := loadJSON(t, raw); err == nil {
			t.Errorf("invalid enabled rate config accepted: %s", rate)
		}
	}
}

func TestRateCapacityDefaultsWithoutOverwritingExplicitZero(t *testing.T) {
	cfg, err := loadJSON(t, `{"visitorGuard":{"behavior":{"rateLimit":{"enabled":true,"windowSec":60,"maxRequests":20}}}}`)
	if err != nil {
		t.Fatal(err)
	}
	data, _ := json.Marshal(cfg)
	var decoded map[string]any
	_ = json.Unmarshal(data, &decoded)
	rate := decoded["visitorGuard"].(map[string]any)["behavior"].(map[string]any)["rateLimit"].(map[string]any)
	if rate["maxKeys"] != float64(10000) {
		t.Fatalf("missing capacity default: %v", rate["maxKeys"])
	}
	if _, err := loadJSON(t, `{"visitorGuard":{"behavior":{"rateLimit":{"enabled":true,"windowSec":60,"maxRequests":20,"maxKeys":0}}}}`); err == nil {
		t.Error("explicit zero must not silently become the default")
	}
}

func TestEdgeFingerprintSecretLength(t *testing.T) {
	if _, err := loadJSON(t, `{"server":{"edgeFingerprintSecret":"short"}}`); err == nil {
		t.Error("过短的 edgeFingerprintSecret 不应被接受")
	}
	if _, err := loadJSON(t, `{"server":{"edgeFingerprintSecret":"0123456789abcdef"}}`); err != nil {
		t.Errorf("合法 edgeFingerprintSecret 被拒绝: %v", err)
	}
}

func TestValidProxyConfigurations(t *testing.T) {
	for _, raw := range []string{
		`{}`,
		`{"server":{"trustedProxies":["127.0.0.1/32","::1/128"],"clientIPHeader":"CF-Connecting-IP"}}`,
		`{"server":{"trustedProxies":["192.0.2.0/24"],"clientIPHeader":"X-Forwarded-For"}}`,
		`{"visitorGuard":{"behavior":{"rateLimit":{"enabled":false,"windowSec":0,"maxRequests":0,"maxKeys":0}}}}`,
		`{"visitorGuard":{"behavior":{"rateLimit":{"enabled":true,"windowSec":9223372036,"maxRequests":1,"maxKeys":1}}}}`,
	} {
		if _, err := loadJSON(t, raw); err != nil {
			t.Errorf("valid config rejected: %s: %v", raw, err)
		}
	}
}

func TestTikTokDefaults(t *testing.T) {
	var c TikTokConfig
	if !c.IsEnabled() {
		t.Error("tiktok channel detection should default on")
	}
	if c.EnforceEnabled() {
		t.Error("tiktok gate should default to observation (off)")
	}
	if got := c.UTMSourcesOrDefault(); len(got) != 1 || got[0] != "tiktok" {
		t.Errorf("utm defaults=%v", got)
	}
	if got := c.UAChannelsOrDefault(); len(got) == 0 {
		t.Error("ua channel defaults must not be empty")
	}
	if c.PassCookieNameOrDefault() == "" || c.PassTTLSecOrDefault() <= 0 {
		t.Error("pass cookie defaults missing")
	}
}

func TestTikTokCloneDeepCopies(t *testing.T) {
	on := true
	orig := VGConfig{TikTok: TikTokConfig{
		Enabled: &on, UTMSources: []string{"tiktok"}, UAChannels: []string{"musical_ly"},
	}}
	clone := orig.Clone()
	clone.TikTok.UTMSources[0] = "changed"
	clone.TikTok.UAChannels[0] = "changed"
	if orig.TikTok.UTMSources[0] != "tiktok" || orig.TikTok.UAChannels[0] != "musical_ly" {
		t.Fatal("Clone must deep-copy tiktok slices")
	}
	if clone.TikTok.Enabled == orig.TikTok.Enabled {
		t.Fatal("Clone must copy enabled pointer")
	}
}

func TestTikTokValidate(t *testing.T) {
	for _, raw := range []string{
		`{"visitorGuard":{"tiktok":{"ttclidMinLen":10,"ttclidMaxLen":4}}}`,
		`{"visitorGuard":{"tiktok":{"ttclidPattern":"("}}}`,
		`{"visitorGuard":{"tiktok":{"passTtlSec":1}}}`,
		`{"visitorGuard":{"tiktok":{"passCookieName":"bad cookie"}}}`,
	} {
		if _, err := loadJSON(t, raw); err == nil {
			t.Errorf("invalid tiktok config accepted: %s", raw)
		}
	}
	if _, err := loadJSON(t, `{"visitorGuard":{"tiktok":{"enforce":true,"ttclidMinLen":8,"ttclidMaxLen":64,"passTtlSec":3600,"passCookieName":"_ttp"}}}`); err != nil {
		t.Fatalf("valid tiktok config rejected: %v", err)
	}
}

func TestPaymentReturnSecretBounds(t *testing.T) {
	for _, raw := range []string{
		`{"server":{"paymentReturnSecret":"short"}}`,
		`{"server":{"paymentReturnSecretPrevious":"short"}}`,
	} {
		if _, err := loadJSON(t, raw); err == nil {
			t.Errorf("short payment return secret accepted: %s", raw)
		}
	}
	if _, err := loadJSON(t, `{"server":{"paymentReturnSecret":"0123456789abcdef","paymentReturnSecretPrevious":"fedcba9876543210"}}`); err != nil {
		t.Fatalf("valid payment return secrets rejected: %v", err)
	}
}

func TestTikTokEmptyListsSurviveClone(t *testing.T) {
	v := VGConfig{TikTok: TikTokConfig{UTMSources: []string{}, UAChannels: []string{}}}.Clone()
	if len(v.TikTok.UTMSourcesOrDefault()) != 0 || len(v.TikTok.UAChannelsOrDefault()) != 0 {
		t.Fatal("explicit empty lists must disable defaults")
	}
	if (TikTokConfig{}).PassCookieNameOrDefault() == "_ttp" {
		t.Fatal("pass cookie collides with TikTok Pixel")
	}
}

func TestTikTokEmptyListsSurviveJSON(t *testing.T) {
	in := VGConfig{TikTok: TikTokConfig{UTMSources: []string{}, UAChannels: []string{}}}
	b, err := json.Marshal(in)
	if err != nil {
		t.Fatal(err)
	}
	var out VGConfig
	if err := json.Unmarshal(b, &out); err != nil {
		t.Fatal(err)
	}
	if len(out.TikTok.UTMSourcesOrDefault()) != 0 || len(out.TikTok.UAChannelsOrDefault()) != 0 {
		t.Fatalf("lists lost: %s", b)
	}
}
