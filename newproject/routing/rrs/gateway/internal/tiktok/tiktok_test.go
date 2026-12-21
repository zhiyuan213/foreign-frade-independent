package tiktok

import (
	"net/url"
	"testing"

	"rrs/internal/collector"
	"rrs/internal/config"
)

func testFeatures(ua string, q url.Values) *collector.Features {
	return &collector.Features{Method: "GET", UA: ua, Query: q}
}

func TestDetectValidTTCLIDMarksChannel(t *testing.T) {
	f := testFeatures("Mozilla/5.0 Chrome/120", url.Values{"ttclid": {"E.C.P.abc123def456ghi789"}})
	got := Detect(f, config.TikTokConfig{})
	if !got.Channel || !got.TTCLIDPresent || !got.TTCLIDValid {
		t.Fatalf("valid ttclid not recognized: %+v", got)
	}
}

func TestDetectPlaceholderTTCLIDIsChannelButInvalid(t *testing.T) {
	for _, v := range []string{"__TTCLID__", "{ttclid}", "{{ttclid}}", "1", "test"} {
		got := Detect(testFeatures("Mozilla/5.0", url.Values{"ttclid": {v}}), config.TikTokConfig{})
		if !got.Channel || !got.TTCLIDPresent {
			t.Fatalf("%q: should still be tiktok channel", v)
		}
		if got.TTCLIDValid {
			t.Fatalf("%q: placeholder must not be a valid ttclid", v)
		}
	}
}

func TestDetectUTMSourceCaseInsensitive(t *testing.T) {
	got := Detect(testFeatures("Mozilla/5.0", url.Values{"utm_source": {"TikTok"}}), config.TikTokConfig{})
	if !got.Channel {
		t.Fatal("utm_source=TikTok should be recognized")
	}
	if got.TTCLIDValid {
		t.Fatal("no ttclid must not be valid")
	}
}

func TestDetectUAChannelMarkers(t *testing.T) {
	for _, ua := range []string{
		"Mozilla/5.0 (iPhone) Mobile/15E148 musical_ly_2023.5.0",
		"Mozilla/5.0 (Linux; Android 13) Mobile Safari/537.36 trill_2023.1.0",
		"Mozilla/5.0 (Linux; Android 13) BytedanceWebview/d8a21c6",
		"Mozilla/5.0 (Linux; Android 13) TTWebView/1.0",
		"Mozilla/5.0 (Linux; Android 13) aweme_2023",
	} {
		if !Detect(testFeatures(ua, nil), config.TikTokConfig{}).Channel {
			t.Fatalf("UA %q should be recognized", ua)
		}
	}
}

func TestDetectNonTikTokTrafficUntouched(t *testing.T) {
	for _, ua := range []string{
		"Mozilla/5.0 (Macintosh) Chrome/120 Safari/537.36",
		"Mozilla/5.0 (iPhone) [FBAN/FBIOS;FBAV/400.0]",
		"Googlebot/2.1",
	} {
		got := Detect(testFeatures(ua, url.Values{"utm_source": {"facebook"}}), config.TikTokConfig{})
		if got.Channel {
			t.Fatalf("UA %q must not be a tiktok channel", ua)
		}
	}
}

func TestDetectDisabled(t *testing.T) {
	off := false
	got := Detect(testFeatures("musical_ly", url.Values{"ttclid": {"E.C.P.abc123def456ghi789"}}),
		config.TikTokConfig{Enabled: &off})
	if got.Channel {
		t.Fatalf("disabled detection must not mark channel: %+v", got)
	}
}

func TestDetectCustomListsReplaceDefaults(t *testing.T) {
	cfg := config.TikTokConfig{UTMSources: []string{"tt"}, UAChannels: []string{"customapp"}}
	if !Detect(testFeatures("Mozilla/5.0 customapp/1", nil), cfg).Channel {
		t.Fatal("custom UA marker should match")
	}
	if Detect(testFeatures("Mozilla/5.0 musical_ly", nil), cfg).Channel {
		t.Fatal("default UA marker should be replaced by custom list")
	}
	if Detect(testFeatures("Mozilla/5.0", url.Values{"utm_source": {"tiktok"}}), cfg).Channel {
		t.Fatal("default utm source should be replaced by custom list")
	}
	if !Detect(testFeatures("Mozilla/5.0", url.Values{"utm_source": {"tt"}}), cfg).Channel {
		t.Fatal("custom utm source should match")
	}
}

func TestValidTTCLIDBounds(t *testing.T) {
	if ValidTTCLID("abc", config.TikTokConfig{}) {
		t.Fatal("too short ttclid must be rejected")
	}
	if ValidTTCLID("abc 123456789012345", config.TikTokConfig{}) {
		t.Fatal("space must be rejected")
	}
	cfg := config.TikTokConfig{TTCLIDMinLen: 4, TTCLIDMaxLen: 8}
	if !ValidTTCLID("abcd1234", cfg) {
		t.Fatal("in-range ttclid should pass")
	}
	if ValidTTCLID("abcde12345", cfg) {
		t.Fatal("over max ttclid should be rejected")
	}
}
