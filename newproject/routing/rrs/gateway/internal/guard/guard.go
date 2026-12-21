// Package guard 是访客识别分发中间件：proxy / redirect / challenge。
package guard

import (
	"crypto/hmac"
	"crypto/sha256"
	"crypto/subtle"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log"
	"net"
	"net/http"
	"net/http/httputil"
	"net/url"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"time"

	"rrs/internal/behavior"
	"rrs/internal/collector"
	"rrs/internal/config"
	"rrs/internal/network"
	"rrs/internal/pow"
	"rrs/internal/scorer"
	"rrs/internal/sticky"
	"rrs/internal/tiktok"
	"rrs/web/pages"
)

type Visitor struct {
	Score   int
	Group   string
	Reasons []string
	Feat    *collector.Features
	Net     network.Result
	// Sticky 记录本次结论是否来自粘性缓存：disabled/hit/miss/escalate/skip。
	// StickyAge 命中时为该结论已存在秒数，便于线上确认粘性是否真的生效。
	Sticky    string
	StickyAge int
	// passToken 是本次请求签发的 TikTok「已过门」凭证；仅在最终进 A 时下发，
	// 避免把未过门的渠道流量写成凭证。
	passToken string
}

// snapshot 是单次请求使用的不可变配置视图。Apply 在写锁下整体替换它，
// 处理中的请求固定使用进入时拿到的快照，实现原子热切换。
type snapshot struct {
	vg           config.VGConfig
	policy       *collector.Policy
	netLayer     *network.Layer
	tracker      *behavior.Tracker
	edgeFPSecret string
	// paymentReturnSecrets 非空时，ozpb_* 回跳必须带匹配的 HMAC 签名；
	// 顺序为当前密钥、上一版密钥（轮换期）。
	paymentReturnSecrets []string
}

type Guard struct {
	// UpstreamTransport is an embedding/test dependency; nil enforces public-only egress.
	// Set before serving requests; never populate from tenant configuration.
	UpstreamTransport http.RoundTripper

	mu   sync.RWMutex
	snap snapshot
	// sticky 是进程内「同一访客短时固定版本」缓存，配置热切换时保留既有条目。
	sticky           *sticky.Cache
	tiktokChannel    atomic.Uint64
	tiktokValid      atomic.Uint64
	tiktokWouldBlock atomic.Uint64
	tiktokEnforced   atomic.Uint64
	// 静态页面不会因配置热切换变化，放在 Guard 上不变更。
	cloakHTML string
	adHTML    string
	chHTML    string
	// chiFp 在 tls 模式下由 server 注入：从 *tls.ClientHelloInfo 算出的 ja3/ja4。
	// 一次连接一次，挂在 request context 上即可；这里保留 hook 便于测试。

	// testPanic 仅同包测试置 true，强制 Middleware 入口 panic，用于校验 recover 路径。
	testPanic bool
}

func New(cfg *config.Config) (*Guard, error) {
	if err := cfg.Validate(); err != nil {
		return nil, err
	}
	s, err := buildSnapshot(cfg)
	if err != nil {
		return nil, err
	}
	if s.netLayer != nil {
		log.Printf("[guard] L0 网络层已加载: %v", s.netLayer.Stats())
	}
	if st := cfg.VisitorGuard.Sticky; st.IsEnabled() {
		log.Printf("[guard] 粘性版本缓存已启用: ttl=%ds keyBy=%s maxEntries=%d",
			st.TTLSecondsOrDefault(), st.KeyBy, st.MaxEntriesOrDefault())
	}
	return &Guard{
		snap:      s,
		sticky:    sticky.New(s.vg.Sticky),
		cloakHTML: pages.MustRead("cloak.html"),
		adHTML:    pages.MustRead("ad.html"),
		chHTML:    pages.MustRead("challenge.html"),
	}, nil
}

func buildSnapshot(cfg *config.Config) (snapshot, error) {
	policy, err := collector.NewPolicy(cfg.Server.TrustedProxies, cfg.Server.ClientIPHeader)
	if err != nil {
		return snapshot{}, err
	}
	netLayer, err := buildNetwork(cfg.VisitorGuard)
	if err != nil {
		return snapshot{}, err
	}
	// snapshot 必须独占配置中的 map/slice，避免调用方在 Apply 之后
	// 继续改写同一份对象而绕过热切换。
	vg := cfg.VisitorGuard.Clone()
	var paymentSecrets []string
	for _, s := range []string{cfg.Server.PaymentReturnSecret, cfg.Server.PaymentReturnSecretPrevious} {
		if s != "" {
			paymentSecrets = append(paymentSecrets, s)
		}
	}
	return snapshot{
		vg:                   vg,
		policy:               policy,
		netLayer:             netLayer,
		tracker:              behavior.New(vg.Behavior),
		edgeFPSecret:         cfg.Server.EdgeFingerprintSecret,
		paymentReturnSecrets: paymentSecrets,
	}, nil
}

// Apply 在运行期原子替换配置：先完整校验并构建新快照，成功后再写锁切换，
// 保证任一时刻生效的都是完整、可用的配置；失败保留旧配置。
func (g *Guard) Apply(cfg *config.Config) error {
	if err := cfg.Validate(); err != nil {
		return err
	}
	s, err := buildSnapshot(cfg)
	if err != nil {
		return err
	}
	g.mu.Lock()
	g.snap = s
	g.mu.Unlock()
	// 粘性缓存跟随新配置调整窗口/容量；keyBy 变化时它会清空旧键。
	g.sticky.SetOptions(s.vg.Sticky)
	if s.netLayer != nil {
		log.Printf("[guard] 配置热切换完成，L0 网络层: %v", s.netLayer.Stats())
	} else {
		log.Printf("[guard] 配置热切换完成")
	}
	return nil
}

