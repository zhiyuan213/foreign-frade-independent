// Package config 加载配置，并在服务启动前校验代理信任与限流参数。
package config

import (
	"encoding/json"
	"fmt"
	"math"
	"os"
	"regexp"
	"time"

	"rrs/internal/collector"
)

type Config struct {
	Server       ServerConfig `json:"server"`
	VisitorGuard VGConfig     `json:"visitorGuard"`
}

type ServerConfig struct {
	Port           int      `json:"port"`
	Mode           string   `json:"mode"`    // "http"（默认）或 "tls"
	Host           string   `json:"host"`    // 监听地址，默认 0.0.0.0；生产若只服务本机 nginx 可设 127.0.0.1 避免暴露公网
	TLSCert        string   `json:"tlsCert"` // tls 模式必填
	TLSKey         string   `json:"tlsKey"`  // tls 模式必填
	TrustedProxies []string `json:"trustedProxies"`
	ClientIPHeader string   `json:"clientIPHeader"`
	// EdgeFingerprintSecret HTTP 模式下边缘（CF Worker / 受信反代）注入
	// x-ja3-hash / x-ja4 的共享密钥，请求需带 X-Rrs-Edge-Token。
	// 为空时 HTTP 模式一律剥离这些头，L2 仅在 tls 模式生效。
	EdgeFingerprintSecret string `json:"edgeFingerprintSecret"`
	// PaymentReturnSecret 校验支付回跳 ozpb_pay / ozpb_fly / ozpb_return 的
	// HMAC-SHA256 签名（ozpb_sig），与 WordPress payment-bridge 的
	// OZPB_PAYMENT_RETURN_SECRET / ozpb_settings.return_secret 一致。
	// 为空时保持旧行为：只做形态校验（不验签）。
	PaymentReturnSecret string `json:"paymentReturnSecret"`
	// PaymentReturnSecretPrevious 是轮换期的上一版密钥；新旧链接都可验过。
	PaymentReturnSecretPrevious string `json:"paymentReturnSecretPrevious,omitempty"`
}

type VGConfig struct {
	JsChallengeEnabled    bool                       `json:"jsChallengeEnabled"`
	CookieName            string                     `json:"cookieName"`
	TTLSec                int64                      `json:"ttlSec"`
	BrowserVerifiedTTLSec int64                      `json:"browserVerifiedTtlSec,omitempty"`
	Secret                string                     `json:"secret"`
	Thresholds            Thresholds                 `json:"thresholds"`
	Signals               map[string]int             `json:"signals"`
	UATrusted             []string                   `json:"uaTrusted"`
	UAHeadless            []string                   `json:"uaHeadless"`
	UABot                 []string                   `json:"uaBot"`
	Fingerprint           FpConfig                   `json:"fingerprint"`
	Behavior              BehaviorConfig             `json:"behavior"`
	Network               NetworkConfig              `json:"network"`
	PowDifficulty         int                        `json:"powDifficulty"`
	PowTTLSec             int64                      `json:"powTtlSec"`
	RoutesRaw             map[string]json.RawMessage `json:"routes"`
	HTMLRewrite           HTMLRewriteConfig          `json:"htmlRewrite"`
	// IPBlacklist 站点自定义单 IP 黑名单（管理端下发）；命中 HardBlock→bot。
	IPBlacklist []string `json:"ipBlacklist,omitempty"`
	// NoChallengePaths 按路径前缀豁免 PoW 挑战并按原路由放行。
	// 后台冷门路径请用 Gated/Legacy/SSO，勿再把 /wp-login.php 放这里（会 soft-bot→A）。
	NoChallengePaths []string `json:"noChallengePaths,omitempty"`
	// LegacyAdminPaths 旧 WP 管理路径（默认 /wp-login.php、/wp-admin/）：
	// 无 verified → B；有 verified → 302 到对应 gated 路径。
	LegacyAdminPaths []string `json:"legacyAdminPaths,omitempty"`
	// GatedAdminPaths 冷门后台路径（默认 /oz-login.php、/oz-admin/）：
	// 仅 verified 进 A（上游映射为 wp-*）；未 verified 软 bot→B，suspect→挑战。
	GatedAdminPaths []string `json:"gatedAdminPaths,omitempty"`
	// SSOPaths admin-bridge SSO（默认 /wp-json/ozab/v1/sso/）：跳过 PoW 进 A。
	SSOPaths []string `json:"ssoPaths,omitempty"`
	// Sticky 同一访客短时固定版本（减少爬虫 diff 告警）。
	Sticky StickyConfig `json:"sticky"`
	// TikTok 同入口渠道识别与 ttclid 门控。默认只识别、不执行（观察模式），
	// 显式 enforce=true 才把「渠道内无有效 ttclid 的页面导航」硬分流到 B。
	TikTok TikTokConfig `json:"tiktok,omitempty"`
	// ExposeVisitorHeaders 为 true 时才对外返回 X-Visitor-* / X-Challenge-* /
	// X-Proxied-Target（便于测试与临时排障）。未配置或 false 时默认不暴露，
	// 避免 curl -I 即可读出 cloak 分流判据。
	ExposeVisitorHeaders *bool `json:"exposeVisitorHeaders,omitempty"`
}

