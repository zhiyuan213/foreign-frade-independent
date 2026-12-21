// Package network 实现 L0 网络层：IP 信誉 / CIDR 黑名单 / 机房 ASN / GeoIP 国家。
//
// 数据由 scripts/update-l0.js 生成到 data/l0/：
//
//	facebook.cidr   Meta/Facebook 审核爬虫（AS32934）
//	google.cidr     Google 爬虫（官方 common + special，含 AdsBot）
//	tiktok.cidr     TikTok/ByteDance（AS396986 + AS138699）
//	datacenter.cidr 云厂商/机房（AWS/GCP/Azure）
//	blacklist.cidr  恶意 CIDR（FireHOL + Spamhaus）
//	tor.cidr        Tor 出口
//	geo-country.csv.gz  DB-IP Country Lite（start,end,国家码）
//
// CIDR 在加载时合并为区间并排序，查询走二分（亚毫秒级）。
// 真实客户端 IP 由 collector.Policy 依据可信代理链解析（本包不再处理 XFF）。
package network

import (
	"bufio"
	"compress/gzip"
	"encoding/binary"
	"encoding/csv"
	"fmt"
	"io"
	"math/big"
	"net/netip"
	"os"
	"path/filepath"
	"sort"
	"strings"
)

// ListConfig 单个 CIDR 列表配置。Action 为 "block"（命中即 bot）或 "penalty"（仅扣分）。
type ListConfig struct {
	Enabled bool   `json:"enabled"`
	File    string `json:"file"`
	Action  string `json:"action"`
}

// GeoConfig GeoIP 国家配置。AllowCountries 非空时仅放行其中国家；DenyCountries 命中即拒。
type GeoConfig struct {
	Action         string   `json:"action"`
	Enabled        bool     `json:"enabled"`
	File           string   `json:"file"`
	AllowCountries []string `json:"allowCountries"`
	DenyCountries  []string `json:"denyCountries"`
}

// Config 对应 config.json 的 visitorGuard.network 段。
type Config struct {
	Enabled bool                  `json:"enabled"`
	DataDir string                `json:"dataDir"`
	Lists   map[string]ListConfig `json:"lists"`
	Geo     GeoConfig             `json:"geo"`
}

// Result 是一次网络层判定结果。
type Result struct {
	Tags      []string // 命中的列表名：facebook / google / blacklist / tor / datacenter
	Country   string   // ISO 国家码（未命中或未知为空）
	HardBlock bool     // 命中 action=block 的列表
	GeoDenied bool     // 命中 GeoIP deny，或不在 allow 名单
	Internal  bool     // 私网/回环/保留地址，不参与信誉判定
}

// u128 用两个 uint64 表示 128 位整数，便于区间二分（IPv4 映射在低 32 位）。
type u128 struct{ hi, lo uint64 }

func beU128(b [16]byte) u128 {
	return u128{
		hi: binary.BigEndian.Uint64(b[0:8]),
		lo: binary.BigEndian.Uint64(b[8:16]),
	}
}

func (x u128) cmp(y u128) int {
	if x.hi != y.hi {
		if x.hi < y.hi {
			return -1
		}
		return 1
	}
	if x.lo != y.lo {
		if x.lo < y.lo {
			return -1
		}
		return 1
	}
	return 0
}

func addrU128(a netip.Addr) u128 {
	return beU128(a.As16())
}

type ipRange struct {
	lo, hi u128
}

// rangeSet 是合并排序后的区间集合，contains 二分查找。
type rangeSet struct {
	ranges []ipRange
}

func (s *rangeSet) addPrefix(p netip.Prefix) {
	p = p.Masked()
	bits := p.Addr().BitLen()
	hostBits := bits - p.Bits()
	if hostBits < 0 {
		return
	}
	loBytes := p.Addr().As16()
	lo := new(big.Int).SetBytes(loBytes[:])
	size := new(big.Int).Lsh(big.NewInt(1), uint(hostBits)) // 2^hostBits
	hi := new(big.Int).Sub(new(big.Int).Add(lo, size), big.NewInt(1))
	var hiBytes [16]byte
	hi.FillBytes(hiBytes[:])
	s.ranges = append(s.ranges, ipRange{lo: beU128(loBytes), hi: beU128(hiBytes)})
}