// current 返回当前快照；处理中的请求据此使用一致的一组配置。
func (g *Guard) current() snapshot {
	g.mu.RLock()
	defer g.mu.RUnlock()
	return g.snap
}

// CurrentVG 返回当前生效的访客防护配置副本，供管理端合并下发使用。
// 必须深拷贝：调用方会就地修改 routes 等字段，不能影响正在服务的快照。
func (g *Guard) CurrentVG() config.VGConfig {
	return g.current().vg.Clone()
}

// StickyStats 返回粘性缓存的运行状态（是否启用、当前条目、命中/未命中），
// 供管理端 /admin/config/status 巡检确认下发后粘性确实在工作。
func (g *Guard) StickyStats() (enabled bool, entries int, hits, misses uint64) {
	enabled = g.current().vg.Sticky.IsEnabled()
	entries, hits, misses = g.sticky.Stats()
	return
}

// TikTokStats 返回进程启动以来的请求计数，不包含用户标识或点击参数。
func (g *Guard) TikTokStats() map[string]uint64 {
	return map[string]uint64{"channel": g.tiktokChannel.Load(), "valid_ttclid": g.tiktokValid.Load(), "would_block": g.tiktokWouldBlock.Load(), "enforced": g.tiktokEnforced.Load()}
}

// powFor 返回某路由(routeKey)生效的 PoW 挑战开关与难度。
// 路由显式配置了 pow 时使用其覆盖值；未配置时按路由保持既有行为：
//   - user 路由(A站) 沿用全局 jsChallengeEnabled / powDifficulty（现状：suspect 挑战）；
//   - bot 路由(B站) 默认不挑战（爬虫/审核爬虫直达安全站），仅当显式开启 pow.enabled
//     才启用轻挑战，实现「A站严格、B站放宽」的拆分。
func (s snapshot) powFor(routeKey string) (enabled bool, difficulty int) {
	enabled = s.vg.JsChallengeEnabled
	difficulty = s.vg.PowDifficulty
	r, ok := s.vg.Routes()[routeKey]
	if !ok || r.Pow == nil {
		if routeKey == "bot" {
			return false, difficulty
		}
		return enabled, difficulty
	}
	if r.Pow.Enabled != nil {
		enabled = *r.Pow.Enabled
	}
	if r.Pow.Difficulty != nil {
		difficulty = *r.Pow.Difficulty
	}
	return enabled, difficulty
}

// noChallengePath 判断请求路径是否命中豁免前缀（如 WordPress 管理页
// /wp-login.php、/wp-admin/）。命中则跳过 PoW 挑战，直接放行到对应路由目标，
// 保证每站各自的后台管理页独立可达（不影响评分与限流）。
func (s snapshot) noChallengePath(path string) bool {
	for _, p := range s.vg.NoChallengePaths {
		if p == "" {
			continue
		}
		base := strings.TrimRight(p, "/")
		if path == p || path == base || strings.HasPrefix(path, base+"/") {
			return true
		}
	}
	return false
}

// paymentReturn 识别 A↔B 支付桥回跳/收银台入口（路径常为 /，靠 query）。
// 从飞来汇/PayPal 回来时 Referer 是支付域，易被判 referrer_mismatch→挑战/限流，
// 顾客已付款却打不开订单页。此类请求跳过限流与挑战，并送 A（user）。
//
// 必须带可校验形态的 token/state：裸 ?ozpb_pay=1 等不得豁免，否则成斗篷旁路。
// 配置了 paymentReturnSecret（含轮换期上一版）时，还要求 ozpb_sig 匹配
// 与 WordPress payment-bridge 共用的 HMAC-SHA256 规范串：
//
//	pay|{token}
//	return|{order_id}|{state}
//	fly|{bridge_id}|{token}
//
// 未配置密钥时保持旧行为（仅形态校验），便于先升级 WordPress 再升级网关。
func (s snapshot) paymentReturn(r *http.Request) bool {
	q := r.URL.Query()
	if pay := q.Get("ozpb_pay"); pay != "" {
		return isHexToken64(pay) && s.paymentSigOK(q, "pay|"+pay)
	}
	if fly := q.Get("ozpb_fly"); fly != "" {
		token := q.Get("token")
		return isDecimalID(fly) && isHexToken64(token) &&
			s.paymentSigOK(q, "fly|"+decimalCanonical(fly)+"|"+token)
	}
	if ret := q.Get("ozpb_return"); ret != "" {
		state := q.Get("ozpb_state")
		return isDecimalID(ret) && isHexToken64(state) &&
			s.paymentSigOK(q, "return|"+decimalCanonical(ret)+"|"+state)
	}
	return false
}

// paymentSigOK 在未配置密钥时放行（兼容旧部署）；配置后要求 ozpb_sig 匹配
// 当前或上一版密钥，全部使用常量时间比较。
func (s snapshot) paymentSigOK(q url.Values, canonical string) bool {
	if len(s.paymentReturnSecrets) == 0 {
		return true
	}
	sig := strings.ToLower(strings.TrimSpace(q.Get("ozpb_sig")))
	if len(sig) != 64 {
		return false
	}
	for _, secret := range s.paymentReturnSecrets {
		mac := hmac.New(sha256.New, []byte(secret))
		_, _ = mac.Write([]byte(canonical))
		expected := hex.EncodeToString(mac.Sum(nil))
		if hmac.Equal([]byte(expected), []byte(sig)) {
			return true
		}
	}
	return false
}

// decimalCanonical 把合法十进制 ID 归一为无前导零形式，与 PHP 侧 (int) 一致。
func decimalCanonical(s string) string {
	n, err := strconv.ParseInt(s, 10, 64)
	if err != nil {
		return s
	}
	return strconv.FormatInt(n, 10)
}