// ExposeVisitorHeadersEnabled 仅显式 true 时对外暴露调试头；默认关闭。
func (v VGConfig) ExposeVisitorHeadersEnabled() bool {
	return v.ExposeVisitorHeaders != nil && *v.ExposeVisitorHeaders
}

// StickyConfig 粘性版本缓存：同一 IP+指纹在 ttlSec 内固定返回同一版本，
// 避免每次刷新都因瞬时信号抖动而在 A站/B站之间切换。
// enabled 为 nil（未配置）时默认开启，显式写 false 才关闭。
type StickyConfig struct {
	Enabled    *bool  `json:"enabled,omitempty"`
	TTLSec     int64  `json:"ttlSec"`     // 粘性窗口，默认 2700（45 分钟），建议 1800~3600
	MaxEntries int    `json:"maxEntries"` // 进程内条目上限，默认 50000
	KeyBy      string `json:"keyBy"`      // ip | ip_ua | ip_fp，默认 ip_fp
}

// IsEnabled 未配置 enabled 时视为开启。
func (s StickyConfig) IsEnabled() bool { return s.Enabled == nil || *s.Enabled }

// TTLSecondsOrDefault 返回生效的粘性窗口（秒）。
func (s StickyConfig) TTLSecondsOrDefault() int64 {
	if s.TTLSec <= 0 {
		return 2700
	}
	return s.TTLSec
}

// MaxEntriesOrDefault 返回生效的条目上限。
func (s StickyConfig) MaxEntriesOrDefault() int {
	if s.MaxEntries <= 0 {
		return 50000
	}
	return s.MaxEntries
}

