package pages

import (
	"strings"
	"testing"
	"unicode"
)

func TestChallengeLanguage(t *testing.T) {
	for _, tc := range []struct{ header, want string }{
		{"", "en"}, {"en-US,en;q=0.9", "en"}, {"zh-CN,zh;q=0.9", "zh-CN"},
		{"zh-TW", "zh-CN"}, {"ZH-hk", "zh-CN"}, {"fr-FR,en;q=0.8,zh;q=0.5", "en"},
		{"en;q=0.5,zh;q=0.9", "zh-CN"}, {"zh;q=0,en;q=1", "en"},
		{"zh;q=invalid", "en"}, {"zh;q=2", "en"}, {"zh;q=NaN", "en"},
		{"en,zh", "en"}, {"zh,en", "zh-CN"}, {"*", "en"},
		{"zhfake", "en"},
	} {
		t.Run(tc.header, func(t *testing.T) {
			if got := ChallengeLanguage(tc.header); got != tc.want {
				t.Fatalf("got %q want %q", got, tc.want)
			}
		})
	}
}

func TestLocalizeChallenge(t *testing.T) {
	original := MustRead("challenge.html")
	if got := LocalizeChallenge(original, "zh-CN"); got != original {
		t.Fatal("Chinese template changed")
	}
	english := LocalizeChallenge(original, "en")
	for _, r := range english {
		if unicode.Is(unicode.Han, r) {
			t.Fatalf("untranslated Chinese: %c", r)
		}
	}
	for _, s := range []string{`lang="en"`, "Just a moment…", "Verifying your browser", "Verifying…", "Verify again", "<noscript>", "JavaScript is required", "__SEED__", "__DIFFICULTY__", "/ses/ok", "Network request timed out", `class="spinner"`, `class="widget is-busy"`} {
		if !strings.Contains(english, s) {
			t.Errorf("missing %q", s)
		}
	}
	for _, bad := range []string{"/__verify", `content="challenge"`, "Cloudflare"} {
		if strings.Contains(english, bad) {
			t.Errorf("unwanted fingerprint %q", bad)
		}
	}
}

func TestChallengeDoesNotDisplayHostname(t *testing.T) {
	page := MustRead("challenge.html")
	for _, unwanted := range []string{`id="site-name"`, "location.hostname"} {
		if strings.Contains(page, unwanted) {
			t.Errorf("challenge page contains %q", unwanted)
		}
	}
}