func isHexToken64(s string) bool {
	if len(s) != 64 {
		return false
	}
	for i := 0; i < len(s); i++ {
		c := s[i]
		if (c < '0' || c > '9') && (c < 'a' || c > 'f') && (c < 'A' || c > 'F') {
			return false
		}
	}
	return true
}

func isDecimalID(s string) bool {
	if s == "" || len(s) > 18 {
		return false
	}
	for i := 0; i < len(s); i++ {
		if s[i] < '0' || s[i] > '9' {
			return false
		}
	}
	return true
}

// IsEntryHost 判断 Host 是否为公网斗篷入口（referrer.siteDomains）。
// 用于隐藏 /admin、/health，避免经 Tunnel 入口域名暴露管理面。
func (g *Guard) IsEntryHost(host string) bool {
	host = strings.ToLower(strings.TrimSpace(host))
	if h, _, err := net.SplitHostPort(host); err == nil {
		host = strings.ToLower(h)
	}
	if host == "" {
		return false
	}
	for _, d := range g.current().vg.Behavior.Referrer.SiteDomains {
		if strings.EqualFold(host, strings.TrimSpace(d)) {
			return true
		}
	}
	return false
}

// buildNetwork 把 config 的 L0 段映射为 network.Config 并加载，
// 再叠加热下发的站点单 IP 黑名单。
func buildNetwork(vg config.VGConfig) (*network.Layer, error) {
	c := vg.Network
	var (
		l   *network.Layer
		err error
	)
	if c.Enabled {
		nc := network.Config{
			Enabled: true,
			DataDir: c.DataDir,
			Lists:   map[string]network.ListConfig{},
			Geo: network.GeoConfig{
				Action:         c.Geo.Action,
				Enabled:        c.Geo.Enabled,
				File:           c.Geo.File,
				AllowCountries: c.Geo.AllowCountries,
				DenyCountries:  c.Geo.DenyCountries,
			},
		}
		for name, lc := range c.Lists {
			nc.Lists[name] = network.ListConfig{Enabled: lc.Enabled, File: lc.File, Action: lc.Action}
		}
		l, err = network.New(nc)
		if err != nil {
			return nil, err
		}
	}
	if len(vg.IPBlacklist) == 0 {
		return l, nil
	}
	if l == nil {
		l = network.NewExactOnly()
	}
	if err := l.SetExactBlockIPs(vg.IPBlacklist); err != nil {
		return nil, err
	}
	return l, nil
}

// CtxJA3 / CtxJA4 是 request context 里存 TLS ClientHello 指纹的 key。
// tls 模式下由 main.go 的 fpListener + ConnContext 注入。
type ctxKey string

const CtxJA3 ctxKey = "ja3"
const CtxJA4 ctxKey = "ja4"

// spoofableFingerprintHeaders 是 L2 指纹的三个输入头。它们只能由可信来源
// （tls 模式下的 ConnContext，或配置了共享密钥的边缘）写入；客户端自带的
// 同名头必须丢弃，否则爬虫可以直接伪造 JA3/JA4 骗过 L2 评分。
var spoofableFingerprintHeaders = []string{
	"X-Ja3-Hash",
	"X-Ja4",
	"X-Ja4-Hash",
	"X-H2-Fingerprint",
}

// edgeFingerprintTokenHeader 是边缘注入指纹时附带的共享密钥头。
const edgeFingerprintTokenHeader = "X-Rrs-Edge-Token"

// trustedEdgeFingerprints 只在共享密钥匹配时返回边缘注入的指纹头。
// 未配置密钥或密钥不匹配时返回 nil，保持默认的「全部剥离」行为。
func (s snapshot) trustedEdgeFingerprints(h http.Header) http.Header {
	if s.edgeFPSecret == "" {
		return nil
	}
	if subtle.ConstantTimeCompare([]byte(h.Get(edgeFingerprintTokenHeader)), []byte(s.edgeFPSecret)) != 1 {
		return nil
	}
	trusted := http.Header{}
	for _, k := range spoofableFingerprintHeaders {
		if values := h.Values(k); len(values) > 0 {
			trusted[k] = append([]string(nil), values...)
		}
	}
	return trusted
}

// stripSpoofableFingerprintHeaders 在采集特征之前清掉客户端可伪造的指纹头。
// 注意：必须在 policy.Collect 之前调用，否则粘性缓存键也会带上伪造值。
func stripSpoofableFingerprintHeaders(h http.Header) {
	if h == nil {
		return
	}
	for _, k := range spoofableFingerprintHeaders {
		h.Del(k)
	}
}

