package collector

import (
	"net/http/httptest"
	"testing"
)

func TestCollectCapturesQuery(t *testing.T) {
	r := httptest.NewRequest("GET", "http://entry.example/?ttclid=abc123&utm_source=tiktok", nil)
	f := Collect(r)
	if got := f.Query.Get("ttclid"); got != "abc123" {
		t.Fatalf("ttclid=%q", got)
	}
	if got := f.Query.Get("utm_source"); got != "tiktok" {
		t.Fatalf("utm_source=%q", got)
	}
}

func TestCollectWithoutQueryLeavesEmptyValues(t *testing.T) {
	f := Collect(httptest.NewRequest("GET", "http://entry.example/", nil))
	if len(f.Query) != 0 {
		t.Fatalf("unexpected query values: %v", f.Query)
	}
}
