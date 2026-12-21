package network

import (
	"bytes"
	"compress/gzip"
	"encoding/json"
	"net/netip"
	"os"
	"path/filepath"
	"testing"
)

func writeFixture(t *testing.T, name string, data []byte) string {
	t.Helper()
	p := filepath.Join(t.TempDir(), name)
	if err := os.WriteFile(p, data, 0600); err != nil {
		t.Fatal(err)
	}
	return p
}
func gzipFixture(t *testing.T, text string) []byte {
	t.Helper()
	var b bytes.Buffer
	z := gzip.NewWriter(&b)
	if _, err := z.Write([]byte(text)); err != nil {
		t.Fatal(err)
	}
	if err := z.Close(); err != nil {
		t.Fatal(err)
	}
	return b.Bytes()
}
func TestLoadGeoRejectsCorruption(t *testing.T) {
	valid := gzipFixture(t, "8.8.8.0,8.8.8.255,US\n")
	corrupt := append([]byte(nil), valid...)
	corrupt[len(corrupt)-8] ^= 1
	for name, data := range map[string][]byte{
		"csv":       gzipFixture(t, "1.0.0.0,1.0.0.255,AU\n\"bad\"quote,x,US\n8.8.8.0,8.8.8.255,US\n"),
		"truncated": valid[:len(valid)-5], "checksum": corrupt,
		"empty": gzipFixture(t, ""), "columns": gzipFixture(t, "8.8.8.0,US\n"),
		"address":      gzipFixture(t, "invalid,8.8.8.255,US\n"),
		"reversed":     gzipFixture(t, "8.8.8.255,8.8.8.0,US\n"),
		"mixed-family": gzipFixture(t, "8.8.8.0,2001:4860::,US\n"),
		"overlap":      gzipFixture(t, "8.8.8.0,8.8.8.255,US\n8.8.8.128,8.8.8.200,AU\n"),
	} {
		t.Run(name, func(t *testing.T) {
			if g, err := loadGeo(writeFixture(t, "geo.gz", data)); err == nil {
				t.Fatalf("corrupt geo accepted: %d rows", len(g.rows))
			}
		})
	}
}
func TestLoadCIDRRejectsInvalidData(t *testing.T) {
	for _, body := range []string{"", "# no entries\n", "garbage\n", "8.8.8.0/24\n999.0.0.0/8\n"} {
		if _, err := loadCIDRFile(writeFixture(t, "list.cidr", []byte(body))); err == nil {
			t.Errorf("accepted %q", body)
		}
	}
}
func TestNewRejectsInvalidListAction(t *testing.T) {
	p := writeFixture(t, "list.cidr", []byte("8.8.8.0/24\n"))
	_, err := New(Config{Enabled: true, DataDir: filepath.Dir(p), Lists: map[string]ListConfig{"blacklist": {Enabled: true, File: "list.cidr", Action: "blok"}}})
	if err == nil {
		t.Fatal("unknown action accepted")
	}
}
func TestRangeBoundaries(t *testing.T) {
	rs := &rangeSet{}
	for _, p := range []string{"8.8.8.128/25", "8.8.8.0/25", "8.8.8.64/26", "2001:4860::/126"} {
		rs.addPrefix(netip.MustParsePrefix(p))
	}
	rs.finalize()
	if rs.size() != 2 {
		t.Fatalf("merged ranges=%d", rs.size())
	}
	for ip, want := range map[string]bool{"8.8.7.255": false, "8.8.8.0": true, "8.8.8.255": true, "8.8.9.0": false, "::ffff:8.8.8.1": true, "2001:4860::": true, "2001:4860::3": true, "2001:4860::4": false} {
		if got := rs.contains(netip.MustParseAddr(ip)); got != want {
			t.Errorf("%s contains=%v want=%v", ip, got, want)
		}
	}
}
func TestGeoPolicyAndUnknownRemainUnchanged(t *testing.T) {
	p := writeFixture(t, "geo.gz", gzipFixture(t, "8.8.8.0,8.8.8.255,US\n1.1.1.0,1.1.1.255,AU\n2001:4860::,2001:4860::ffff,US\n"))
	l, err := New(Config{Enabled: true, DataDir: filepath.Dir(p), Geo: GeoConfig{Enabled: true, File: "geo.gz", AllowCountries: []string{"US"}, DenyCountries: []string{"US"}}})
	if err != nil {
		t.Fatal(err)
	}
	for _, ip := range []string{"8.8.8.0", "8.8.8.255", "::ffff:8.8.8.8", "2001:4860::1", "1.1.1.1"} {
		r := l.Classify(ip)
		if !r.GeoDenied || r.HardBlock {
			t.Errorf("geo deny should only signal penalty: %s %+v", ip, r)
		}
	}
	for _, ip := range []string{"9.9.9.9", "invalid", "", "127.0.0.1", "10.0.0.1", "::1", "fc00::1"} {
		r := l.Classify(ip)
		if r.GeoDenied || r.HardBlock {
			t.Errorf("unknown/internal changed: %s %+v", ip, r)
		}
	}
}