// Middleware 主入口。
func (g *Guard) Middleware(w http.ResponseWriter, r *http.Request) {
	// panic 不得 fail-open 到 A 站；令牌签发错误应显式返回 500，不进入此回退。
	defer func() {
		if rec := recover(); rec != nil {
			log.Printf("[guard] panic recovered: %v → cloak", rec)
			s := g.current()
			g.dispatchSafe(s, w, r, "bot", "cloak", nil)
		}
	}()

	// 先校验边缘共享密钥并暂存指纹头，再统一剥离；只有受信边缘能让 L2 生效。
	// 密钥头本身也不能透传给上游。
	s := g.current()
	trustedFingerprints := s.trustedEdgeFingerprints(r.Header)
	consumeTLSObservation(r.Header, trustedFingerprints != nil)
	stripSpoofableFingerprintHeaders(r.Header)
	r.Header.Del(edgeFingerprintTokenHeader)
	for k, values := range trustedFingerprints {
		r.Header[k] = values
	}

	if g.testPanic {
		panic("guard testPanic")
	}

	feat := s.policy.Collect(r)
	// 边缘声明客户端走明文 HTTP 时强制跳到 HTTPS（配合 HSTS）。
	if clientCameOverHTTP(r, feat) {
		redirectToHTTPS(w, r)
		return
	}
	w = wrapSecureResponse(w, feat.Proto == "https")

	// 支付回跳 / 显式 noChallengePaths / SSO 路径可跳过 PoW。
	// 旧 wp-login/wp-admin 与 oz 冷门路径走下方门控，不再靠 noChallenge soft-bot→A。
	payRet := s.paymentReturn(r)
	ssoPath := isSSOPath(s.vg, feat.Path)
	legacyAdmin := isLegacyAdminPath(s.vg, feat.Path)
	gatedAdmin := isGatedAdminPath(s.vg, feat.Path)
	noCh := s.noChallengePath(feat.Path) || payRet || ssoPath

	// Geo 硬规则覆盖所有网关路径及豁免，包括 PoW 回调。
	var netRes network.Result
	if s.netLayer != nil {
		netRes = s.netLayer.Classify(feat.IP)
	}
	if netRes.GeoDenied && netRes.HardBlock && s.vg.Network.Geo.Action == "block" {
		v := &Visitor{Group: "bot", Reasons: []string{"l0_geo_denied", "l0_hard_block"}, Feat: feat, Net: netRes, Sticky: "skip"}
		g.dispatchSafe(s, w, r, "bot", "cloak", v)
		return
	}

	// PoW 回调（冷门路径，避免 /ses/ok 等网关指纹）
	if feat.Path == VerifyPath {
		g.handleVerify(s, w, r, feat.Proto == "https")
		return
	}

	// tls 模式下从 context 取出 ClientHello 算好的指纹，注入请求头
	if ja3, ok := r.Context().Value(CtxJA3).(string); ok && ja3 != "" {
		r.Header.Set("X-Ja3-Hash", ja3)
	}
	if ja4, ok := r.Context().Value(CtxJA4).(string); ok && ja4 != "" {
		r.Header.Set("X-Ja4", ja4)
	}

	now := time.Now()
	token := feat.Cookies[s.vg.CookieName]
	verified := pow.VerifyToken(s.vg.Secret, pow.PurposeVerified, token, now) != ""
	// 挑战失败后下发的 failed 标记：URL 不变，在当前地址内联返回安全页(bot)内容。
	failed := !verified && pow.VerifyToken(s.vg.Secret, pow.PurposeFailed, token, now) != ""
	// A recent, authentic expired token only grants re-verification, never access.
	expired := !verified && !failed && pow.VerifyToken(s.vg.Secret, pow.PurposeVerified, token, now.Add(-24*time.Hour)) != ""
	beh := s.tracker.Evaluate(feat)
	verdict := scorer.Classify(feat, &s.vg, verified, beh, netRes)

	// TikTok 同入口渠道：识别只增加诊断原因；enforce 时才把「页面导航 +
	// 无有效 ttclid + 无过门凭证」硬分流到 B。verified / 过期待重验 /
	// 支付与显式豁免路径优先于门控，避免把真人挡在 A 外。
	tt := tiktok.Detect(feat, s.vg.TikTok)
	hasPass := tt.Channel && pow.VerifyToken(s.vg.Secret, pow.PurposeTikTokPass,
		feat.Cookies[s.vg.TikTok.PassCookieNameOrDefault()], now) != ""
	gateHit := tt.Channel && !tt.TTCLIDValid && !hasPass && feat.IsPageNavigation() &&
		!verified && !expired && !failed && !noCh && !legacyAdmin && !gatedAdmin &&
		!netRes.HardBlock
	gateHard := gateHit && s.vg.TikTok.EnforceEnabled()
	if tt.Channel {
		g.tiktokChannel.Add(1)
	}
	if tt.TTCLIDValid {
		g.tiktokValid.Add(1)
	}
	if gateHit {
		if gateHard {
			g.tiktokEnforced.Add(1)
		} else {
			g.tiktokWouldBlock.Add(1)
		}
	}
	if gateHard {
		// 硬门控必须直达 B：不能靠 bot 路由 PoW，也不能被 sticky 改写。
		verdict.Group = "bot"
	}

	// 粘性版本：同一 IP+指纹在 TTL 内固定返回同一结论，避免没有通行 Cookie
	// 的访客（爬虫/审核机器人）每次刷新都在 A站/B站之间切换。
	// 限流、L0 硬拦截、挑战失败、过期凭据、支付/SSO 豁免、以及 legacy/gated
	// 后台门控路径不参与粘性（避免同 IP 先被软 bot 锁死后，真人打 /oz-login 仍进 B）。
	stickyState, stickyAge := "disabled", 0
	if gateHard && s.vg.Sticky.IsEnabled() {
		cachedVerdict := verdict
		cachedVerdict.Reasons = append(append([]string(nil), verdict.Reasons...), "tiktok_gate_no_ttclid")
		g.sticky.Put(sticky.Key(s.vg.Sticky.KeyBy, feat), stickyDecision(cachedVerdict, now))
	}
	skipSticky := noCh || legacyAdmin || gatedAdmin || gateHard
	if !verified && !failed && !expired && !netRes.HardBlock && !skipSticky && s.vg.Sticky.IsEnabled() {
		key := sticky.Key(s.vg.Sticky.KeyBy, feat)
		if cached, ok := g.sticky.Get(key, now); ok {
			// 门控产生的缓存不能在关闭规则或有效访问时继续锁定旧版本。
			gateCached := false
			for _, reason := range cached.Reasons {
				if reason == "tiktok_gate_no_ttclid" {
					gateCached = true
					break
				}
			}
			if gateCached && (!s.vg.TikTok.IsEnabled() || !s.vg.TikTok.EnforceEnabled() || tt.TTCLIDValid || hasPass) {
				g.sticky.Delete(key)
				if feat.IsPageNavigation() {
					g.sticky.Put(key, stickyDecision(verdict, now))
					stickyState = "miss"
				} else {
					stickyState = "skip"
				}
			} else {
				stickyAge = int(now.Sub(cached.At).Seconds())
				switch {
				case cached.Group == verdict.Group:
					stickyState = "hit"
					verdict = scorer.Verdict{Score: cached.Score, Group: cached.Group,
						Reasons: append(cached.Reasons, "sticky_hit")}
				case groupRank(verdict.Group) < groupRank(cached.Group) && hasHardEvidence(verdict.Reasons):
					// 本次出现硬性自动化证据（无头 UA / 自动化指纹 / 名单），立即收紧并改写缓存，
					// 不让旧的非爬虫结论把爬虫继续留在 A站。
					stickyState = "escalate"
					verdict.Reasons = append(verdict.Reasons, "sticky_escalate")
					g.sticky.Put(key, stickyDecision(verdict, now))
				default:
					// 同组抖动或更宽松的新结论都不采纳：TTL 内锁定第一次的版本。
					stickyState = "hit"
					verdict = scorer.Verdict{Score: cached.Score, Group: cached.Group,
						Reasons: append(cached.Reasons, "sticky_hit")}
				}
			}
		} else if feat.IsPageNavigation() {
			// 只由页面导航写入版本：静态资源/接口请求可能先于页面到达
			// （例如外链图片），不应由它决定访客看到的整站版本。
			stickyState = "miss"
			g.sticky.Put(key, stickyDecision(verdict, now))
		} else {
			stickyState = "skip"
		}
	} else if s.vg.Sticky.IsEnabled() {
		stickyState = "skip"
	}

	// 渠道原因放在 sticky 之后追加，保证命中缓存与门控路径都可观测。
	if tt.Channel {
		verdict.Reasons = append(verdict.Reasons, "tiktok_channel")
		if tt.TTCLIDPresent && tt.TTCLIDValid {
			verdict.Reasons = append(verdict.Reasons, "tiktok_ttclid")
		}
	}
	if gateHit {
		if gateHard {
			verdict.Reasons = append(verdict.Reasons, "tiktok_gate_no_ttclid")
		} else {
			verdict.Reasons = append(verdict.Reasons, "tiktok_gate_would_block")
		}
	}

	v := &Visitor{Score: verdict.Score, Group: verdict.Group, Reasons: verdict.Reasons,
		Feat: feat, Net: netRes, Sticky: stickyState, StickyAge: stickyAge}
	// 只有真正会进 A 的请求才签发过门凭证（含 verified 与显式豁免路径）；
	// 门控命中的请求绝不能拿到凭证，否则一次硬分流就自我放行。
	if s.vg.TikTok.EnforceEnabled() && tt.Channel && !gateHard && !netRes.HardBlock && (verdict.Group == "user" || noCh) {
		if token, err := pow.SignToken(s.vg.Secret, pow.PurposeTikTokPass, "tiktok",
			s.vg.TikTok.PassTTLSecOrDefault(), now); err == nil {
			v.passToken = token
		} else {
			log.Printf("[guard] issue tiktok pass token: %v", err)
		}
	}

	// 管理端一页会打出大量 /oz-admin、/wp-includes、admin-ajax；60/min/IP 极易误伤。
	// 已过 PoW、后台路径、或已带 WP 登录 cookie 的请求跳过限流（假 cookie 仅绕过限流，不能进 A）。
	skipRateLimit := payRet || verified || gatedAdmin || legacyAdmin || ssoPath || hasWPLoggedInCookie(feat.Cookies)
	if beh.RateLimited && !skipRateLimit {
		if s.vg.ExposeVisitorHeadersEnabled() {
			w.Header().Set("X-Visitor-Group", "rate_limited")
			w.Header().Set("X-Visitor-Reasons", "l3_rate_limited")
		}
		w.Header().Set("Retry-After", fmt.Sprintf("%d", s.vg.Behavior.RateLimit.WindowSec))
		w.Header().Set("Cache-Control", "no-store")
		w.Header().Set("Content-Type", "text/plain; charset=utf-8")
		w.WriteHeader(http.StatusTooManyRequests)
		_, _ = w.Write([]byte("访问过于频繁，请稍后刷新重试。"))
		return
	}
	// 挑战失败：不跳转、URL 不变，在当前地址内联返回安全页(bot)内容。
	if failed {
		v.Reasons = append(v.Reasons, "challenge_failed")
		g.dispatchSafe(s, w, r, "bot", "cloak", v)
		return
	}
	// 已命中 L0 硬拦截时，过期凭据不能改为挑战或 401；限流仍保持优先。
	// SSO/支付等豁免路径即使凭据过期也不强制挑战。
	if expired && !netRes.HardBlock && !noCh {
		if feat.IsPageNavigation() && s.vg.JsChallengeEnabled {
			v.Reasons = append(v.Reasons, "verification_expired")
			g.sendChallenge(s, w, r, v, s.vg.PowDifficulty)
		} else {
			writeJSONError(w, http.StatusUnauthorized, "verification_expired")
		}
		return
	}

	// 后台路径门控（见 docs/superpowers/specs/2026-11-19-rrs-gated-admin-paths-design.md）。
	if ssoPath && !netRes.HardBlock {
		v.Reasons = append(v.Reasons, "sso_path")
		g.dispatchSafe(s, w, r, "user", "ad", v)
		return
	}
	if legacyAdmin {
		if !netRes.HardBlock && verified {
			if dest, ok := mapLegacyToGated(feat.Path); ok {
				if r.URL.RawQuery != "" {
					dest = dest + "?" + r.URL.RawQuery
				}
				v.Reasons = append(v.Reasons, "legacy_admin_redirect")
				http.Redirect(w, r, dest, http.StatusFound)
				return
			}
		}
		v.Reasons = append(v.Reasons, "legacy_admin_cloak")
		g.dispatchSafe(s, w, r, "bot", "cloak", v)
		return
	}
	if gatedAdmin {
		if netRes.HardBlock {
			g.dispatchSafe(s, w, r, "bot", "cloak", v)
			return
		}
		if verified {
			v.Reasons = append(v.Reasons, "gated_admin_verified")
			g.dispatchSafe(s, w, r, "user", "ad", v)
			return
		}
		// 与首页一致：非 HardBlock 的页面导航先挑战（多数「浏览器」score 仍属 bot 组，
		// 靠 bot_route_challenge / user challenge 拿 vguard）；硬拦截与非页面请求才直 B。
		if en, diff := s.powFor("user"); en && feat.IsPageNavigation() {
			v.Reasons = append(v.Reasons, "gated_admin_challenge")
			g.sendChallenge(s, w, r, v, diff)
			return
		}
		v.Reasons = append(v.Reasons, "gated_admin_cloak")
		g.dispatchSafe(s, w, r, "bot", "cloak", v)
		return
	}

	// 支付回跳 / 显式 noChallengePaths：优先于 TikTok 门控，直接进 A。
	// 这些是运营方声明的豁免路径，不能因渠道门控把已付款顾客送回 B。
	if noCh && !netRes.HardBlock {
		v.Reasons = append(v.Reasons, "no_challenge_user")
		g.dispatchSafe(s, w, r, "user", "ad", v)
		return
	}

	switch verdict.Group {
	case "user":
		g.dispatchSafe(s, w, r, "user", "ad", v)
	case "bot":
		// 硬拦截 / TikTok 硬门控 bot 直达安全站；软 bot 可走 B 站轻挑战。
		if en, diff := s.powFor("bot"); en && !verified && !netRes.HardBlock && !gateHard && feat.IsPageNavigation() {
			v.Reasons = append(v.Reasons, "bot_route_challenge")
			g.sendChallenge(s, w, r, v, diff)
			return
		}
		g.dispatchSafe(s, w, r, "bot", "cloak", v)
	case "suspect":
		if en, diff := s.powFor("user"); en && feat.IsPageNavigation() && !noCh {
			g.sendChallenge(s, w, r, v, diff)
			return
		}
		g.dispatchSafe(s, w, r, "bot", "cloak", v)
	default:
		g.dispatchSafe(s, w, r, "bot", "cloak", v)
	}
}

