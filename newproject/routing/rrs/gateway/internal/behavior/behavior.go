// Package behavior 实现 L3 行为信号：固定窗口限速、点击间隔、referrer 一致性。
package behavior

import (
	"math"
	"net/url"
	"strconv"
	"strings"
	"sync"
	"time"

	"rrs/internal/collector"
	"rrs/internal/config"
)

type Signals struct {
	RateLimited      bool
	RateCount        int
	ClickTooFast     bool
	ClickPlausible   bool
	ReferrerMatch    bool
	ReferrerMismatch bool
}

type Tracker struct {
	cfg         config.BehaviorConfig
	mu          sync.Mutex
	win         map[string]*window
	nextCleanup time.Time
}

type window struct {
	start time.Time
	count int
}

func New(cfg config.BehaviorConfig) *Tracker {
	return &Tracker{cfg: cfg, win: map[string]*window{}}
}

func (t *Tracker) Evaluate(f *collector.Features) Signals {
	return t.evaluateAt(f, time.Now())
}

func (t *Tracker) evaluateAt(f *collector.Features, now time.Time) Signals {
	out := Signals{}

	if t.cfg.RateLimit.Enabled {
		key := f.IP
		if t.cfg.RateLimit.KeyBy == "ua" {
			key = f.UA
			if key == "" {
				key = f.IP
			}
		}
		if key == "" {
			key = "unknown"
		}
		limit := t.cfg.RateLimit.MaxRequests
		if f.IsStaticResource() {
			key = "asset:" + key
			if limit <= math.MaxInt/10 {
				limit *= 10
			}
		} else {
			key = "page:" + key
		}
		duration := time.Duration(t.cfg.RateLimit.WindowSec) * time.Second
		cleanupInterval := min(duration, time.Second)
		t.mu.Lock()
		if t.nextCleanup.IsZero() || !now.Before(t.nextCleanup) {
			for existingKey, existingWindow := range t.win {
				if !now.Before(existingWindow.start.Add(duration)) {
					delete(t.win, existingKey)
				}
			}
			t.nextCleanup = now.Add(cleanupInterval)
		}
		w := t.win[key]
		if w == nil && len(t.win) >= t.cfg.RateLimit.MaxKeys {
			// Unknown keys cannot allocate a bucket while all slots are occupied.
			out.RateLimited = true
		} else {
			if w == nil || !now.Before(w.start.Add(duration)) {
				w = &window{start: now}
				t.win[key] = w
			}
			w.count++
			out.RateCount = w.count
			out.RateLimited = w.count > limit
		}
		t.mu.Unlock()
	}

	if t.cfg.ClickTime.Enabled {
		rawStr := f.Headers.Get(t.cfg.ClickTime.Header)
		if rawStr != "" {
			if raw, err := strconv.ParseFloat(rawStr, 64); err == nil && raw > 0 {
				tsMs := int64(raw)
				if raw > 1e12 {
					// already ms
				} else {
					tsMs = int64(raw * 1000)
				}
				elapsed := now.UnixMilli() - tsMs
				if elapsed >= t.cfg.ClickTime.MinElapsedMs && elapsed <= t.cfg.ClickTime.MaxElapsedMs {
					out.ClickPlausible = true
				} else if elapsed >= 0 && elapsed < t.cfg.ClickTime.MinElapsedMs {
					out.ClickTooFast = true
				}
			}
		}
	}

	if len(t.cfg.Referrer.ExpectedDomains) > 0 && f.Referer != "" {
		host := refererHost(f.Referer)
		// Explicit public site names: the internal proxy Host is not the public origin.
		for _, site := range t.cfg.Referrer.SiteDomains {
			if host != "" && strings.EqualFold(host, site) {
				return out
			}
		}
		hit := false
		for _, d := range t.cfg.Referrer.ExpectedDomains {
			dl := strings.ToLower(d)
			if host == dl || strings.HasSuffix(host, "."+dl) {
				hit = true
				break
			}
		}
		if hit {
			out.ReferrerMatch = true
		} else {
			out.ReferrerMismatch = true
		}
	}

	return out
}

func refererHost(ref string) string {
	u, err := url.Parse(ref)
	if err == nil && u.Host != "" {
		return strings.ToLower(u.Hostname())
	}
	// fallback: split by "/"
	parts := strings.SplitN(ref, "/", 3)
	host := ""
	if len(parts) >= 3 {
		host = parts[2]
	} else if len(parts) == 2 {
		host = parts[1]
	}
	host = strings.ToLower(host)
	if i := strings.IndexByte(host, ':'); i >= 0 {
		host = host[:i]
	}
	return host
}
