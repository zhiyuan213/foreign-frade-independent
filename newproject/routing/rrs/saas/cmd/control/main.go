package main

import (
	"context"
	"log"
	"net/http"
	"os"
	"os/signal"
	"rrs/saas/internal/control"
	"syscall"
	"time"
)

func env(k, d string) string {
	if v := os.Getenv(k); v != "" {
		return v
	}
	return d
}
func main() {
	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()
	a, e := control.New(ctx, control.Config{L0ReportToken: os.Getenv("L0_REPORT_TOKEN"), RegistrationCode: os.Getenv("REGISTRATION_CODE"), TrustProxy: os.Getenv("TRUST_PROXY") == "true", DisableRegistration: os.Getenv("DISABLE_REGISTRATION") == "true", DatabaseURL: os.Getenv("DATABASE_URL"), BaseURL: env("BASE_URL", "http://127.0.0.1:8090"), AdminEmail: os.Getenv("ADMIN_EMAIL"), AdminPassword: os.Getenv("ADMIN_PASSWORD"), WebDir: env("WEB_DIR", "/app/web"), SMTPHost: env("SMTP_HOST", "mailpit:1025"), SMTPFrom: env("SMTP_FROM", "noreply@example.com"), SecureCookie: env("REQUIRE_SECURE_COOKIE", "true") != "false"})
	if e != nil {
		log.Fatal(e)
	}
	defer a.Close()
	server := &http.Server{Addr: env("LISTEN_ADDR", ":8090"), Handler: a.Handler(), ReadHeaderTimeout: 5 * time.Second, ReadTimeout: 15 * time.Second, WriteTimeout: 30 * time.Second, IdleTimeout: 60 * time.Second, MaxHeaderBytes: 16384}
	go func() {
		<-ctx.Done()
		shutdown, cancel := context.WithTimeout(context.Background(), 10*time.Second)
		defer cancel()
		server.Shutdown(shutdown)
	}()
	log.Print("管理平台启动；已支持站点配置启用/下发/回滚/确认（业务网关需升级到含 /admin/config 的版本）")
	if e = server.ListenAndServe(); e != nil && e != http.ErrServerClosed {
		log.Fatal(e)
	}
}