// groupRank 把分组映射成严格程度：user(2) > suspect(1) > bot(0)。
// 粘性缓存只允许「出现硬性证据时向更严格方向」立即改写。
func groupRank(group string) int {
	switch group {
	case "user":
		return 2
	case "suspect":
		return 1
	default:
		return 0
	}
}

// hasHardEvidence 判断评分原因里是否含确定性的自动化/名单信号。
// 这类证据优先于粘性结论，避免把新出现的爬虫锁在 A站。
func hasHardEvidence(reasons []string) bool {
	for _, r := range reasons {
		switch r {
		case "ua_headless", "ua_bot", "l2_automated",
			"l0_hard_block", "l0_blacklist", "l0_tor":
			return true
		}
	}
	return false
}

// stickyDecision 把当前结论转成缓存条目。
func stickyDecision(v scorer.Verdict, at time.Time) sticky.Decision {
	return sticky.Decision{Group: v.Group, Score: v.Score,
		Reasons: append([]string(nil), v.Reasons...), At: at}
}

// setVisitorHeaders 统一写访客判定响应头（本地页、挑战页、代理响应共用）。
// expose=false（生产默认）时不写入，避免对外泄漏分流判据。
func setVisitorHeaders(h http.Header, v *Visitor, groupLabel string, expose bool) {
	if !expose {
		return
	}
	h.Set("X-Visitor-Group", groupLabel)
	if v == nil {
		return
	}
	h.Set("X-Visitor-Score", fmt.Sprintf("%d", v.Score))
	h.Set("X-Visitor-Reasons", strings.Join(v.Reasons, ","))
	if v.Sticky != "" {
		h.Set("X-Visitor-Sticky", v.Sticky)
	}
	if v.StickyAge > 0 {
		h.Set("X-Visitor-Sticky-Age", fmt.Sprintf("%d", v.StickyAge))
	}
}

