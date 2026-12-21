package fingerprint

import (
	"net/http"
	"strings"

	"rrs/internal/config"
)

type Result struct {
	Present    bool
	Automated  bool
	Mismatch   bool
	Consistent bool
	JA3        string
	JA4        string
	H2         string
	Brand      string
}

// BrandOf 从 UA 推断浏览器品牌（顺序：Edge/Chrome 都含 Safari，先排除 Edge/Chrome）
func BrandOf(uaLower string) string {
	if uaLower == "" {
		return "unknown"
	}
	if strings.Contains(uaLower, "edg/") {
		return "edge"
	}
	if strings.Contains(uaLower, "chrome") {
		return "chrome"
	}
	if strings.Contains(uaLower, "firefox") || strings.Contains(uaLower, "gecko") {
		return "firefox"
	}
	if strings.Contains(uaLower, "safari") {
		return "safari"
	}
	return "unknown"
}

// Classify 读取请求头里的 x-ja3-hash / x-ja4 / x-h2-fingerprint 做 L2 分类。
// 在 tls 模式下，guard 会把算出来的 JA3/JA4 写入请求头后再调用这里。
func Classify(h http.Header, cfg config.FpConfig) Result {
	ja3 := strings.ToLower(h.Get("X-Ja3-Hash"))
	ja4 := strings.ToLower(h.Get("X-Ja4"))
	if ja4 == "" {
		ja4 = strings.ToLower(h.Get("X-Ja4-Hash"))
	}
	h2 := strings.ToLower(h.Get("X-H2-Fingerprint"))
	present := ja3 != "" || ja4 != "" || h2 != ""
	brand := BrandOf(strings.ToLower(h.Get("User-Agent")))

	res := Result{Present: present, JA3: ja3, JA4: ja4, H2: h2, Brand: brand}
	if !present {
		return res
	}

	for _, a := range cfg.Ja3AutomatedHashes {
		if ja3 == strings.ToLower(a) {
			res.Automated = true
			break
		}
	}
	if !res.Automated {
		for _, p := range cfg.Ja4AutomatedPrefixes {
			if strings.HasPrefix(ja4, strings.ToLower(p)) {
				res.Automated = true
				break
			}
		}
	}

	// 命自动化指纹库时优先按自动化处理，不再看品牌是否一致：
	// 否则一个“前缀恰好与某浏览器相同”的脚本指纹会被误判成可信设备。
	expected := cfg.UABrandJa4Prefix[brand]
	if ja4 != "" && expected != "" && !res.Automated {
		res.Consistent = strings.HasPrefix(ja4, strings.ToLower(expected))
		res.Mismatch = !res.Consistent
	}
	return res
}