// TikTokConfig 是「同入口 TikTok 渠道分流」配置。
//
// 渠道识别（任一命中）：query 带 ttclid、utm_source 命中 UTMSources、
// UA 命中 UAChannels。识别本身不改变路由，只写入 tiktok_channel 诊断原因；
// 只有 Enforce=true 时才把「渠道内页面导航 + 无有效 ttclid + 无过门凭证」
// 硬分流到 bot/B（不触发 bot 路由 PoW）。
type TikTokConfig struct {
	// Enabled 渠道识别开关；省略默认开启（仅识别，不改变路由）。
	Enabled *bool `json:"enabled,omitempty"`
	// Enforce 门控执行开关；省略/false 为观察模式（只打 tiktok_gate_would_block）。
	Enforce *bool `json:"enforce,omitempty"`
	// UTMSources 命中即视为 TikTok 渠道的 utm_source 值（大小写不敏感）。
	// 省略时默认仅 ["tiktok"]；显式配置（含空数组）会整体替换默认值。
	UTMSources []string `json:"utmSources"`
	// UAChannels 渠道 UA 子串（大小写不敏感）。只做渠道标签，绝不进 uaBot。
	// 省略时使用内置 TikTok/ByteDance WebView 标记；显式配置整体替换。
	UAChannels []string `json:"uaChannels"`
	// TTCLIDMinLen / TTCLIDMaxLen 有效 ttclid 的长度边界；0 使用默认 8 / 512。
	TTCLIDMinLen int `json:"ttclidMinLen,omitempty"`
	TTCLIDMaxLen int `json:"ttclidMaxLen,omitempty"`
	// TTCLIDPattern 有效 ttclid 的字符集（Go regexp；默认 URL-safe 字符集）。
	TTCLIDPattern string `json:"ttclidPattern,omitempty"`
	// PassTTLSec 「已过门」凭证有效期；0 使用默认 86400（24h，覆盖购物会话）。
	PassTTLSec int64 `json:"passTtlSec,omitempty"`
	// PassCookieName 过门凭证 cookie 名；0 值使用默认 "_rrs_tiktok_pass"。不参与热下发。
	PassCookieName string `json:"passCookieName,omitempty"`
}

// 默认值集中在这里，便于 tiktok 识别包与 guard 共用同一套语义。
const (
	defaultTikTokTTCLIDMinLen   = 8
	defaultTikTokTTCLIDMaxLen   = 512
	defaultTikTokPassTTLSec     = 86400
	defaultTikTokPassCookieName = "_rrs_tiktok_pass"
)

var (
	// URL-safe 字符集：ttclid 常见形态是点分 + base64url 片段。
	defaultTikTokTTCLIDPattern = `^[A-Za-z0-9._~+=-]+$`
	defaultTikTokUAChannels    = []string{"musical_ly", "trill_", "bytedancewebview", "ttwebview", "aweme"}
	defaultTikTokUTMSources    = []string{"tiktok"}
	cookieNameRe               = regexp.MustCompile(`^[A-Za-z0-9_.-]+$`)
)

// IsEnabled 未配置 enabled 时视为开启（只识别，不改变路由）。
func (t TikTokConfig) IsEnabled() bool { return t.Enabled == nil || *t.Enabled }

// EnforceEnabled 仅显式 true 时执行门控；默认观察模式。
func (t TikTokConfig) EnforceEnabled() bool { return t.Enforce != nil && *t.Enforce }

func (t TikTokConfig) UTMSourcesOrDefault() []string {
	if t.UTMSources == nil {
		return append([]string(nil), defaultTikTokUTMSources...)
	}
	return append([]string(nil), t.UTMSources...)
}

func (t TikTokConfig) UAChannelsOrDefault() []string {
	if t.UAChannels == nil {
		return append([]string(nil), defaultTikTokUAChannels...)
	}
	return append([]string(nil), t.UAChannels...)
}

func (t TikTokConfig) TTCLIDMinLenOrDefault() int {
	if t.TTCLIDMinLen <= 0 {
		return defaultTikTokTTCLIDMinLen
	}
	return t.TTCLIDMinLen
}

func (t TikTokConfig) TTCLIDMaxLenOrDefault() int {
	if t.TTCLIDMaxLen <= 0 {
		return defaultTikTokTTCLIDMaxLen
	}
	return t.TTCLIDMaxLen
}

func (t TikTokConfig) TTCLIDPatternOrDefault() string {
	if t.TTCLIDPattern == "" {
		return defaultTikTokTTCLIDPattern
	}
	return t.TTCLIDPattern
}

func (t TikTokConfig) PassTTLSecOrDefault() int64 {
	if t.PassTTLSec <= 0 {
		return defaultTikTokPassTTLSec
	}
	return t.PassTTLSec
}

func (t TikTokConfig) PassCookieNameOrDefault() string {
	if t.PassCookieName == "" {
		return defaultTikTokPassCookieName
	}
	return t.PassCookieName
}