// dispatchSafe 包装 dispatch：上游错误时回退本地页，绝不出 5xx。
func (g *Guard) dispatchSafe(s snapshot, w http.ResponseWriter, r *http.Request, routeKey, fallback string, v *Visitor) {
	// 进 A 的渠道访客在响应上顺手写入「已过门」凭证，供后续无 ttclid 的
	// 站内导航复用。转发响应时 ReverseProxy 只追加头，不会覆盖这里。
	if routeKey == "user" && v != nil && v.passToken != "" {
		https := v.Feat != nil && v.Feat.Proto == "https"
		w.Header().Add("Set-Cookie", visitorCookie(s.vg.TikTok.PassCookieNameOrDefault(), v.passToken,
			s.vg.TikTok.PassTTLSecOrDefault()+86400, https))
	}
	defer func() {
		if rec := recover(); rec != nil {
			log.Printf("[guard] dispatch panic: %v → 本地回退 %s", rec, fallback)
			g.sendLocal(s, w, r, fallback, v)
		}
	}()
	route, ok := s.vg.Routes()[routeKey]
	if !ok || route.Target == "" {
		g.sendLocal(s, w, r, fallback, v)
		return
	}
	if route.Mode == "redirect" {
		http.Redirect(w, r, route.Target, http.StatusFound)
		return
	}
	if err := g.proxyTo(s, w, r, route.Target, v, fallback); err != nil {
		log.Printf("[guard] proxy error: %v → 本地回退 %s", err, fallback)
		g.sendLocal(s, w, r, fallback, v)
	}
}

