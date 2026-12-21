package guard

import (
	"strings"
	"testing"
)

func TestVisitorCookie_SecureOnHTTPS(t *testing.T) {
	got := visitorCookie("_ses", "tok", int64(600), true)
	if !strings.Contains(got, "Secure") {
		t.Fatalf("https cookie missing Secure: %s", got)
	}
	if !strings.Contains(got, "HttpOnly") || !strings.Contains(got, "SameSite=Lax") {
		t.Fatalf("missing flags: %s", got)
	}
}

func TestVisitorCookie_NoSecureOnHTTP(t *testing.T) {
	got := visitorCookie("_ses", "tok", int64(600), false)
	if strings.Contains(got, "Secure") {
		t.Fatalf("http cookie must not set Secure: %s", got)
	}
}
