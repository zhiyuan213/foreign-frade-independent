// RRS（Request Routing Service）— 广告斗篷反爬网关 Go 版。
package main

import (
	"context"
	"crypto/tls"
	"flag"
	"fmt"
	"log"
	"net"
	"net/http"
	"os"

	"rrs/internal/config"
	"rrs/internal/fingerprint"
	"rrs/internal/guard"
)

func main() {
	cfgPath := flag.String("config", "config.json", "path to config.json")
	runtimePath := flag.String("runtime", "runtime.json", "path to persisted runtime visitorGuard overlay")
	flag.Parse()

	cfg, err := config.Load(*cfgPath)
	if err != nil {
		log.Fatalf("load config: %v", err)
	}

	// 管理端下发并持久化的 visitorGuard 优先于 config.json 的对应段，
	// 保证重启后不回到启动时的旧配置。
	if vg, err := loadRuntime(*runtimePath); err != nil {
		log.Fatalf("load runtime config: %v", err)
	} else if vg != nil {
		cfg.VisitorGuard = *vg
		if err := cfg.Validate(); err != nil {
			log.Fatalf("validate merged runtime config: %v", err)
		}
		log.Printf("[RRS] 已加载运行时下发配置 %s", *runtimePath)
	}

	g, err := guard.New(cfg)
	if err != nil {
		log.Fatalf("initialize guard: %v", err)
	}

	serverCfg := cfg.Server
	mux := http.NewServeMux()
	mux.HandleFunc("/health", hideOnEntryHost(g, func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json; charset=utf-8")
		_, _ = w.Write([]byte(`{"ok":true,"service":"request-routing-service","group":"health"}`))
	}))
	// 管理端配置下发接口：带 Bearer 认证，仅合并站点控制的参数，不触碰部署级密钥。
	// 经公网入口 Host（siteDomains）访问时直接 404，避免 Tunnel 入口暴露管理面；
	// SaaS 下发请用非入口 Host（本机/独立管理域名）。
	if os.Getenv("GATEWAY_ADMIN_TOKEN") != "" {
		mux.HandleFunc("/admin/config", hideOnEntryHost(g, adminConfigHandler(g, os.Getenv("GATEWAY_ADMIN_TOKEN"), *runtimePath, serverCfg)))
		mux.HandleFunc("/admin/config/status", hideOnEntryHost(g, adminStatusHandler(g, os.Getenv("GATEWAY_ADMIN_TOKEN"), *runtimePath)))
		log.Print("[RRS] 已启用 /admin/config 配置下发与 /admin/config/status 状态确认接口")
	}
	mux.HandleFunc("/", g.Middleware)

	addr := fmt.Sprintf("%s:%d", cfg.Server.Host, cfg.Server.Port)
	srv := &http.Server{Addr: addr, Handler: mux}

	if cfg.Server.Mode == "tls" {
		cert, err := tls.LoadX509KeyPair(cfg.Server.TLSCert, cfg.Server.TLSKey)
		if err != nil {
			log.Fatalf("load tls keypair: %v", err)
		}
		baseTLS := &tls.Config{
			Certificates: []tls.Certificate{cert},
			MinVersion:   tls.VersionTLS12,
		}
		rawLn, err := net.Listen("tcp", addr)
		if err != nil {
			log.Fatalf("listen: %v", err)
		}
		ln := &fpListener{Listener: rawLn, baseTLS: baseTLS}
		// 把 per-connection 的指纹通过 ConnContext 注入到 request context
		srv.ConnContext = func(ctx context.Context, c net.Conn) context.Context {
			if fpc, ok := c.(*fpConn); ok {
				ctx = context.WithValue(ctx, guard.CtxJA3, fpc.ja3)
				ctx = context.WithValue(ctx, guard.CtxJA4, fpc.ja4)
			}
			return ctx
		}
		log.Printf("[RRS] TLS 模式已启动: https://%s", addr)
		log.Printf("  证书: %s", cfg.Server.TLSCert)
		if err := srv.Serve(ln); err != nil {
			log.Fatalf("serve: %v", err)
		}
	} else {
		log.Printf("[RRS] HTTP 模式已启动: http://%s", addr)
		log.Printf("  部署在 Cloudflare Tunnel / nginx 后面时使用本模式")
		if err := http.ListenAndServe(addr, mux); err != nil {
			log.Fatalf("serve: %v", err)
		}
	}
}

// fpListener 包装 net.Listener，为每个连接构造带指纹计算的 tls.Conn。
type fpListener struct {
	net.Listener
	baseTLS *tls.Config
}

func (l *fpListener) Accept() (net.Conn, error) {
	raw, err := l.Listener.Accept()
	if err != nil {
		return nil, err
	}
	fc := &fpConn{Conn: raw}
	cfg := l.baseTLS.Clone()
	cfg.GetConfigForClient = func(chi *tls.ClientHelloInfo) (*tls.Config, error) {
		fc.ja3 = fingerprint.JA3Hash(chi)
		fc.ja4 = fingerprint.JA4(chi)
		return nil, nil
	}
	fc.Conn = tls.Server(raw, cfg)
	return fc, nil
}

type fpConn struct {
	net.Conn
	ja3, ja4 string
}