func (s *rangeSet) finalize() {
	sort.Slice(s.ranges, func(i, j int) bool {
		return s.ranges[i].lo.cmp(s.ranges[j].lo) < 0
	})
	merged := s.ranges[:0]
	for _, r := range s.ranges {
		if n := len(merged); n > 0 {
			last := &merged[n-1]
			// 相邻或重叠（r.lo <= last.hi + 1）即合并
			if r.lo.cmp(last.hi) <= 0 || isPlusOne(last.hi, r.lo) {
				if r.hi.cmp(last.hi) > 0 {
					last.hi = r.hi
				}
				continue
			}
		}
		merged = append(merged, r)
	}
	s.ranges = merged
}

// isPlusOne 报告 a+1 == b。
func isPlusOne(a, b u128) bool {
	if a.lo == ^uint64(0) {
		return b.hi == a.hi+1 && b.lo == 0
	}
	return b.hi == a.hi && b.lo == a.lo+1
}

func (s *rangeSet) contains(a netip.Addr) bool {
	n := addrU128(a)
	arr := s.ranges
	lo, hi := 0, len(arr)-1
	for lo <= hi {
		mid := (lo + hi) >> 1
		if arr[mid].lo.cmp(n) <= 0 {
			lo = mid + 1
		} else {
			hi = mid - 1
		}
	}
	idx := hi
	return idx >= 0 && arr[idx].hi.cmp(n) >= 0
}

func (s *rangeSet) size() int { return len(s.ranges) }

func loadCIDRFile(path string) (*rangeSet, error) {
	f, err := os.Open(path)
	if err != nil {
		return nil, err
	}
	defer f.Close()

	rs := &rangeSet{}
	sc := bufio.NewScanner(f)
	sc.Buffer(make([]byte, 1<<20), 1<<20)
	lineNo := 0
	for sc.Scan() {
		lineNo++
		line := strings.TrimSpace(sc.Text())
		if line == "" || strings.HasPrefix(line, "#") || strings.HasPrefix(line, ";") {
			continue
		}
		token := strings.Fields(line)[0]
		p, err := netip.ParsePrefix(token)
		if err != nil {
			return nil, fmt.Errorf("%s:%d: invalid CIDR %q: %w", path, lineNo, token, err)
		}
		rs.addPrefix(p)
	}
	if err := sc.Err(); err != nil {
		return nil, err
	}
	if len(rs.ranges) == 0 {
		return nil, fmt.Errorf("%s: empty CIDR list", path)
	}
	rs.finalize()
	return rs, nil
}

// geoRow 是 GeoIP 一个国家区间。
type geoRow struct {
	v4     bool
	lo, hi u128
	cc     string
}

type geoTable struct {
	rows      []geoRow
	ipv4Count int
}

func loadGeo(path string) (*geoTable, error) {
	f, err := os.Open(path)
	if err != nil {
		return nil, err
	}
	defer f.Close()
	gz, err := gzip.NewReader(f)
	if err != nil {
		return nil, fmt.Errorf("geo gzip: %w", err)
	}
	defer gz.Close()

	rows := make([]geoRow, 0, 1<<16)
	r := csv.NewReader(gz)
	r.FieldsPerRecord = 3
	for lineNo := 1; ; lineNo++ {
		rec, err := r.Read()
		if err == io.EOF {
			break
		}
		if err != nil {
			return nil, fmt.Errorf("geo record %d: %w", lineNo, err)
		}
		start, e1 := netip.ParseAddr(strings.TrimSpace(rec[0]))
		end, e2 := netip.ParseAddr(strings.TrimSpace(rec[1]))
		if e1 != nil || e2 != nil {
			return nil, fmt.Errorf("geo record %d: invalid address", lineNo)
		}
		start, end = start.Unmap(), end.Unmap()
		if start.Zone() != "" || end.Zone() != "" || start.BitLen() != end.BitLen() || start.Compare(end) > 0 {
			return nil, fmt.Errorf("geo record %d: invalid range", lineNo)
		}
		cc := strings.ToUpper(strings.TrimSpace(rec[2]))
		if len(cc) != 2 || cc[0] < 'A' || cc[0] > 'Z' || cc[1] < 'A' || cc[1] > 'Z' {
			return nil, fmt.Errorf("geo record %d: invalid country", lineNo)
		}
		rows = append(rows, geoRow{v4: start.Is4(), lo: addrU128(start), hi: addrU128(end), cc: cc})
	}
	if len(rows) == 0 {
		return nil, fmt.Errorf("geo: empty database")
	}
	// IPv4 与 IPv6 分开排序，避免 IPv6 保留区间与 IPv4-mapped 数值空间重叠。
	sort.Slice(rows, func(i, j int) bool {
		if rows[i].v4 != rows[j].v4 {
			return rows[i].v4
		}
		return rows[i].lo.cmp(rows[j].lo) < 0
	})
	for i := 1; i < len(rows); i++ {
		if rows[i].v4 == rows[i-1].v4 && rows[i].lo.cmp(rows[i-1].hi) <= 0 {
			return nil, fmt.Errorf("geo: overlapping ranges")
		}
	}

	ipv4Count := sort.Search(len(rows), func(i int) bool { return !rows[i].v4 })
	return &geoTable{rows: rows, ipv4Count: ipv4Count}, nil
}

