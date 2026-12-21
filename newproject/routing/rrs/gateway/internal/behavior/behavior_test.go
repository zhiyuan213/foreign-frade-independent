package behavior

import (
	"encoding/json"
	"strconv"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"rrs/internal/collector"
	"rrs/internal/config"
)

func TestRateLimitRejectsNewKeysAtCapacity(t *testing.T) {
	var cfg config.BehaviorConfig
	if err := json.Unmarshal([]byte(`{"rateLimit":{"enabled":true,"windowSec":60,"maxRequests":2,"maxKeys":2}}`), &cfg); err != nil {
		t.Fatal(err)
	}
	tracker := New(cfg)
	for _, ip := range []string{"192.0.2.1", "192.0.2.2"} {
		if got := tracker.Evaluate(&collector.Features{IP: ip}); got.RateLimited {
			t.Fatalf("initial key %s unexpectedly limited", ip)
		}
	}
	got := tracker.Evaluate(&collector.Features{IP: "192.0.2.3"})
	if !got.RateLimited {
		t.Errorf("new key at capacity must be rate limited: %+v", got)
	}
	if len(tracker.win) != 2 {
		t.Errorf("window count = %d, want 2", len(tracker.win))
	}
}

func rateConfig(t *testing.T, windowSec, maxRequests, maxKeys int) config.BehaviorConfig {
	t.Helper()
	raw, err := json.Marshal(map[string]any{"rateLimit": map[string]any{"enabled": true, "windowSec": windowSec, "maxRequests": maxRequests, "maxKeys": maxKeys}})
	if err != nil {
		t.Fatal(err)
	}
	var cfg config.BehaviorConfig
	if err := json.Unmarshal(raw, &cfg); err != nil {
		t.Fatal(err)
	}
	return cfg
}

func TestRateLimitKeepsExistingKeysAtCapacity(t *testing.T) {
	tracker := New(rateConfig(t, 60, 2, 2))
	now := time.Date(2026, 10, 22, 0, 0, 0, 0, time.UTC)
	first := &collector.Features{IP: "192.0.2.1"}
	tracker.evaluateAt(first, now)
	tracker.evaluateAt(&collector.Features{IP: "192.0.2.2"}, now)
	got := tracker.evaluateAt(&collector.Features{IP: "192.0.2.3"}, now)
	if !got.RateLimited || got.RateCount != 0 {
		t.Fatalf("capacity refusal = %+v", got)
	}
	for count := 2; count <= 3; count++ {
		got = tracker.evaluateAt(first, now)
		if got.RateCount != count || got.RateLimited != (count > 2) {
			t.Fatalf("existing key count %d: %+v", count, got)
		}
	}
	if len(tracker.win) != 2 || tracker.win["page:"+first.IP] == nil {
		t.Fatalf("existing keys evicted or capacity exceeded: %+v", tracker.win)
	}
}

func TestRateLimitResetsAtExactWindowBoundary(t *testing.T) {
	tracker := New(rateConfig(t, 60, 1, 1))
	now := time.Date(2026, 10, 22, 0, 0, 0, 0, time.UTC)
	f := &collector.Features{IP: "192.0.2.1"}
	tracker.evaluateAt(f, now)
	if got := tracker.evaluateAt(f, now.Add(60*time.Second-time.Nanosecond)); !got.RateLimited || got.RateCount != 2 {
		t.Fatalf("before expiry: %+v", got)
	}
	if got := tracker.evaluateAt(f, now.Add(60*time.Second)); got.RateLimited || got.RateCount != 1 {
		t.Fatalf("at expiry: %+v", got)
	}
}

