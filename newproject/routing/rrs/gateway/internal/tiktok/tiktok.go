// Package tiktok 识别「同入口」的 TikTok 渠道流量，并判定 ttclid 是否可用于放行。
//
// 渠道识别只是分类，不改变路由：调用方负责把 Result 转成诊断 reason，
// 并在 Enforce=true 时对「无有效 ttclid 的页面导航」执行硬分流。
package tiktok

import (
	"regexp"
	"strings"
	"sync"

	"rrs/internal/collector"
	"rrs/internal/config"
)

// Result 是一次渠道识别结果。
type Result struct {
	Channel       bool // 命中任一渠道信号（ttclid / utm_source / UA 标签）
	TTCLIDPresent bool // query 带非空 ttclid
	TTCLIDValid   bool // ttclid 通过长度/字符集/占位校验
}

// Detect 按配置识别 TikTok 渠道。未启用或请求为空时返回零值。
func Detect(f *collector.Features, cfg config.TikTokConfig) Result {
	var r Result
	if f == nil || !cfg.IsEnabled() {
		return r
	}
	if f.Query != nil {
		if v := f.Query.Get("ttclid"); v != "" {
			r.Channel = true
			r.TTCLIDPresent = true
			r.TTCLIDValid = ValidTTCLID(v, cfg)
		}
		if !r.Channel && matchesUTM(f.Query.Get("utm_source"), cfg.UTMSourcesOrDefault()) {
			r.Channel = true
		}
	}
	if !r.Channel && matchesUA(f.UA, cfg.UAChannelsOrDefault()) {
		r.Channel = true
	}
	return r
}

// ValidTTCLID 对 ttclid 做保守的本地校验：长度、字符集、宏/占位拒绝。
// 不验签（v1 设计如此）：它能挡住未展开的广告宏和明显的占位值，
// 但不能防住伪造 —— 门控是流量分类器，不是安全边界。
func ValidTTCLID(raw string, cfg config.TikTokConfig) bool {
	if raw == "" || raw != strings.TrimSpace(raw) {
		return false
	}
	if n := len(raw); n < cfg.TTCLIDMinLenOrDefault() || n > cfg.TTCLIDMaxLenOrDefault() {
		return false
	}
	lower := strings.ToLower(raw)
	// 广告后台未展开的宏（__TTCLID__ / {ttclid} / {{ttclid}}）与常见占位。
	if strings.Contains(lower, "ttclid") || strings.ContainsAny(raw, "{}[]") {
		return false
	}
	if strings.HasPrefix(raw, "__") && strings.HasSuffix(raw, "__") {
		return false
	}
	switch lower {
	case "test", "null", "undefined", "true", "false", "none":
		return false
	}
	re := patternFor(cfg.TTCLIDPatternOrDefault())
	return re != nil && re.MatchString(raw)
}

var (
	patternMu    sync.Mutex
	patternCache = map[string]*regexp.Regexp{}
)

// patternFor 缓存已编译的 ttclid 正则；配置校验阶段已保证可编译，
// 运行期编译失败按「无效」处理而不是 panic。
func patternFor(pattern string) *regexp.Regexp {
	patternMu.Lock()
	defer patternMu.Unlock()
	if re, ok := patternCache[pattern]; ok {
		return re
	}
	re, err := regexp.Compile(pattern)
	if err != nil {
		re = nil
	}
	patternCache[pattern] = re
	return re
}

func matchesUTM(value string, allowed []string) bool {
	value = strings.ToLower(strings.TrimSpace(value))
	if value == "" {
		return false
	}
	for _, a := range allowed {
		if a = strings.ToLower(strings.TrimSpace(a)); a != "" && value == a {
			return true
		}
	}
	return false
}

func matchesUA(ua string, markers []string) bool {
	ua = strings.ToLower(strings.TrimSpace(ua))
	if ua == "" {
		return false
	}
	for _, m := range markers {
		if m = strings.ToLower(strings.TrimSpace(m)); m != "" && strings.Contains(ua, m) {
			return true
		}
	}
	return false
}