// HTMLRewriteConfig 控制代理 HTML 的绝对 URL 重写：把目标源站与站点
// 自有域名（referrer.siteDomains）替换为网关入口 origin，使页面资产
// 走同源、不暴露真实源站。由 SaaS 站点配置（html_rewrite）下发开关。
type HTMLRewriteConfig struct {
	Enabled bool `json:"enabled"`
}

// Routes 把 routes 块里的 user/bot 解析成 Route（忽略 _comment 等字符串键）。
func (v *VGConfig) Routes() map[string]Route {
	out := map[string]Route{}
	for k, raw := range v.RoutesRaw {
		if k == "_comment" {
			continue
		}
		var r Route
		if err := json.Unmarshal(raw, &r); err == nil {
			out[k] = r
		}
	}
	return out
}

// Clone 深拷贝所有 map 与 slice，使调用方无法通过共享引用改写运行中的
// 配置快照。热下发会先克隆 CurrentVG 再合并字段，避免并发读写 routes map。
func (v VGConfig) Clone() VGConfig {
	out := v
	out.Signals = cloneMap(v.Signals)
	out.UATrusted = cloneStrings(v.UATrusted)
	out.UAHeadless = cloneStrings(v.UAHeadless)
	out.UABot = cloneStrings(v.UABot)

	out.Fingerprint.UABrandJa4Prefix = cloneMap(v.Fingerprint.UABrandJa4Prefix)
	out.Fingerprint.Ja4AutomatedPrefixes = cloneStrings(v.Fingerprint.Ja4AutomatedPrefixes)
	out.Fingerprint.Ja3AutomatedHashes = cloneStrings(v.Fingerprint.Ja3AutomatedHashes)

	out.Behavior.Referrer.ExpectedDomains = cloneStrings(v.Behavior.Referrer.ExpectedDomains)
	out.Behavior.Referrer.SiteDomains = cloneStrings(v.Behavior.Referrer.SiteDomains)

	if v.Network.Lists != nil {
		lists := make(map[string]NetworkListConf, len(v.Network.Lists))
		for name, lc := range v.Network.Lists {
			lists[name] = lc
		}
		out.Network.Lists = lists
	}
	out.Network.Geo.AllowCountries = cloneStrings(v.Network.Geo.AllowCountries)
	out.Network.Geo.DenyCountries = cloneStrings(v.Network.Geo.DenyCountries)

	out.RoutesRaw = cloneRoutes(v.RoutesRaw)
	out.IPBlacklist = cloneStrings(v.IPBlacklist)
	out.NoChallengePaths = cloneStrings(v.NoChallengePaths)
	out.LegacyAdminPaths = cloneStrings(v.LegacyAdminPaths)
	out.GatedAdminPaths = cloneStrings(v.GatedAdminPaths)
	out.SSOPaths = cloneStrings(v.SSOPaths)

	out.TikTok.UTMSources = cloneStrings(v.TikTok.UTMSources)
	out.TikTok.UAChannels = cloneStrings(v.TikTok.UAChannels)
	if v.TikTok.Enabled != nil {
		enabled := *v.TikTok.Enabled
		out.TikTok.Enabled = &enabled
	}
	if v.TikTok.Enforce != nil {
		enforce := *v.TikTok.Enforce
		out.TikTok.Enforce = &enforce
	}

	if v.Sticky.Enabled != nil {
		enabled := *v.Sticky.Enabled
		out.Sticky.Enabled = &enabled
	}
	if v.ExposeVisitorHeaders != nil {
		expose := *v.ExposeVisitorHeaders
		out.ExposeVisitorHeaders = &expose
	}
	return out
}

func cloneStrings(in []string) []string {
	if in == nil {
		return nil
	}
	return append([]string{}, in...)
}

func cloneMap[K comparable, V any](in map[K]V) map[K]V {
	if in == nil {
		return nil
	}
	out := make(map[K]V, len(in))
	for k, val := range in {
		out[k] = val
	}
	return out
}