func TestRateLimitCleansExpiredKeysOnSchedule(t *testing.T) {
	tracker := New(rateConfig(t, 60, 2, 2))
	now := time.Date(2026, 10, 22, 0, 0, 0, 0, time.UTC)
	tracker.evaluateAt(&collector.Features{IP: "192.0.2.1"}, now)
	tracker.evaluateAt(&collector.Features{IP: "192.0.2.2"}, now.Add(500*time.Millisecond))
	// A scheduled scan expires the first key, while the second key is still live.
	if got := tracker.evaluateAt(&collector.Features{IP: "192.0.2.3"}, now.Add(60*time.Second)); got.RateLimited {
		t.Fatalf("expired key did not free capacity: %+v", got)
	}
	if len(tracker.win) != 2 || tracker.win["page:192.0.2.1"] != nil {
		t.Fatalf("expired key retained: %+v", tracker.win)
	}
	// No extra scan at capacity: the second key remains until the next scheduled scan.
	if got := tracker.evaluateAt(&collector.Features{IP: "192.0.2.4"}, now.Add(60500*time.Millisecond)); !got.RateLimited {
		t.Fatalf("unexpected scan within cleanup interval: %+v", got)
	}
	if tracker.win["page:192.0.2.2"] == nil {
		t.Fatal("expired key cleaned before scheduled scan")
	}
	if got := tracker.evaluateAt(&collector.Features{IP: "192.0.2.4"}, now.Add(61*time.Second)); got.RateLimited || got.RateCount != 1 {
		t.Fatalf("new key did not recover after cleanup: %+v", got)
	}
	if len(tracker.win) != 2 || tracker.win["page:192.0.2.2"] != nil {
		t.Fatalf("scheduled cleanup failed: %+v", tracker.win)
	}
}

func TestRateLimitExpiredExistingKeyResetsBeforeScheduledScan(t *testing.T) {
	tracker := New(rateConfig(t, 60, 1, 2))
	now := time.Date(2026, 10, 22, 0, 0, 0, 0, time.UTC)
	tracker.evaluateAt(&collector.Features{IP: "192.0.2.1"}, now)
	f := &collector.Features{IP: "192.0.2.2"}
	tracker.evaluateAt(f, now.Add(500*time.Millisecond))
	tracker.evaluateAt(&collector.Features{IP: "192.0.2.3"}, now.Add(60*time.Second))
	if got := tracker.evaluateAt(f, now.Add(60500*time.Millisecond)); got.RateLimited || got.RateCount != 1 {
		t.Fatalf("expired existing key must reset immediately: %+v", got)
	}
}

func TestRateLimitConcurrentKeysStayWithinCapacity(t *testing.T) {
	const maxKeys = 8
	tracker := New(rateConfig(t, 60, 2, maxKeys))
	now := time.Date(2026, 10, 22, 0, 0, 0, 0, time.UTC)
	var wg sync.WaitGroup
	var admitted atomic.Int64
	for i := 0; i < 100; i++ {
		wg.Add(1)
		go func(i int) {
			defer wg.Done()
			got := tracker.evaluateAt(&collector.Features{IP: strconv.Itoa(i)}, now)
			if !got.RateLimited {
				admitted.Add(1)
			}
			tracker.mu.Lock()
			size := len(tracker.win)
			tracker.mu.Unlock()
			if size > maxKeys {
				t.Errorf("capacity exceeded: %d", size)
			}
		}(i)
	}
	wg.Wait()
	if len(tracker.win) != maxKeys || admitted.Load() != maxKeys {
		t.Fatalf("keys=%d admitted=%d, want %d", len(tracker.win), admitted.Load(), maxKeys)
	}
}

func TestRateLimitConcurrentSameKeyCountsEveryRequest(t *testing.T) {
	const requests = 100
	tracker := New(rateConfig(t, 60, requests, 1))
	now := time.Date(2026, 10, 22, 0, 0, 0, 0, time.UTC)
	counts := make(chan int, requests)
	var wg sync.WaitGroup
	for i := 0; i < requests; i++ {
		wg.Add(1)
		go func() {
			defer wg.Done()
			got := tracker.evaluateAt(&collector.Features{IP: "192.0.2.1"}, now)
			if got.RateLimited {
				t.Errorf("request unexpectedly limited: %+v", got)
			}
			counts <- got.RateCount
		}()
	}
	wg.Wait()
	close(counts)
	seen := make(map[int]bool)
	for count := range counts {
		seen[count] = true
	}
	for count := 1; count <= requests; count++ {
		if !seen[count] {
			t.Errorf("missing count %d", count)
		}
	}
	if got := tracker.evaluateAt(&collector.Features{IP: "192.0.2.1"}, now); !got.RateLimited || got.RateCount != requests+1 {
		t.Fatalf("next request: %+v", got)
	}
}