func (g *geoTable) country(a netip.Addr) string {
	a = a.Unmap()
	n := addrU128(a)
	lo, hi := 0, len(g.rows)-1
	if a.Is4() {
		hi = g.ipv4Count - 1
	} else {
		lo = g.ipv4Count
	}
	for lo <= hi {
		mid := (lo + hi) >> 1
		if g.rows[mid].lo.cmp(n) <= 0 {
			lo = mid + 1
		} else {
			hi = mid - 1
		}
	}
	if idx := hi; idx >= 0 && g.rows[idx].v4 == a.Is4() && g.rows[idx].hi.cmp(n) >= 0 {
		return g.rows[idx].cc
	}
	return ""
}

// Layer 是加载完毕的网络层，可被多个请求并发只读查询。
type Layer struct {
	cfg         Config
	lists       map[string]*rangeSet
	action      map[string]string
	geo         *geoTable
	allow, deny map[string]bool
	bogon       *rangeSet
	// exactBlock 站点自定义单 IP 黑名单（管理端下发）；key 为 Unmap 后的 Addr.String()。
	exactBlock map[netip.Addr]struct{}
}

// NewExactOnly 返回仅含 bogon 表、无磁盘列表的空 Layer，供站点 IP 黑名单在
// L0 网络层关闭时仍可 HardBlock。
func NewExactOnly() *Layer {
	return &Layer{
		lists:      map[string]*rangeSet{},
		action:     map[string]string{},
		allow:      map[string]bool{},
		deny:       map[string]bool{},
		bogon:      newBogon(),
		exactBlock: map[netip.Addr]struct{}{},
	}
}

// SetExactBlockIPs 用规范化后的单 IP 列表替换站点黑名单。拒绝 CIDR/非法地址；
// 成功时整体替换，失败时保留原名单。空/nil 表示清空。
func (l *Layer) SetExactBlockIPs(ips []string) error {
	if l == nil {
		return fmt.Errorf("network layer is nil")
	}
	next := map[netip.Addr]struct{}{}
	for _, raw := range ips {
		raw = strings.TrimSpace(raw)
		if raw == "" {
			continue
		}
		if strings.Contains(raw, "/") {
			return fmt.Errorf("site blacklist rejects CIDR %q (single IP only)", raw)
		}
		a, err := netip.ParseAddr(raw)
		if err != nil {
			return fmt.Errorf("site blacklist invalid IP %q", raw)
		}
		next[a.Unmap()] = struct{}{}
	}
	l.exactBlock = next
	return nil
}

// resolveDir 兼容从项目根运行（data/l0）与从 test/ 目录运行（../data/l0）。
func resolveDir(dir string) string {
	if filepath.IsAbs(dir) {
		return dir
	}
	for _, cand := range []string{dir, filepath.Join("..", dir)} {
		if st, err := os.Stat(cand); err == nil && st.IsDir() {
			return cand
		}
	}
	return dir
}

