package control

import (
	"context"
	"crypto/rand"
	"crypto/sha256"
	_ "embed"
	"encoding/hex"
	"encoding/json"
	"errors"
	"github.com/jackc/pgx/v5"
	"github.com/jackc/pgx/v5/pgconn"
	"github.com/jackc/pgx/v5/pgxpool"
	"golang.org/x/crypto/bcrypt"
	"io"
	"net"
	"net/http"
	"net/url"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"time"
)

//go:embed schema.sql
var schema string

//go:embed migrations/002_l0_update_runs.sql
var l0UpdateMigration string

//go:embed migrations/003_site_deployments_confirmed.sql
var siteDeploymentsConfirmedMigration string

type Config struct {
	RegistrationCode string
	L0ReportToken    string
	// TrustProxy requires a private listener behind a proxy that overwrites X-Real-IP.
	TrustProxy                                                                  bool
	DatabaseURL, BaseURL, AdminEmail, AdminPassword, WebDir, SMTPHost, SMTPFrom string
	SecureCookie                                                                bool
	DisableRegistration                                                         bool
	SendMail                                                                    func(string, string) error
}
type App struct {
	gatewayTransport http.RoundTripper // Internal dependency override for local integration tests.
	db               *pgxpool.Pool
	cfg              Config
	mu               sync.Mutex
	limits           map[string]bucket
}
type bucket struct {
	start time.Time
	n     int
}

func New(ctx context.Context, c Config) (*App, error) {
	if c.L0ReportToken != "" && len(c.L0ReportToken) < 32 {
		return nil, errors.New("L0_REPORT_TOKEN 至少需要32字节")
	}
	u, e := url.Parse(c.BaseURL)
	if e != nil || u.Host == "" || u.Path != "" || (u.Scheme != "http" && u.Scheme != "https") {
		return nil, errors.New("BASE_URL 必须是无路径的 HTTP/HTTPS 地址")
	}
	if !c.SecureCookie && u.Hostname() != "localhost" && u.Hostname() != "127.0.0.1" && u.Hostname() != "::1" {
		return nil, errors.New("非本机地址必须使用安全 Cookie")
	}
	if c.SecureCookie && u.Scheme != "https" {
		return nil, errors.New("安全 Cookie 必须使用 HTTPS")
	}
	p, e := pgxpool.New(ctx, c.DatabaseURL)
	if e != nil {
		return nil, e
	}
	a := &App{db: p, cfg: c, limits: map[string]bucket{}}
	for i := 0; i < 30; i++ {
		e = p.Ping(ctx)
		if e == nil {
			break
		}
		select {
		case <-ctx.Done():
			p.Close()
			return nil, ctx.Err()
		case <-time.After(time.Second):
		}
	}
	if e != nil {
		p.Close()
		return nil, e
	}
	tx, e := p.Begin(ctx)
	if e == nil {
		defer tx.Rollback(ctx)
		_, e = tx.Exec(ctx, "SELECT pg_advisory_xact_lock(9948301)")
		if e == nil {
			_, e = tx.Exec(ctx, schema)
		}
		if e == nil {
			_, e = tx.Exec(ctx, l0UpdateMigration)
		}
		if e == nil {
			_, e = tx.Exec(ctx, siteDeploymentsConfirmedMigration)
		}
		if e == nil {
			e = tx.Commit(ctx)
		}
	}
	if e != nil {
		p.Close()
		return nil, e
	}
	if e = a.ensureAdmin(ctx); e != nil {
		p.Close()
		return nil, e
	}
	return a, nil
}
func (a *App) Close() { a.db.Close() }
func (a *App) ensureAdmin(ctx context.Context) error {
	if a.cfg.AdminEmail == "" && a.cfg.AdminPassword == "" {
		return nil
	}
	email, err := validateCredentials(a.cfg.AdminEmail, a.cfg.AdminPassword)
	if err != nil {
		return err
	}
	hash, err := passwordHash(a.cfg.AdminPassword)
	if err != nil {
		return err
	}
	_, err = a.db.Exec(ctx, "INSERT INTO users(id,email,password_hash,role,email_verified) VALUES($1,$2,$3,'admin',true) ON CONFLICT(email) DO NOTHING", random(), email, hash)
	return err
}
func random() string {
	b := make([]byte, 32)
	if _, err := rand.Read(b); err != nil {
		panic(err)
	}
	return hex.EncodeToString(b)
}
func digest(s string) string { b := sha256.Sum256([]byte(s)); return hex.EncodeToString(b[:]) }
func passwordHash(s string) (string, error) {
	b, e := bcrypt.GenerateFromPassword([]byte(digest(s)), bcrypt.DefaultCost)
	return string(b), e
}
func write(w http.ResponseWriter, status int, v any) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	json.NewEncoder(w).Encode(v)
}
func fail(w http.ResponseWriter, status int, msg string) {
	write(w, status, map[string]string{"error": msg})
}
func decode(w http.ResponseWriter, r *http.Request, v any) bool {
	r.Body = http.MaxBytesReader(w, r.Body, 65536)
	d := json.NewDecoder(r.Body)
	d.DisallowUnknownFields()
	if d.Decode(v) != nil {
		fail(w, 400, "请求 JSON 格式或字段无效")
		return false
	}
	var rest any
	if d.Decode(&rest) != io.EOF {
		fail(w, 400, "仅允许一个 JSON 对象")
		return false
	}
	return true
}
func dbError(w http.ResponseWriter, e error) {
	var pe *pgconn.PgError
	if errors.As(e, &pe) && pe.Code == "23505" {
		fail(w, 409, "邮箱或域名已存在")
		return
	}
	fail(w, 500, "数据库操作失败")
}

