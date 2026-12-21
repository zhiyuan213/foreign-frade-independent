package control

import (
	"context"
	"testing"
)

func TestNormalizeNoChallengePathsAndDomains(t *testing.T) {
	paths, err := normalizeNoChallengePaths([]string{" /wp-login.php ", "/wp-admin/", "/wp-login.php", ""})
	if err != nil {
		t.Fatal(err)
	}
	if len(paths) != 2 || paths[0] != "/wp-login.php" {
		t.Fatalf("paths=%v", paths)
	}
	if _, err := normalizeNoChallengePaths([]string{"wp-login.php"}); err == nil {
		t.Fatal("expected leading-slash error")
	}
	domains, err := normalizeExpectedDomains([]string{" Facebook.com ", "google.com", "facebook.com"})
	if err != nil {
		t.Fatal(err)
	}
	if len(domains) != 2 || domains[0] != "facebook.com" {
		t.Fatalf("domains=%v", domains)
	}
	if _, err := normalizeExpectedDomains([]string{"https://google.com"}); err == nil {
		t.Fatal("expected host-only error")
	}
}

func TestNormalizeIPBlacklist(t *testing.T) {
	got, err := normalizeIPBlacklist([]string{" 203.0.113.10 ", "203.0.113.10", "::ffff:203.0.113.11", ""})
	if err != nil {
		t.Fatal(err)
	}
	if len(got) != 2 || got[0] != "203.0.113.10" || got[1] != "203.0.113.11" {
		t.Fatalf("got=%v", got)
	}
	if _, err := normalizeIPBlacklist([]string{"203.0.113.0/24"}); err == nil {
		t.Fatal("CIDR should fail")
	}
	if _, err := normalizeIPBlacklist([]string{"not-an-ip"}); err == nil {
		t.Fatal("invalid should fail")
	}
}

func TestNormalizeIPBlacklistLimit(t *testing.T) {
	tooMany := make([]string, 0, maxSiteIPBlacklist+1)
	for i := 0; i < maxSiteIPBlacklist+1; i++ {
		tooMany = append(tooMany, netipTestIP(i))
	}
	if _, err := normalizeIPBlacklist(tooMany); err == nil {
		t.Fatal("expected limit error")
	}
}

func netipTestIP(i int) string {
	return "198.51." + itoa((i>>8)&0xff) + "." + itoa(i&0xff)
}

func itoa(n int) string {
	if n == 0 {
		return "0"
	}
	var b [3]byte
	i := len(b)
	for n > 0 {
		i--
		b[i] = byte('0' + n%10)
		n /= 10
	}
	return string(b[i:])
}

func TestValidation(t *testing.T) {
	for _, u := range []string{"http://127.0.0.1", "http://localhost", "http://10.0.0.1", "https://example.com:8443", "https://user:pass@example.com", "https://example.com/#x", "file:///x", "http://[::1]"} {
		if validateUpstream(u) == nil {
			t.Errorf("accepted %s", u)
		}
	}
	if validateUpstream("https://example.com/path") != nil {
		t.Fatal("public URL rejected")
	}
	for _, d := range []string{"localhost", "127.0.0.1", "*.example.com", "bad/path", "example.com:80"} {
		if _, err := normalizeDomain(d); err == nil {
			t.Errorf("accepted domain %s", d)
		}
	}
}
func TestRejectNonPublicAndFragment(t *testing.T) {
	for _, u := range []string{"https://example.com/#", "http://192.0.2.1", "http://198.18.0.1", "http://198.51.100.1", "http://203.0.113.1", "http://[2001:db8::1]", "http://240.0.0.1"} {
		if validateUpstream(u) == nil {
			t.Errorf("accepted reserved URL %s", u)
		}
	}
}

func TestApplicationDomainInput(t *testing.T) {
	for input, want := range map[string]string{
		"https://public-a.example.com/":                     "public-a.example.com",
		" HTTP://Shop.Example.COM/products?q=1#top ": "shop.example.com",
		"https://例子.中国/":                             "xn--fsqu00a.xn--fiqs8s",
		"shop.example.com":                           "shop.example.com",
	} {
		got, err := normalizeApplicationDomain(input)
		if err != nil || got != want {
			t.Errorf("%q: got %q, %v; want %q", input, got, err, want)
		}
	}
	for _, input := range []string{"ftp://example.com/", "https://user:pass@example.com/", "https://example.com:8443/", "https://127.0.0.1/", "https://localhost/", "https://", "bad:input", "https://example.com\\@evil.com"} {
		if _, err := normalizeApplicationDomain(input); err == nil {
			t.Errorf("accepted invalid input %q", input)
		}
	}
}

func TestSiteRejectsPrivateGateway(t *testing.T) {
	for _, address := range []string{"http://127.0.0.1", "http://10.0.0.1", "http://[::1]", "http://localhost", "http://169.254.169.254"} {
		b := SiteInput{Name: "test", Domain: "example.com", PrimaryURL: "https://1.1.1.1", BotURL: "https://8.8.8.8", PrimaryMode: "proxy", BotMode: "proxy", Preset: "standard", GatewayURL: address}
		a := &App{cfg: Config{BaseURL: "https://console.example.com"}}
		if err := a.validateSite(context.Background(), &b); err == nil {
			t.Errorf("accepted private gateway %s", address)
		}
	}
}

func TestSiteAllowsPublicGatewayAndDraft(t *testing.T) {
	for _, address := range []string{"", "https://1.1.1.1", "http://8.8.8.8:8093", "https://[2606:4700:4700::1111]"} {
		b := SiteInput{Name: "test", Domain: "example.com", PrimaryURL: "https://1.1.1.1", BotURL: "https://8.8.8.8", PrimaryMode: "proxy", BotMode: "proxy", Preset: "standard", GatewayURL: address}
		a := &App{cfg: Config{BaseURL: "https://console.example.com"}}
		if err := a.validateSite(context.Background(), &b); err != nil {
			t.Errorf("rejected %s: %v", address, err)
		}
	}
}