// proxyTo 反向代理：拼 basePath + origPath + origQuery，透传方法/体/头。
func (g *Guard) proxyTo(s snapshot, w http.ResponseWriter, r *http.Request, target string, v *Visitor, groupLabel string) error {
	u, err := url.Parse(target)
	if err != nil {
		return err
	}
	var feat *collector.Features
	if v != nil && v.Feat != nil {
		feat = v.Feat
	} else {
		feat = s.policy.Collect(r)
	}
	transport := g.UpstreamTransport
	if transport == nil {
		transport = publicTransport
	}
	rp := &httputil.ReverseProxy{Transport: transport}
	rp.ErrorHandler = func(rw http.ResponseWriter, req *http.Request, err error) {
		// 让上层 dispatchSafe 走回退
		panic(errProxyUpstream{err: err})
	}

	inPath := r.URL.Path
	rp.Rewrite = func(req *httputil.ProxyRequest) {
		req.SetURL(u)
		// 保留原有 query 覆盖语义；SetURL 负责正确拼接编码后的路径。
		req.Out.URL.RawQuery = req.In.URL.RawQuery
		// A 路由：入口 /oz-* 回源映射为 /wp-*，浏览器地址栏不变。
		if groupLabel == "ad" {
			if mapped, ok := mapGatedToUpstream(req.In.URL.Path); ok {
				req.Out.URL.Path = mapped
				req.Out.URL.RawPath = ""
			}
		}
		// 入站若经 Cloudflare，ReverseProxy 会把 CF-Connecting-IP 等原样带到上游；
		// 上游若也是橙云域名，CF 会当成非法回源并返回「DNS points to prohibited IP」。
		stripCloudflareClientHeaders(req.Out.Header)
		if feat.IP != "" {
			req.Out.Header.Set("X-Forwarded-For", feat.IP)
		}
		req.Out.Header.Set("X-Forwarded-Host", req.In.Host)
		req.Out.Header.Set("X-Forwarded-Proto", feat.Proto)
		if s.vg.HTMLRewrite.Enabled {
			limitUpstreamAcceptEncoding(req.Out.Header)
		}
	}
	// HTML 绝对 URL 重写（SaaS html_rewrite 下发开启）：把目标源站与站点
	// 自有域名替换为网关入口 origin，资产走同源、不暴露真实源站。
	// 协议必须用 collector 已按 trustedProxies 校验过的 feat.Proto，
	// 不能直接采信客户端可伪造的 X-Forwarded-Proto。
	origin := feat.Proto + "://" + r.Host
	rewriteHosts := append([]string{u.Host}, s.vg.Behavior.Referrer.SiteDomains...)
	rp.ModifyResponse = func(resp *http.Response) error {
		stripUpstreamFingerprintHeaders(resp.Header)
		expose := s.vg.ExposeVisitorHeadersEnabled()
		if v != nil {
			setVisitorHeaders(resp.Header, v, groupLabel, expose)
			// html_rewrite 开启时不回传真实上游域名；未开启时也仅在调试头开启时回传。
			if expose && !s.vg.HTMLRewrite.Enabled {
				resp.Header.Set("X-Proxied-Target", u.Scheme+"://"+u.Host)
			}
		}
		if s.vg.HTMLRewrite.Enabled {
			if err := rewriteHTMLResponse(resp, rewriteHosts, origin, htmlRewriteMaxBytes); err != nil {
				log.Printf("[guard] html rewrite error: %v（继续透传）", err)
			}
		}
		if groupLabel == "ad" {
			rewriteAdminPathsInResponse(resp, r.Host)
			if isSSOEstablishPath(inPath) {
				mintVguardAfterSSOEstablish(resp, s, feat.Proto == "https")
			}
		}
		return nil
	}
	rp.ServeHTTP(w, r)
	return nil
}

type errProxyUpstream struct{ err error }

func (e errProxyUpstream) Error() string { return e.err.Error() }

// sendLocal 返回本地静态页（ad.html / cloak.html）。
func (g *Guard) sendLocal(s snapshot, w http.ResponseWriter, r *http.Request, name string, v *Visitor) {
	tpl := g.cloakHTML
	if name == "ad" {
		tpl = g.adHTML
	}
	html := tpl
	path := "/"
	ua := ""
	score := 0
	if v != nil {
		path = v.Feat.Path
		ua = v.Feat.UA
		score = v.Score
	}
	html = strings.ReplaceAll(html, "__PATH__", escapeHTML(path))
	html = strings.ReplaceAll(html, "__UA__", escapeHTML(ua))
	html = strings.ReplaceAll(html, "__SCORE__", fmt.Sprintf("%d", score))

	h := w.Header()
	h.Set("Content-Type", "text/html; charset=utf-8")
	setVisitorHeaders(h, v, name, s.vg.ExposeVisitorHeadersEnabled())
	h.Set("Cache-Control", "no-store")
	w.WriteHeader(http.StatusOK)
	_, _ = w.Write([]byte(html))
}

