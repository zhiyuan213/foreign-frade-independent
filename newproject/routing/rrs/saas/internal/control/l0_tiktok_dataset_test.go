package control

import (
	"strings"
	"testing"
	"time"
)

func l0ReportWith(names []string) L0UpdateReport {
	now := time.Now().UTC().Truncate(time.Second)
	n := int64(10)
	entries := make([]L0DatasetUpdate, 0, len(names))
	for _, name := range names {
		entries = append(entries, L0DatasetUpdate{Name: name, Status: "success", CurrentCount: &n, UpdatedCount: n})
	}
	return L0UpdateReport{
		RunID:      "12345678-1234-4234-8234-123456789abc",
		Source:     "test-host",
		StartedAt:  now.Add(-time.Minute),
		FinishedAt: now,
		Status:     "success",
		Datasets:   entries,
	}
}

func TestL0ReportAcceptsTikTokDataset(t *testing.T) {
	names := []string{"facebook", "google", "datacenter", "vpn", "blacklist", "tor", "tiktok", "geo"}
	if err := l0ReportWith(names).validate(); err != nil {
		t.Fatalf("tiktok dataset rejected: %v", err)
	}
}

func TestL0ReportStillRequiresExactDatasetSet(t *testing.T) {
	old := []string{"facebook", "google", "datacenter", "vpn", "blacklist", "tor", "geo"}
	if err := l0ReportWith(old).validate(); err == nil || !strings.Contains(err.Error(), "数据集") {
		t.Fatalf("seven-dataset report should be rejected, got %v", err)
	}
	dup := append([]string{}, old...)
	dup[0] = "tiktok"
	dup[1] = "tiktok"
	if err := l0ReportWith(dup).validate(); err == nil {
		t.Fatal("duplicate dataset names must be rejected")
	}
}