// New 加载所有启用的列表与 GeoIP。启用的 CIDR 列表文件缺失时返回错误（提示先跑 update-l0）。
func New(cfg Config) (*Layer, error) {
	if !cfg.Enabled {
		return nil, nil
	}
	dir := resolveDir(cfg.DataDir)
	l := &Layer{
		cfg:    cfg,
		lists:  map[string]*rangeSet{},
		action: map[string]string{},
		allow:  map[string]bool{},
		deny:   map[string]bool{},
		bogon:  newBogon(),
	}
	for name, lc := range cfg.Lists {
		if !lc.Enabled {
			continue
		}
		if lc.Action != "" && lc.Action != "block" && lc.Action != "penalty" {
			return nil, fmt.Errorf("network list %q: action must be block or penalty", name)
		}
		if strings.TrimSpace(lc.File) == "" {
			return nil, fmt.Errorf("network list %q: file is required", name)
		}
		rs, err := loadCIDRFile(filepath.Join(dir, lc.File))
		if err != nil {
			return nil, fmt.Errorf("network list %q (%s): %w；请先运行 node scripts/update-l0.js", name, lc.File, err)
		}
		l.lists[name] = rs
		action := lc.Action
		if action == "" {
			action = "block"
		}
		l.action[name] = action
	}

	if cfg.Geo.Action != "" && cfg.Geo.Action != "penalty" && cfg.Geo.Action != "block" {
		return nil, fmt.Errorf("network geo: action must be block or penalty")
	}
	if cfg.Geo.Enabled && cfg.Geo.Action == "block" && strings.TrimSpace(cfg.Geo.File) == "" {
		return nil, fmt.Errorf("network geo: file is required for block")
	}
	if cfg.Geo.Enabled && cfg.Geo.File != "" {
		if g, err := loadGeo(filepath.Join(dir, cfg.Geo.File)); err == nil {
			l.geo = g
		} else {
			// 硬拦截策略需要完整数据，避免静默失效。
			if cfg.Geo.Action == "block" {
				return nil, fmt.Errorf("network geo: %w", err)
			}
			fmt.Fprintf(os.Stderr, "[network] geo 加载失败，跳过 GeoIP: %v\n", err)
		}
	}
	for _, c := range cfg.Geo.AllowCountries {
		l.allow[strings.ToUpper(c)] = true
	}
	for _, c := range cfg.Geo.DenyCountries {
		l.deny[strings.ToUpper(c)] = true
	}
	return l, nil
}

func newBogon() *rangeSet {
	cidrs := []string{
		"0.0.0.0/8", "10.0.0.0/8", "100.64.0.0/10", "127.0.0.0/8",
		"169.254.0.0/16", "172.16.0.0/12", "192.0.0.0/24", "192.0.2.0/24",
		"192.88.99.0/24", "198.18.0.0/15", "198.51.100.0/24", "203.0.113.0/24",
		"192.168.0.0/16", "224.0.0.0/4", "240.0.0.0/4",
		"::/128", "::1/128", "fc00::/7", "fe80::/10", "ff00::/8",
	}
	rs := &rangeSet{}
	for _, c := range cidrs {
		p, err := netip.ParsePrefix(c)
		if err == nil {
			rs.addPrefix(p)
		}
	}
	rs.finalize()
	return rs
}

// Classify 对一个客户端 IP 字符串做网络层判定。
func (l *Layer) Classify(ip string) Result {
	res := Result{}
	if l == nil || ip == "" {
		return res
	}
	a, err := netip.ParseAddr(ip)
	if err != nil {
		return res
	}
	a = a.Unmap()

	// 站点黑名单优先于 bogon：允许封禁私网测试 IP。
	if _, ok := l.exactBlock[a]; ok {
		res.Tags = append(res.Tags, "site_blacklist")
		res.HardBlock = true
		return res
	}

	if l.bogon.contains(a) {
		res.Internal = true
		return res
	}

	for name, rs := range l.lists {
		if rs.contains(a) {
			res.Tags = append(res.Tags, name)
			if l.action[name] == "block" {
				res.HardBlock = true
			}
		}
	}
	sort.Strings(res.Tags)

	if l.geo != nil {
		cc := l.geo.country(a)
		if cc != "" && cc != "ZZ" {
			res.Country = cc
			if l.deny[cc] {
				res.GeoDenied = true
			} else if len(l.allow) > 0 && !l.allow[cc] {
				res.GeoDenied = true
			}
		}
		if res.GeoDenied && l.cfg.Geo.Action == "block" {
			res.HardBlock = true
		}
	}
	return res
}

// Stats 返回各列表合并后的区间条数（便于启动日志）。
func (l *Layer) Stats() map[string]int {
	if l == nil {
		return nil
	}
	out := map[string]int{}
	for name, rs := range l.lists {
		out[name] = rs.size()
	}
	if l.geo != nil {
		out["geo"] = len(l.geo.rows)
	}
	return out
}