func TestGeoSeparatesIPv4FromIPv6Ranges(t *testing.T) {
	// DB-IP 包含覆盖 IPv4-mapped 数值空间的 IPv6 保留段；两种地址族并不冲突。
	p := writeFixture(t, "geo.gz", gzipFixture(t, "::,1fff:ffff:ffff:ffff:ffff:ffff:ffff:ffff,ZZ\n8.8.8.0,8.8.8.255,US\n2001:4860::,2001:4860::ffff,AU\n"))
	g, err := loadGeo(p)
	if err != nil {
		t.Fatal(err)
	}
	for ip, want := range map[string]string{"8.8.8.8": "US", "::ffff:8.8.8.8": "US", "2001:4860::1": "AU", "100::1": "ZZ", "8.8.9.0": ""} {
		if got := g.country(netip.MustParseAddr(ip)); got != want {
			t.Errorf("%s got=%s want=%s", ip, got, want)
		}
	}
}

func TestNetworkDisabledAndMissingFiles(t *testing.T) {
	l, err := New(Config{Enabled: false, Lists: map[string]ListConfig{"missing": {Enabled: true, File: "missing"}}})
	if err != nil || l != nil {
		t.Fatalf("disabled layer=%v err=%v", l, err)
	}
	if r := l.Classify("8.8.8.8"); r.HardBlock || r.GeoDenied {
		t.Fatalf("nil layer result=%+v", r)
	}
	for _, file := range []string{"", "missing.cidr"} {
		_, err = New(Config{Enabled: true, DataDir: t.TempDir(), Lists: map[string]ListConfig{"missing": {Enabled: true, File: file}}})
		if err == nil {
			t.Errorf("enabled missing file %q accepted", file)
		}
	}
}

func TestExactBlockIPsHardBlock(t *testing.T) {
	l := NewExactOnly()
	if err := l.SetExactBlockIPs([]string{"203.0.113.10", "::ffff:203.0.113.10", "2001:db8::1", "not-an-ip", "203.0.113.10/32"}); err == nil {
		t.Fatal("expected error for CIDR/invalid")
	}
	if err := l.SetExactBlockIPs([]string{"203.0.113.10", "2001:db8::1", "203.0.113.10"}); err != nil {
		t.Fatal(err)
	}
	for _, ip := range []string{"203.0.113.10", "::ffff:203.0.113.10"} {
		r := l.Classify(ip)
		if !r.HardBlock || len(r.Tags) != 1 || r.Tags[0] != "site_blacklist" {
			t.Fatalf("%s result=%+v", ip, r)
		}
	}
	if r := l.Classify("203.0.113.11"); r.HardBlock {
		t.Fatalf("unlisted IP blocked: %+v", r)
	}
	if r := l.Classify("2001:db8::1"); !r.HardBlock {
		t.Fatalf("ipv6 not blocked: %+v", r)
	}
	// 清空
	if err := l.SetExactBlockIPs(nil); err != nil {
		t.Fatal(err)
	}
	if r := l.Classify("203.0.113.10"); r.HardBlock {
		t.Fatalf("cleared list still blocks: %+v", r)
	}
}

func TestDefaultBlockAndPenaltyActions(t *testing.T) {
	p := writeFixture(t, "list.cidr", []byte("8.8.8.0/24\n"))
	for _, action := range []string{"", "block", "penalty"} {
		l, err := New(Config{Enabled: true, DataDir: filepath.Dir(p), Lists: map[string]ListConfig{"test": {Enabled: true, File: "list.cidr", Action: action}}})
		if err != nil {
			t.Fatal(err)
		}
		if r := l.Classify("8.8.8.8"); len(r.Tags) != 1 || r.HardBlock != (action != "penalty") {
			t.Errorf("action=%q result=%+v", action, r)
		}
	}
}

func TestGeoBlockRejectsCNAndRequiresDatabase(t *testing.T) {
	p := writeFixture(t, "geo.gz", gzipFixture(t, "1.1.1.0,1.1.1.255,CN\n8.8.8.0,8.8.8.255,US\n2001:4860::,2001:4860::ffff,CN\n"))
	var cfg Config
	if err := json.Unmarshal([]byte(`{"enabled":true,"geo":{"enabled":true,"file":"geo.gz","action":"block","denyCountries":["CN"]}}`), &cfg); err != nil {
		t.Fatal(err)
	}
	cfg.DataDir = filepath.Dir(p)
	l, err := New(cfg)
	if err != nil {
		t.Fatal(err)
	}
	for _, ip := range []string{"1.1.1.1", "2001:4860::1"} {
		if r := l.Classify(ip); !r.GeoDenied || !r.HardBlock {
			t.Errorf("%s: %+v", ip, r)
		}
	}
	if r := l.Classify("8.8.8.8"); r.HardBlock {
		t.Fatalf("US blocked: %+v", r)
	}
	cfg.Geo.File = "missing.gz"
	if _, err := New(cfg); err == nil {
		t.Fatal("block policy must reject missing database")
	}
}