type identity struct {
	ID           string `json:"id"`
	Email        string `json:"email"`
	Role         string `json:"role"`
	Verified     bool   `json:"email_verified"`
	CodeVerified bool   `json:"registration_code_verified"`
	TenantID     string `json:"-"`
}

func (a *App) auth(w http.ResponseWriter, r *http.Request) (identity, bool) {
	var u identity
	c, e := r.Cookie("session")
	if e == nil {
		e = a.db.QueryRow(r.Context(), "SELECT u.id,u.email,u.role,u.email_verified,u.registration_code_verified,COALESCE(u.tenant_id,'') FROM sessions s JOIN users u ON u.id=s.user_id WHERE s.hash=$1 AND s.expires_at>now()", digest(c.Value)).Scan(&u.ID, &u.Email, &u.Role, &u.Verified, &u.CodeVerified, &u.TenantID)
	}
	if e != nil {
		if errors.Is(e, http.ErrNoCookie) || errors.Is(e, pgx.ErrNoRows) {
			fail(w, 401, "请先登录")
		} else {
			dbError(w, e)
		}
		return u, false
	}
	return u, true
}
func (a *App) Handler() http.Handler {
	mux := http.NewServeMux()
	mux.HandleFunc("GET /healthz", func(w http.ResponseWriter, r *http.Request) {
		if a.db.Ping(r.Context()) != nil {
			fail(w, 503, "数据库不可用")
			return
		}
		write(w, 200, map[string]string{"status": "ok"})
	})
	mux.HandleFunc("/api/", a.api)
	mux.HandleFunc("/", func(w http.ResponseWriter, r *http.Request) {
		if r.Method != "GET" && r.Method != "HEAD" {
			fail(w, 405, "方法不支持")
			return
		}
		p := filepath.Join(a.cfg.WebDir, filepath.Clean("/"+r.URL.Path))
		if info, e := os.Stat(p); e == nil && !info.IsDir() {
			http.ServeFile(w, r, p)
			return
		}
		http.ServeFile(w, r, filepath.Join(a.cfg.WebDir, "index.html"))
	})
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("X-Content-Type-Options", "nosniff")
		w.Header().Set("Referrer-Policy", "same-origin")
		w.Header().Set("X-Frame-Options", "DENY")
		if strings.HasPrefix(r.URL.Path, "/api/") {
			w.Header().Set("Cache-Control", "no-store")
			if r.Method != "GET" && r.Method != "HEAD" && !(r.Method == "POST" && r.URL.Path == l0IngestPath) && r.Header.Get("Origin") != a.cfg.BaseURL {
				fail(w, 403, "请求来源不允许")
				return
			}
		}
		mux.ServeHTTP(w, r)
	})
}
func (a *App) rate(r *http.Request) bool {
	host, _, _ := net.SplitHostPort(r.RemoteAddr)
	if a.cfg.TrustProxy {
		if ip := net.ParseIP(r.Header.Get("X-Real-IP")); ip != nil {
			host = ip.String()
		}
	}
	a.mu.Lock()
	defer a.mu.Unlock()
	now := time.Now()
	for k, b := range a.limits {
		if now.Sub(b.start) > time.Minute {
			delete(a.limits, k)
		}
	}
	if len(a.limits) > 10000 {
		return false
	}
	b := a.limits[host]
	if b.start.IsZero() {
		b.start = now
	}
	b.n++
	a.limits[host] = b
	return b.n <= 20
}
func (a *App) api(w http.ResponseWriter, r *http.Request) {
	p := strings.TrimSuffix(r.URL.Path, "/")
	if r.URL.Path == l0IngestPath && r.Method == "POST" {
		a.ingestL0Update(w, r)
		return
	}
	switch p {
	case "/api/auth/register":
		if r.Method == "POST" {
			a.register(w, r)
			return
		}
	case "/api/auth/login":
		if r.Method == "POST" {
			a.login(w, r)
			return
		}
	case "/api/auth/verify":
		if r.Method == "POST" {
			a.verify(w, r)
			return
		}
	}
	u, ok := a.auth(w, r)
	if !ok {
		return
	}
	switch {
	case p == "/api/auth/me" && r.Method == "GET":
		a.me(w, r, u)
	case p == "/api/auth/resend-verification" && r.Method == "POST":
		a.resendVerification(w, r, u)
	case p == "/api/auth/logout" && r.Method == "POST":
		c, _ := r.Cookie("session")
		_, err := a.db.Exec(r.Context(), "DELETE FROM sessions WHERE hash=$1", digest(c.Value))
		if err != nil {
			dbError(w, err)
			return
		}
		a.cookie(w, "", -1)
		write(w, 200, map[string]string{"message": "已退出"})
	case p == "/api/application":
		a.application(w, r, u)
	case p == "/api/sites" || strings.HasPrefix(p, "/api/sites/"):
		a.sites(w, r, u)
	case strings.HasPrefix(p, "/api/admin/"):
		if u.Role != "admin" {
			fail(w, 403, "需要管理员权限")
			return
		}
		a.admin(w, r, u)
	case p == "/api/audit" && r.Method == "GET":
		a.audit(w, r, u)
	default:
		fail(w, 404, "接口不存在")
	}
}
func auditTx(ctx context.Context, tx pgx.Tx, u identity, tenant, action string, details any) error {
	b, e := json.Marshal(details)
	if e != nil {
		return e
	}
	_, e = tx.Exec(ctx, "INSERT INTO audit_logs(tenant_id,actor_id,action,details) VALUES($1,$2,$3,$4)", tenant, u.ID, action, b)
	return e
}
