// Package scorer 按信号权重打分并做四态分组。
package scorer

import (
	"regexp"
	"strings"

	"rrs/internal/behavior"
	"rrs/internal/collector"
	"rrs/internal/config"
	"rrs/internal/fingerprint"
	"rrs/internal/network"
)

type Verdict struct {
	Score   int
	Group   string // user / suspect / bot
	Reasons []string
}

var htmlRe = regexp.MustCompile(`(?i)text/html`)

// Classify 纯函数：把 L1 特征 + L3 行为信号 + L0 网络信号 → 分数与分组。
// hasVerifiedCookie=true 时直接判 user；但 L0 hardBlock 优先级最高（必走 bot）。
func Classify(f *collector.Features, cfg *config.VGConfig, hasVerified bool, beh behavior.Signals, net network.Result) Verdict {
	reasons := []string{}
	score := 0
	s := cfg.Signals
	uaLower := strings.ToLower(f.UA)

	if strings.TrimSpace(f.UA) != "" {
		for _, x := range cfg.UAHeadless {
			if strings.Contains(uaLower, strings.ToLower(x)) {
				score += s["uaHeadlessMatch"]
				reasons = append(reasons, "ua_headless")
				break
			}
		}
		for _, x := range cfg.UABot {
			if strings.Contains(uaLower, strings.ToLower(x)) {
				score += s["uaBotMatch"]
				reasons = append(reasons, "ua_bot")
				break
			}
		}
		for _, x := range cfg.UATrusted {
			if strings.Contains(uaLower, strings.ToLower(x)) {
				score += s["uaTrustedBrowserMatch"]
				reasons = append(reasons, "ua_trusted")
				break
			}
		}
	} else {
		score += s["uaMissing"]
		reasons = append(reasons, "ua_missing")
	}

	if !f.HasSecFetch {
		score += s["secFetchMissing"]
		reasons = append(reasons, "secfetch_missing")
	} else if f.SecFetch.Mode != "" &&
		f.SecFetch.Mode != "navigate" &&
		f.SecFetch.Mode != "no-cors" &&
		f.SecFetch.Mode != "cors" {
		score += s["secFetchAbnormal"]
		reasons = append(reasons, "secfetch_abnormal")
	}

	if f.Accept != "" && !htmlRe.MatchString(f.Accept) {
		score += s["acceptNotHtml"]
		reasons = append(reasons, "accept_not_html")
	}
	if f.AcceptLanguage == "" {
		score += s["acceptLanguageMissing"]
		reasons = append(reasons, "accept_language_missing")
	}
	if f.Referer != "" {
		score += s["refererPresent"]
		reasons = append(reasons, "referer_present")
	}

	// L2
	fp := fingerprint.Classify(f.Headers, cfg.Fingerprint)
	if fp.Present {
		score += s["l2FingerprintPresent"]
		reasons = append(reasons, "l2_present")
	}
	if fp.Consistent {
		score += s["l2FingerprintConsistent"]
		reasons = append(reasons, "l2_consistent")
	} else if fp.Automated {
		score += s["l2FingerprintAutomated"]
		reasons = append(reasons, "l2_automated")
	} else if fp.Mismatch {
		score += s["l2FingerprintBrandMismatch"]
		reasons = append(reasons, "l2_brand_mismatch")
	}

	// L3
	if beh.RateLimited {
		score += s["l3RateLimited"]
		reasons = append(reasons, "l3_rate_limited")
	}
	if beh.ClickTooFast {
		score += s["l3ClickTooFast"]
		reasons = append(reasons, "l3_click_too_fast")
	} else if beh.ClickPlausible {
		score += s["l3ClickPlausible"]
		reasons = append(reasons, "l3_click_plausible")
	}
	if beh.ReferrerMatch {
		score += s["l3ReferrerMatch"]
		reasons = append(reasons, "l3_referrer_match")
	} else if beh.ReferrerMismatch {
		score += s["l3ReferrerMismatch"]
		reasons = append(reasons, "l3_referrer_mismatch")
	}

	// L0 网络层（内网/回环不会命中任何标签）
	for _, tag := range net.Tags {
		switch tag {
		case "facebook":
			score += s["l0FacebookCrawler"]
			reasons = append(reasons, "l0_facebook")
		case "google":
			score += s["l0GoogleCrawler"]
			reasons = append(reasons, "l0_google")
		case "tiktok":
			score += s["l0TikTokCrawler"]
			reasons = append(reasons, "l0_tiktok")
		case "blacklist":
			score += s["l0Blacklist"]
			reasons = append(reasons, "l0_blacklist")
		case "tor":
			score += s["l0Tor"]
			reasons = append(reasons, "l0_tor")
		case "datacenter":
			score += s["l0Datacenter"]
			reasons = append(reasons, "l0_datacenter")
		case "vpn":
			score += s["l0Vpn"]
			reasons = append(reasons, "l0_vpn")
		case "site_blacklist":
			reasons = append(reasons, "site_blacklist")
		}
	}
	if net.GeoDenied {
		score += s["l0GeoDenied"]
		reasons = append(reasons, "l0_geo_denied")
	}

	group := ""
	switch {
	case net.HardBlock:
		// L0 命中 block 类列表（facebook/google/blacklist/tor），最高优先级，即使带已验证 cookie 也判 bot。
		group = "bot"
		reasons = append(reasons, "l0_hard_block")
	case hasVerified:
		group = "user"
		reasons = append(reasons, "verified_cookie")
	case score <= cfg.Thresholds.Bot:
		group = "bot"
	case score < cfg.Thresholds.Trusted:
		group = "suspect"
	default:
		group = "user"
	}

	return Verdict{Score: score, Group: group, Reasons: reasons}
}