func cloneRoutes(in map[string]json.RawMessage) map[string]json.RawMessage {
	if in == nil {
		return nil
	}
	out := make(map[string]json.RawMessage, len(in))
	for k, raw := range in {
		out[k] = append(json.RawMessage(nil), raw...)
	}
	return out
}

type Thresholds struct {
	Bot     int `json:"bot"`
	Trusted int `json:"trusted"`
}

type FpConfig struct {
	UABrandJa4Prefix     map[string]string `json:"uaBrandJa4Prefix"`
	Ja4AutomatedPrefixes []string          `json:"ja4AutomatedPrefixes"`
	Ja3AutomatedHashes   []string          `json:"ja3AutomatedHashes"`
}

// NetworkConfig 是 L0 网络层（IP 信誉/CIDR/机房/GeoIP）配置。
// 真实客户端 IP 的可信代理链在 server.trustedProxies / clientIPHeader 配置，这里不重复。
type NetworkConfig struct {
	Enabled bool                       `json:"enabled"`
	DataDir string                     `json:"dataDir"`
	Lists   map[string]NetworkListConf `json:"lists"`
	Geo     NetworkGeoConf             `json:"geo"`
}

// NetworkListConf 单个 CIDR 列表；action 为 block（命中即 bot）或 penalty（仅扣分）。
type NetworkListConf struct {
	Enabled bool   `json:"enabled"`
	File    string `json:"file"`
	Action  string `json:"action"`
}

type NetworkGeoConf struct {
	Action         string   `json:"action,omitempty"`
	Enabled        bool     `json:"enabled"`
	File           string   `json:"file"`
	AllowCountries []string `json:"allowCountries"`
	DenyCountries  []string `json:"denyCountries"`
}

type BehaviorConfig struct {
	RateLimit struct {
		Enabled     bool   `json:"enabled"`
		WindowSec   int64  `json:"windowSec"`
		MaxRequests int    `json:"maxRequests"`
		MaxKeys     int    `json:"maxKeys"`
		KeyBy       string `json:"keyBy"`
	} `json:"rateLimit"`
	ClickTime struct {
		Enabled      bool   `json:"enabled"`
		MinElapsedMs int64  `json:"minElapsedMs"`
		MaxElapsedMs int64  `json:"maxElapsedMs"`
		Header       string `json:"header"`
	} `json:"clickTime"`
	Referrer struct {
		ExpectedDomains []string `json:"expectedDomains"`
		SiteDomains     []string `json:"siteDomains"`
	} `json:"referrer"`
}

type Route struct {
	Target string    `json:"target"`
	Mode   string    `json:"mode"`          // proxy | redirect
	Pow    *RoutePow `json:"pow,omitempty"` // 按路由覆盖 PoW（A站/B站各自挑战开关与难度）
}

// RoutePow 覆盖全局 jsChallengeEnabled / powDifficulty，让 A站(user 路由)与
// B站(bot 路由)可配置不同严格度。enabled/difficulty 均为可选，缺省回落到全局值。
type RoutePow struct {
	Enabled    *bool `json:"enabled,omitempty"`    // 覆盖 jsChallengeEnabled
	Difficulty *int  `json:"difficulty,omitempty"` // 覆盖 powDifficulty
}

func Load(path string) (*Config, error) {
	b, err := os.ReadFile(path)
	if err != nil {
		return nil, fmt.Errorf("read config: %w", err)
	}
	var c Config
	// 解码前赋默认值，显式 maxKeys=0 会保留并被校验拒绝。
	c.VisitorGuard.Behavior.RateLimit.MaxKeys = 10000
	if err := json.Unmarshal(b, &c); err != nil {
		return nil, fmt.Errorf("parse config: %w", err)
	}
	c.applyDefaults()
	if c.Server.Mode == "tls" {
		if c.Server.TLSCert == "" || c.Server.TLSKey == "" {
			return nil, fmt.Errorf("server.mode=tls requires server.tlsCert and server.tlsKey")
		}
	} else {
		c.Server.Mode = "http"
	}
	if c.Server.Port == 0 {
		c.Server.Port = 8081
	}
	if c.Server.Host == "" {
		c.Server.Host = "0.0.0.0"
	}
	if err := c.Validate(); err != nil {
		return nil, err
	}
	return &c, nil
}

