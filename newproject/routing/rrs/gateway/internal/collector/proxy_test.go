package collector

import (
	"crypto/tls"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

func TestPolicyClientIP(t *testing.T) {
	cases := []struct {
		name, remote, header, want string
		trusted                    []string
		values                     []string
	}{
		{"default_untrusted", "192.0.2.5:1234", "", "192.0.2.5", nil, []string{"203.0.113.9"}},
		{"untrusted_cf", "192.0.2.5:1234", "CF-Connecting-IP", "192.0.2.5", nil, []string{"203.0.113.9"}},
		{"trusted_cf", "192.0.2.5:1234", "CF-Connecting-IP", "203.0.113.9", []string{"192.0.2.0/24"}, []string{"203.0.113.9"}},
		{"cf_missing", "192.0.2.5:1234", "CF-Connecting-IP", "192.0.2.5", []string{"192.0.2.0/24"}, nil},
		{"cf_multi_field", "192.0.2.5:1234", "CF-Connecting-IP", "192.0.2.5", []string{"192.0.2.0/24"}, []string{"203.0.113.9", "203.0.113.10"}},
		{"cf_multi_value", "192.0.2.5:1234", "CF-Connecting-IP", "192.0.2.5", []string{"192.0.2.0/24"}, []string{"203.0.113.9, 203.0.113.10"}},
		{"cf_bad_port", "192.0.2.5:1234", "CF-Connecting-IP", "192.0.2.5", []string{"192.0.2.0/24"}, []string{"203.0.113.9:80"}},
		{"cf_zone", "192.0.2.5:1234", "CF-Connecting-IP", "192.0.2.5", []string{"192.0.2.0/24"}, []string{"fe80::1%eth0"}},
		{"xff_right_to_left", "192.0.2.5:1234", "", "203.0.113.9", []string{"192.0.2.0/24"}, []string{"198.51.100.99, 203.0.113.9, 192.0.2.6"}},
		{"xff_multi_fields", "192.0.2.5:1234", "", "203.0.113.9", []string{"192.0.2.0/24"}, []string{"198.51.100.99, 203.0.113.9", "192.0.2.6"}},
		{"xff_all_trusted", "192.0.2.5:1234", "", "192.0.2.7", []string{"192.0.2.0/24"}, []string{"192.0.2.7, 192.0.2.6"}},
		{"xff_bad_left_fragment", "192.0.2.5:1234", "", "192.0.2.5", []string{"192.0.2.0/24"}, []string{"bad,203.0.113.9,192.0.2.6"}},
		{"xff_empty_fragment", "192.0.2.5:1234", "", "192.0.2.5", []string{"192.0.2.0/24"}, []string{"203.0.113.9,,192.0.2.6"}},
		{"xff_too_long", "192.0.2.5:1234", "", "192.0.2.5", []string{"192.0.2.0/24"}, []string{strings.Repeat("192.0.2.6,", 32) + "203.0.113.9"}},
		{"xff_limit", "192.0.2.5:1234", "", "203.0.113.9", []string{"192.0.2.0/24"}, []string{"203.0.113.9," + strings.TrimSuffix(strings.Repeat("192.0.2.6,", 31), ",")}},
		{"ipv6", "[2001:db8::1]:1234", "", "2001:db8:1::9", []string{"2001:db8::/64"}, []string{"2001:db8:1::9,2001:db8::2"}},
		{"mapped_remote_and_client", "[::ffff:192.0.2.5]:1234", "", "203.0.113.9", []string{"192.0.2.0/24"}, []string{"::ffff:203.0.113.9"}},
		{"remote_without_port", "192.0.2.5", "", "203.0.113.9", []string{"192.0.2.0/24"}, []string{"203.0.113.9"}},
		{"invalid_remote", "not-an-ip", "", "", []string{"192.0.2.0/24"}, []string{"203.0.113.9"}},
	}
	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			p, err := NewPolicy(tc.trusted, tc.header)
			if err != nil {
				t.Fatal(err)
			}
			r := httptest.NewRequest(http.MethodGet, "http://gateway.example/", nil)
			r.RemoteAddr = tc.remote
			header := tc.header
			if header == "" {
				header = "X-Forwarded-For"
			}
			for _, value := range tc.values {
				r.Header.Add(header, value)
			}
			if got := p.Collect(r).IP; got != tc.want {
				t.Fatalf("IP=%q want=%q", got, tc.want)
			}
		})
	}
}

func TestPolicyProtocol(t *testing.T) {
	for _, tc := range []struct {
		name         string
		trusted, tls bool
		values       []string
		want         string
	}{
		{"default_http", false, false, nil, "http"},
		{"untrusted_spoof", false, false, []string{"https"}, "http"},
		{"trusted_https", true, false, []string{"https"}, "https"},
		{"trusted_http", true, false, []string{"http"}, "http"},
		{"multiple_fields", true, false, []string{"https", "http"}, "http"},
		{"multiple_values", true, false, []string{"https,http"}, "http"},
		{"unknown", true, false, []string{"ftp"}, "http"},
		{"tls_cannot_downgrade", true, true, []string{"http"}, "https"},
	} {
		t.Run(tc.name, func(t *testing.T) {
			var cidrs []string
			if tc.trusted {
				cidrs = []string{"192.0.2.0/24"}
			}
			p, err := NewPolicy(cidrs, "")
			if err != nil {
				t.Fatal(err)
			}
			r := httptest.NewRequest(http.MethodGet, "http://gateway.example/", nil)
			r.RemoteAddr = "192.0.2.5:1234"
			if tc.tls {
				r.TLS = &tls.ConnectionState{}
			}
			for _, value := range tc.values {
				r.Header.Add("X-Forwarded-Proto", value)
			}
			if got := p.Collect(r).Proto; got != tc.want {
				t.Fatalf("proto=%s want=%s", got, tc.want)
			}
		})
	}
}

func TestPolicyRejectsInvalidConfiguration(t *testing.T) {
	for _, cidrs := range [][]string{{"bad"}, {"127.0.0.1"}, {"::ffff:192.0.2.0/120"}} {
		if _, err := NewPolicy(cidrs, ""); err == nil {
			t.Errorf("accepted CIDRs %v", cidrs)
		}
	}
	if _, err := NewPolicy(nil, "X-Real-IP"); err == nil {
		t.Error("accepted unknown IP header")
	}
}

func TestCollectDefaultsToUntrustedPeer(t *testing.T) {
	r := httptest.NewRequest(http.MethodGet, "http://gateway.example/", nil)
	r.RemoteAddr = "127.0.0.1:1234"
	r.Header.Set("X-Forwarded-For", "203.0.113.9")
	r.Header.Set("X-Forwarded-Proto", "https")
	f := Collect(r)
	if f.IP != "127.0.0.1" || f.Proto != "http" {
		t.Fatalf("default policy trusts loopback: IP=%s proto=%s", f.IP, f.Proto)
	}
}
