package pages

import (
	"math"
	"strconv"
	"strings"
)

// ChallengeLanguage uses the visitor's highest-priority language, with English
// as the fallback for unsupported languages. Equal weights retain header order.
func ChallengeLanguage(header string) string {
	language, best := "en", 0.0
	for _, entry := range strings.Split(header, ",") {
		parts := strings.Split(entry, ";")
		tag := strings.ToLower(strings.TrimSpace(parts[0]))
		if tag == "" {
			continue
		}
		weight := 1.0
		for _, param := range parts[1:] {
			key, value, ok := strings.Cut(strings.TrimSpace(param), "=")
			if strings.EqualFold(key, "q") {
				var err error
				weight, err = strconv.ParseFloat(strings.TrimSpace(value), 64)
				if !ok || err != nil || math.IsNaN(weight) || weight < 0 || weight > 1 {
					weight = 0
				}
				break
			}
		}
		if weight <= best {
			continue
		}
		best = weight
		language = "en"
		if tag == "zh" || strings.HasPrefix(tag, "zh-") {
			language = "zh-CN"
		}
	}
	return language
}

// Keep the source template readable in Chinese. Translate only fixed UI text;
// request values are never interpolated into JavaScript by this function.
var challengeEnglish = strings.NewReplacer(
	`lang="zh-CN"`, `lang="en"`,
	"请稍候…", "Just a moment…",
	"正在验证您的浏览器", "Verifying your browser",
	"这通常只需几秒钟。验证完成后将自动继续。", "This usually takes a few seconds. You will continue automatically once verification is complete.",
	"正在验证…", "Verifying…",
	"站点连接安全检查", "Website connection security check",
	"为确保连接安全，本站需要先完成浏览器验证。", "This website needs to verify your browser before establishing a secure connection.",
	"重新验证", "Verify again",
	"此页面需要 JavaScript 支持。", "JavaScript is required to verify your browser.",
	"已计算 ", "Checked ",
	" 次 · ", " attempts · ",
	" 秒", " seconds",
	"正在确认验证结果…", "Confirming verification…",
	"网络请求超时，请重新验证。", "Network request timed out. Please try again.",
	"验证已过期或无效，请重新验证。", "Verification expired or is invalid. Please try again.",
	"验证未通过，请重新验证。", "Verification failed. Please try again.",
	"验证成功，正在进入站点…", "Verification successful. Opening the site…",
	"网络连接失败，请重新验证。", "Network connection failed. Please try again.",
	"浏览器无法完成验证，请升级浏览器后重试。", "Your browser could not complete verification. Please update it and try again.",
	"当前浏览器无法执行安全验证，请使用 HTTPS 和最新版浏览器。", "Your browser cannot perform security verification. Please use HTTPS and an up-to-date browser.",
	"验证配置无效，请联系站点管理员。", "Invalid verification configuration. Please contact the site administrator.",
	"验证计算超时，请重新验证。", "Verification timed out. Please try again.",
	"安全验证", "Security verification",
)

func LocalizeChallenge(html, language string) string {
	if language == "zh-CN" {
		return html
	}
	return challengeEnglish.Replace(html)
}