// Validate 也供直接构造 Config 的调用方在创建 Guard 前检查边界。
func (c *Config) Validate() error {
	if _, err := collector.NewPolicy(c.Server.TrustedProxies, c.Server.ClientIPHeader); err != nil {
		return err
	}
	if s := c.Server.EdgeFingerprintSecret; s != "" && len(s) < 16 {
		return fmt.Errorf("server.edgeFingerprintSecret must be at least 16 characters")
	}
	for name, s := range map[string]string{
		"server.paymentReturnSecret":         c.Server.PaymentReturnSecret,
		"server.paymentReturnSecretPrevious": c.Server.PaymentReturnSecretPrevious,
	} {
		if s != "" && (len(s) < 16 || len(s) > 256) {
			return fmt.Errorf("%s must be 16..256 characters", name)
		}
	}
	r := c.VisitorGuard.Behavior.RateLimit
	if r.Enabled {
		if r.WindowSec <= 0 || r.WindowSec > math.MaxInt64/int64(time.Second) {
			return fmt.Errorf("behavior.rateLimit.windowSec must be positive and fit time.Duration")
		}
		if r.MaxRequests <= 0 || r.MaxKeys <= 0 {
			return fmt.Errorf("behavior.rateLimit.maxRequests and maxKeys must be positive")
		}
	}
	if st := c.VisitorGuard.Sticky; st.IsEnabled() {
		if st.TTLSec != 0 && (st.TTLSec < 10 || st.TTLSec > 86400) {
			return fmt.Errorf("sticky.ttlSec must be within 10..86400 seconds")
		}
		if st.MaxEntries != 0 && (st.MaxEntries < 1 || st.MaxEntries > 1000000) {
			return fmt.Errorf("sticky.maxEntries must be within 1..1000000")
		}
		switch st.KeyBy {
		case "", "ip", "ip_ua", "ip_fp":
		default:
			return fmt.Errorf("sticky.keyBy must be one of ip / ip_ua / ip_fp")
		}
	}
	if tk := c.VisitorGuard.TikTok; tk.IsEnabled() {
		minLen, maxLen := tk.TTCLIDMinLenOrDefault(), tk.TTCLIDMaxLenOrDefault()
		if minLen < 1 || maxLen < minLen || maxLen > 4096 {
			return fmt.Errorf("tiktok.ttclidMinLen/ttclidMaxLen must satisfy 1 <= min <= max <= 4096")
		}
		if _, err := regexp.Compile(tk.TTCLIDPatternOrDefault()); err != nil {
			return fmt.Errorf("tiktok.ttclidPattern invalid: %w", err)
		}
		if v := tk.PassTTLSec; v != 0 && (v < 60 || v > 31536000) {
			return fmt.Errorf("tiktok.passTtlSec must be within 60..31536000 seconds")
		}
		if name := tk.PassCookieName; name != "" && !cookieNameRe.MatchString(name) {
			return fmt.Errorf("tiktok.passCookieName invalid")
		}
	}
	return nil
}

func (c *Config) applyDefaults() {
	v := &c.VisitorGuard
	if v.CookieName == "" {
		v.CookieName = "_ses"
	}
	if v.TTLSec == 0 {
		v.TTLSec = 600
	}
	if v.Secret == "" {
		v.Secret = "dev-secret-change-me-in-production"
	}
	if v.PowDifficulty == 0 {
		v.PowDifficulty = 3
	}
	if v.PowTTLSec == 0 {
		v.PowTTLSec = 120
	}
	if v.Thresholds.Bot == 0 && v.Thresholds.Trusted == 0 {
		v.Thresholds.Bot = 0
		v.Thresholds.Trusted = 30
	}
}
