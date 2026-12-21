package collector

import (
	"fmt"
	"net"
	"net/http"
	"net/netip"
	"strings"
)

// Policy 是启动时构建的只读代理信任规则；空列表不信任任何转发头。
type Policy struct {
	trusted  []netip.Prefix
	ipHeader string
}

func NewPolicy(trustedCIDRs []string, clientIPHeader string) (*Policy, error) {
	if clientIPHeader == "" {
		clientIPHeader = "X-Forwarded-For"
	}
	clientIPHeader = http.CanonicalHeaderKey(clientIPHeader)
	if clientIPHeader != "X-Forwarded-For" && clientIPHeader != "Cf-Connecting-Ip" {
		return nil, fmt.Errorf("unsupported server.clientIPHeader: %q", clientIPHeader)
	}
	p := &Policy{ipHeader: clientIPHeader}
	for _, cidr := range trustedCIDRs {
		prefix, err := netip.ParsePrefix(cidr)
		if err != nil || prefix.Addr().Is4In6() {
			return nil, fmt.Errorf("invalid server.trustedProxies CIDR: %q", cidr)
		}
		p.trusted = append(p.trusted, prefix.Masked())
	}
	return p, nil
}

func parseIP(value string) (netip.Addr, bool) {
	ip, err := netip.ParseAddr(value)
	if err != nil || ip.Zone() != "" {
		return netip.Addr{}, false
	}
	return ip.Unmap(), true
}

func peerIP(remote string) netip.Addr {
	if host, _, err := net.SplitHostPort(remote); err == nil {
		remote = host
	}
	ip, _ := parseIP(remote)
	return ip
}

func (p *Policy) trusts(ip netip.Addr) bool {
	for _, prefix := range p.trusted {
		if prefix.Contains(ip) {
			return true
		}
	}
	return false
}

func (p *Policy) clientIP(peer netip.Addr, headers http.Header) netip.Addr {
	if !p.trusts(peer) {
		return peer
	}
	values := headers.Values(p.ipHeader)
	if p.ipHeader == "Cf-Connecting-Ip" {
		if len(values) != 1 {
			return peer
		}
		if ip, ok := parseIP(strings.TrimSpace(values[0])); ok {
			return ip
		}
		return peer
	}
	// 固定容量限制代理链长度，避免恶意分隔符引发无界切片分配。
	var chain [32]netip.Addr
	n := 0
	for _, value := range values {
		for {
			part, rest, more := strings.Cut(value, ",")
			if n == len(chain) {
				return peer
			}
			ip, ok := parseIP(strings.TrimSpace(part))
			if !ok {
				return peer
			}
			chain[n] = ip
			n++
			if !more {
				break
			}
			value = rest
		}
	}
	for i := n - 1; i >= 0; i-- {
		if !p.trusts(chain[i]) || i == 0 {
			return chain[i]
		}
	}
	return peer
}

func (p *Policy) protocol(r *http.Request, peer netip.Addr) string {
	if r.TLS != nil {
		return "https"
	}
	if p.trusts(peer) {
		values := r.Header.Values("X-Forwarded-Proto")
		if len(values) == 1 {
			proto := strings.TrimSpace(values[0])
			if proto == "https" || proto == "http" {
				return proto
			}
		}
	}
	return "http"
}
