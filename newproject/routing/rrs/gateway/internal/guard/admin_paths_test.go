package guard

import (
	"strings"
	"testing"

	"rrs/internal/config"
)

func TestPathMatchesPrefix(t *testing.T) {
	prefs := []string{"/wp-admin/", "/oz-login.php"}
	if !pathMatchesPrefix("/wp-admin/", prefs) || !pathMatchesPrefix("/wp-admin/index.php", prefs) {
		t.Fatal("wp-admin prefix")
	}
	if !pathMatchesPrefix("/oz-login.php", prefs) {
		t.Fatal("oz-login exact")
	}
	if pathMatchesPrefix("/wp-login.php", prefs) {
		t.Fatal("should not match wp-login")
	}
}

func TestMapGatedToUpstream(t *testing.T) {
	cases := map[string]string{
		"/oz-login.php":       "/wp-login.php",
		"/oz-admin/":          "/wp-admin/",
		"/oz-admin":           "/wp-admin/",
		"/oz-admin/index.php": "/wp-admin/index.php",
	}
	for in, want := range cases {
		got, ok := mapGatedToUpstream(in)
		if !ok || got != want {
			t.Fatalf("%s → %q ok=%v, want %q", in, got, ok, want)
		}
	}
	if _, ok := mapGatedToUpstream("/wp-login.php"); ok {
		t.Fatal("wp-login is not gated")
	}
}

func TestMapLegacyToGated(t *testing.T) {
	got, ok := mapLegacyToGated("/wp-admin/plugins.php")
	if !ok || got != "/oz-admin/plugins.php" {
		t.Fatalf("got %q ok=%v", got, ok)
	}
	got, ok = mapLegacyToGated("/wp-login.php")
	if !ok || got != "/oz-login.php" {
		t.Fatalf("login got %q", got)
	}
}

func TestDefaultsWhenConfigEmpty(t *testing.T) {
	var vg config.VGConfig
	if !isLegacyAdminPath(vg, "/wp-login.php") || !isGatedAdminPath(vg, "/oz-admin/") || !isSSOPath(vg, "/wp-json/ozab/v1/sso/establish") {
		t.Fatal("defaults missing")
	}
}

func TestRewriteAdminPathsInBody(t *testing.T) {
	in := []byte(`<a href="https://x/wp-login.php">Go</a><link href="/wp-admin/css/x.css">`)
	out := string(rewriteAdminPathsInBody(in))
	if !strings.Contains(out, "/oz-login.php") || !strings.Contains(out, "/oz-admin/css/x.css") {
		t.Fatalf("out=%s", out)
	}
	if strings.Contains(out, "/wp-login.php") || strings.Contains(out, "/wp-admin/") {
		t.Fatalf("still has wp paths: %s", out)
	}
}

func TestRewriteAdminPathsInBodyEncodedRedirect(t *testing.T) {
	in := []byte(`https://public-a.example.com/oz-login.php?redirect_to=http%3A%2F%2Fpublic-a.example.com%2Fwp-admin%2F&reauth=1`)
	out := string(rewriteAdminPathsInBody(in))
	if strings.Contains(out, "wp-admin") || !strings.Contains(out, "%2Foz-admin%2F") {
		t.Fatalf("out=%s", out)
	}
}

func TestRewriteAdminCookiePaths(t *testing.T) {
	in := "wordpress_sec_abc=xyz; path=/wp-admin; Secure; HttpOnly; SameSite=Lax"
	out := rewriteAdminCookiePaths(in)
	if !strings.Contains(out, "Path=/oz-admin") || strings.Contains(strings.ToLower(out), "path=/wp-admin") {
		t.Fatalf("out=%s", out)
	}
	in2 := "wordpress_sec_abc=xyz; Path=/wp-admin/; HttpOnly"
	out2 := rewriteAdminCookiePaths(in2)
	if !strings.Contains(out2, "Path=/oz-admin/") || strings.Contains(out2, "wp-admin") {
		t.Fatalf("out2=%s", out2)
	}
}