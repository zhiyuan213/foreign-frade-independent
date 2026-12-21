package scorer

import (
	"net/http"
	"strings"
	"testing"

	"rrs/internal/behavior"
	"rrs/internal/collector"
	"rrs/internal/config"
	"rrs/internal/network"
)

func TestTikTokL0TagUsesConfiguredWeight(t *testing.T) {
	cfg := &config.VGConfig{
		Signals:    map[string]int{"l0TikTokCrawler": -45},
		Thresholds: config.Thresholds{Bot: 0, Trusted: 30},
	}
	f := &collector.Features{Method: "GET", UA: "Mozilla/5.0", Headers: http.Header{}}
	v := Classify(f, cfg, false, behavior.Signals{}, network.Result{Tags: []string{"tiktok"}})
	if v.Score != -45 {
		t.Fatalf("score=%d want -45 (reasons=%v)", v.Score, v.Reasons)
	}
	if v.Group != "bot" {
		t.Fatalf("group=%s want bot", v.Group)
	}
	if !contains(v.Reasons, "l0_tiktok") {
		t.Fatalf("reasons=%v missing l0_tiktok", v.Reasons)
	}
	if strings.Contains(strings.Join(v.Reasons, ","), "l0_hard_block") {
		t.Fatalf("penalty tag must not hard-block: %v", v.Reasons)
	}
}

// raisedTrustedSignals: trusted=24 path without lifting uaTrusted (keeps mismatch/headless ≤0).
func raisedTrustedSignals() map[string]int {
	return map[string]int{
		"uaTrustedBrowserMatch": 8,
		"refererPresent":        6,
		"l3ReferrerMatch":       10,
	}
}

func chromeNavFeatures(referer string) *collector.Features {
	h := http.Header{}
	h.Set("Sec-Fetch-Dest", "document")
	h.Set("Sec-Fetch-Mode", "navigate")
	h.Set("Sec-Fetch-Site", "cross-site")
	h.Set("Sec-Fetch-User", "?1")
	return &collector.Features{
		Method:         "GET",
		UA:             "Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36",
		Accept:         "text/html,application/xhtml+xml",
		AcceptLanguage: "en-US,en;q=0.9",
		Referer:        referer,
		HasSecFetch:    true,
		SecFetch:       collector.SecFetch{Dest: "document", Mode: "navigate", Site: "cross-site", User: "?1"},
		Headers:        h,
	}
}

func TestAdRefererPathTrusted(t *testing.T) {
	// RED proof: old weights + trusted 24 stay suspect (score 18).
	old := &config.VGConfig{
		UATrusted:  []string{"Mozilla/5.0", "Chrome/"},
		Signals:    map[string]int{"uaTrustedBrowserMatch": 8, "refererPresent": 4, "l3ReferrerMatch": 6},
		Thresholds: config.Thresholds{Bot: 0, Trusted: 24},
	}
	f := chromeNavFeatures("https://www.facebook.com/")
	beh := behavior.Signals{ReferrerMatch: true}
	oldV := Classify(f, old, false, beh, network.Result{})
	if oldV.Group == "user" {
		t.Fatalf("precondition: old weights must not be user yet (score=%d group=%s)", oldV.Score, oldV.Group)
	}

	cfg := &config.VGConfig{
		UATrusted:  []string{"Mozilla/5.0", "Chrome/"},
		Signals:    raisedTrustedSignals(),
		Thresholds: config.Thresholds{Bot: 0, Trusted: 24},
	}
	v := Classify(f, cfg, false, beh, network.Result{})
	if v.Score < 24 {
		t.Fatalf("score=%d want >=24 (reasons=%v)", v.Score, v.Reasons)
	}
	if v.Group != "user" {
		t.Fatalf("group=%s want user (score=%d reasons=%v)", v.Group, v.Score, v.Reasons)
	}
}

func TestNoRefererStaysSuspect(t *testing.T) {
	cfg := &config.VGConfig{
		UATrusted:  []string{"Mozilla/5.0", "Chrome/"},
		Signals:    raisedTrustedSignals(),
		Thresholds: config.Thresholds{Bot: 0, Trusted: 24},
	}
	v := Classify(chromeNavFeatures(""), cfg, false, behavior.Signals{}, network.Result{})
	if v.Group == "user" {
		t.Fatalf("no referer must not be user (score=%d group=%s reasons=%v)", v.Score, v.Group, v.Reasons)
	}
	if v.Group != "suspect" {
		t.Fatalf("group=%s want suspect (score=%d)", v.Group, v.Score)
	}
}

func TestReferrerMismatchStaysBot(t *testing.T) {
	cfg := &config.VGConfig{
		UATrusted:  []string{"Mozilla/5.0", "Chrome/"},
		Signals:    map[string]int{"uaTrustedBrowserMatch": 8, "refererPresent": 6, "l3ReferrerMatch": 10, "l3ReferrerMismatch": -15},
		Thresholds: config.Thresholds{Bot: 0, Trusted: 24},
	}
	f := chromeNavFeatures("https://evil.example/")
	v := Classify(f, cfg, false, behavior.Signals{ReferrerMismatch: true}, network.Result{})
	if v.Score > 0 {
		t.Fatalf("mismatch score=%d want <=0 (reasons=%v)", v.Score, v.Reasons)
	}
	if v.Group != "bot" {
		t.Fatalf("group=%s want bot (score=%d)", v.Group, v.Score)
	}
}

func TestHardBlockOverrides(t *testing.T) {
	cfg := &config.VGConfig{
		UATrusted:  []string{"Mozilla/5.0", "Chrome/"},
		Signals:    raisedTrustedSignals(),
		Thresholds: config.Thresholds{Bot: 0, Trusted: 24},
	}
	f := chromeNavFeatures("https://www.facebook.com/")
	beh := behavior.Signals{ReferrerMatch: true}
	v := Classify(f, cfg, false, beh, network.Result{HardBlock: true, Tags: []string{"facebook"}})
	if v.Group != "bot" {
		t.Fatalf("group=%s want bot under hard block (score=%d reasons=%v)", v.Group, v.Score, v.Reasons)
	}
	if !contains(v.Reasons, "l0_hard_block") {
		t.Fatalf("reasons=%v missing l0_hard_block", v.Reasons)
	}
}

func contains(list []string, want string) bool {
	for _, x := range list {
		if x == want {
			return true
		}
	}
	return false
}