// sendChallenge 返回 PoW 挑战页，难度按调用方传入的路由级配置，并写入挑战令牌 payload。
func (g *Guard) sendChallenge(s snapshot, w http.ResponseWriter, r *http.Request, v *Visitor, difficulty int) {
	payload, err := pow.FormatChallengePayload(difficulty)
	if err != nil {
		log.Printf("[guard] challenge payload: %v", err)
		writeJSONError(w, http.StatusInternalServerError, "token_issue_failed")
		return
	}
	seed, err := pow.SignToken(s.vg.Secret, pow.PurposeChallenge, payload, s.vg.PowTTLSec, time.Now())
	if err != nil {
		log.Printf("[guard] issue challenge token: %v", err)
		writeJSONError(w, http.StatusInternalServerError, "token_issue_failed")
		return
	}
	language := pages.ChallengeLanguage(r.Header.Get("Accept-Language"))
	html := pages.LocalizeChallenge(g.chHTML, language)
	path := "/"
	if v != nil {
		path = v.Feat.Path
	}
	html = strings.ReplaceAll(html, "__SEED__", seed)
	html = strings.ReplaceAll(html, "__DIFFICULTY__", fmt.Sprintf("%d", difficulty))
	html = strings.ReplaceAll(html, "__PATH__", escapeHTML(path))

	h := w.Header()
	h.Set("Content-Type", "text/html; charset=utf-8")
	expose := s.vg.ExposeVisitorHeadersEnabled()
	setVisitorHeaders(h, v, "challenge", expose)
	if expose {
		h.Set("X-Challenge-Difficulty", fmt.Sprintf("%d", difficulty))
	}
	h.Set("Content-Language", language)
	h.Add("Vary", "Accept-Language")
	h.Set("Cache-Control", "no-store")
	w.WriteHeader(http.StatusOK)
	_, _ = w.Write([]byte(html))
}

type verifyBody struct {
	Seed  string `json:"seed"`
	Nonce string `json:"nonce"`
}

func (g *Guard) handleVerify(s snapshot, w http.ResponseWriter, r *http.Request, https bool) {
	w.Header().Set("Content-Type", "application/json; charset=utf-8")
	w.Header().Set("Cache-Control", "no-store")
	if r.Method != http.MethodPost {
		w.Header().Set("Allow", http.MethodPost)
		writeJSONError(w, http.StatusMethodNotAllowed, "method_not_allowed")
		return
	}

	var body verifyBody
	dec := json.NewDecoder(http.MaxBytesReader(w, r.Body, 64*1024))
	if err := dec.Decode(&body); err != nil {
		writeDecodeError(w, err)
		return
	}
	var extra any
	if err := dec.Decode(&extra); err != io.EOF {
		writeDecodeError(w, err)
		return
	}

	if body.Seed == "" || body.Nonce == "" {
		writeJSONError(w, http.StatusBadRequest, "missing_fields")
		return
	}
	payload := pow.VerifyToken(s.vg.Secret, pow.PurposeChallenge, body.Seed, time.Now())
	if payload == "" {
		writeJSONError(w, http.StatusBadRequest, "bad_seed")
		return
	}
	diff, ok := pow.ParseChallengeDifficulty(payload)
	if !ok {
		writeJSONError(w, http.StatusBadRequest, "bad_seed")
		return
	}
	if !pow.CheckPow(body.Seed, body.Nonce, diff) {
		// 标记本次挑战失败：下发签名 failed cookie，前端重新加载后，
		// 网关在「当前 URL 不变」的情况下内联返回安全页(bot)内容（不跳转）。
		failPayload := pow.SHA256Hex(body.Seed)[:16]
		failToken, err := pow.SignToken(s.vg.Secret, pow.PurposeFailed, failPayload, s.vg.TTLSec, time.Now())
		if err != nil {
			log.Printf("[guard] issue failed token: %v", err)
			writeJSONError(w, http.StatusInternalServerError, "token_issue_failed")
			return
		}
		w.Header().Set("Set-Cookie", visitorCookie(s.vg.CookieName, failToken, s.vg.TTLSec+86400, https))
		writeJSONError(w, http.StatusForbidden, "pow_failed")
		return
	}
	verifiedPayload := pow.SHA256Hex(body.Seed)[:16]
	verifiedTTL := s.vg.BrowserVerifiedTTLSec
	if verifiedTTL <= 0 {
		verifiedTTL = s.vg.TTLSec
	}
	token, err := pow.SignToken(s.vg.Secret, pow.PurposeVerified, verifiedPayload, verifiedTTL, time.Now())
	if err != nil {
		log.Printf("[guard] issue verified token: %v", err)
		writeJSONError(w, http.StatusInternalServerError, "token_issue_failed")
		return
	}
	w.Header().Set("Set-Cookie", visitorCookie(s.vg.CookieName, token, verifiedTTL+86400, https))
	w.WriteHeader(http.StatusOK)
	_, _ = w.Write([]byte(`{"ok":true}`))
}

// visitorCookie 构造 vguard cookie；HTTPS（含受信代理声明的 https）时加 Secure。
func visitorCookie(name, value string, maxAge int64, https bool) string {
	c := fmt.Sprintf("%s=%s; Path=/; HttpOnly; SameSite=Lax; Max-Age=%d", name, value, maxAge)
	if https {
		c += "; Secure"
	}
	return c
}

func writeDecodeError(w http.ResponseWriter, err error) {
	var tooLarge *http.MaxBytesError
	if errors.As(err, &tooLarge) {
		writeJSONError(w, http.StatusRequestEntityTooLarge, "body_too_large")
		return
	}
	writeJSONError(w, http.StatusBadRequest, "bad_json")
}

func writeJSONError(w http.ResponseWriter, status int, code string) {
	w.Header().Set("Content-Type", "application/json; charset=utf-8")
	w.Header().Set("Cache-Control", "no-store")
	w.WriteHeader(status)
	_ = json.NewEncoder(w).Encode(map[string]any{"ok": false, "error": code})
}

func escapeHTML(s string) string {
	s = strings.ReplaceAll(s, "&", "&amp;")
	s = strings.ReplaceAll(s, "<", "&lt;")
	s = strings.ReplaceAll(s, ">", "&gt;")
	s = strings.ReplaceAll(s, `"`, "&quot;")
	s = strings.ReplaceAll(s, "'", "&#39;")
	return s
}
