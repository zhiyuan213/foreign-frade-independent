package control

import (
	"errors"
	"golang.org/x/crypto/bcrypt"
	"net/http"
	"net/mail"
	"net/smtp"
	"strings"
	"time"
)

type credentials struct {
	Email    string `json:"email"`
	Password string `json:"password"`
}

func validateCredentials(email, password string) (string, error) {
	email = strings.ToLower(strings.TrimSpace(email))
	m, e := mail.ParseAddress(email)
	if e != nil || m.Address != email || len(email) > 254 {
		return "", errors.New("邮箱格式无效")
	}
	if len(password) < 12 || len(password) > 128 {
		return "", errors.New("密码长度需为 12–128 字节")
	}
	return email, nil
}
func (a *App) register(w http.ResponseWriter, r *http.Request) {
	if a.cfg.DisableRegistration {
		fail(w, http.StatusServiceUnavailable, "注册暂未开放：平台尚未配置验证邮件服务，请联系管理员")
		return
	}
	if !a.rate(r) {
		fail(w, 429, "请求过于频繁，请稍后再试")
		return
	}
	var c struct {
		credentials
		VerificationCode string `json:"verification_code"`
	}
	if !decode(w, r, &c) {
		return
	}
	email, e := validateCredentials(c.Email, c.Password)
	if e != nil {
		fail(w, 400, e.Error())
		return
	}
	fixed := a.cfg.RegistrationCode != ""
	if fixed && c.VerificationCode != a.cfg.RegistrationCode {
		fail(w, 400, "验证码错误，请重新输入")
		return
	}
	hash, e := passwordHash(c.Password)
	if e != nil {
		fail(w, 500, "密码处理失败")
		return
	}
	ctx := r.Context()
	tx, e := a.db.Begin(ctx)
	if e != nil {
		dbError(w, e)
		return
	}
	defer tx.Rollback(ctx)
	tid, uid, token := random(), random(), random()
	_, e = tx.Exec(ctx, "INSERT INTO tenants(id) VALUES($1)", tid)
	if e == nil {
		_, e = tx.Exec(ctx, "INSERT INTO users(id,tenant_id,email,password_hash,role,registration_code_verified) VALUES($1,$2,$3,$4,'owner',$5)", uid, tid, email, hash, fixed)
	}
	if e == nil && !fixed {
		_, e = tx.Exec(ctx, "INSERT INTO email_tokens(hash,user_id,expires_at) VALUES($1,$2,now()+interval '24 hours')", digest(token), uid)
	}
	if e != nil {
		dbError(w, e)
		return
	}
	if !fixed {
		if e = a.sendVerification(email, token); e != nil {
			fail(w, 503, "验证邮件发送失败，请稍后重新注册")
			return
		}
	}
	if e = tx.Commit(ctx); e != nil {
		dbError(w, e)
		return
	}
	message := "注册成功，请查收验证邮件后登录"
	if fixed {
		message = "注册成功，请登录后提交开户申请"
	}
	write(w, 201, map[string]string{"message": message})
}
func (a *App) sendVerification(email, token string) error {
	link := a.cfg.BaseURL + "/?verify=" + token
	if a.cfg.SendMail != nil {
		return a.cfg.SendMail(email, link)
	}
	from := a.cfg.SMTPFrom
	if from == "" {
		from = "noreply@example.com"
	}
	return smtp.SendMail(a.cfg.SMTPHost, nil, from, []string{email}, []byte("From: "+from+"\r\nTo: "+email+"\r\nSubject: Verify your email\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n请在24小时内打开链接确认邮箱：\n"+link+"\n"))
}
func (a *App) login(w http.ResponseWriter, r *http.Request) {
	if !a.rate(r) {
		fail(w, 429, "请求过于频繁，请稍后再试")
		return
	}
	var c credentials
	if !decode(w, r, &c) {
		return
	}
	email, e := validateCredentials(c.Email, c.Password)
	if e != nil {
		fail(w, 401, "邮箱或密码错误")
		return
	}
	var u identity
	var hash string
	e = a.db.QueryRow(r.Context(), "SELECT id,email,role,email_verified,registration_code_verified,COALESCE(tenant_id,''),password_hash FROM users WHERE email=$1", email).Scan(&u.ID, &u.Email, &u.Role, &u.Verified, &u.CodeVerified, &u.TenantID, &hash)
	if e != nil {
		hash = "$2a$10$7EqJtq98hPqEX7fNZaFWoO5bmyI6F4bvPFpW0yHfJdF.TFR6Pjsym"
	}
	valid := bcrypt.CompareHashAndPassword([]byte(hash), []byte(digest(c.Password))) == nil
	if e != nil || !valid {
		fail(w, 401, "邮箱或密码错误")
		return
	}
	token := random()
	_, e = a.db.Exec(r.Context(), "INSERT INTO sessions(hash,user_id,expires_at) VALUES($1,$2,now()+interval '24 hours')", digest(token), u.ID)
	if e != nil {
		dbError(w, e)
		return
	}
	a.cookie(w, token, 86400)
	a.me(w, r, u)
}
func (a *App) cookie(w http.ResponseWriter, token string, age int) {
	http.SetCookie(w, &http.Cookie{Name: "session", Value: token, Path: "/", HttpOnly: true, Secure: a.cfg.SecureCookie, SameSite: http.SameSiteStrictMode, MaxAge: age})
}
func (a *App) verify(w http.ResponseWriter, r *http.Request) {
	var b struct {
		Token string `json:"token"`
	}
	if !decode(w, r, &b) {
		return
	}
	if len(b.Token) != 64 {
		fail(w, 400, "验证链接无效或已过期")
		return
	}
	tx, e := a.db.Begin(r.Context())
	if e != nil {
		dbError(w, e)
		return
	}
	defer tx.Rollback(r.Context())
	var uid string
	e = tx.QueryRow(r.Context(), "DELETE FROM email_tokens WHERE hash=$1 AND expires_at>now() RETURNING user_id", digest(b.Token)).Scan(&uid)
	if e != nil {
		fail(w, 400, "验证链接无效或已过期")
		return
	}
	_, e = tx.Exec(r.Context(), "UPDATE users SET email_verified=true WHERE id=$1", uid)
	if e == nil {
		e = tx.Commit(r.Context())
	}
	if e != nil {
		dbError(w, e)
		return
	}
	write(w, 200, map[string]string{"message": "邮箱已验证，请登录并提交开户申请"})
}

type Tenant struct {
	ID           string     `json:"id"`
	Status       string     `json:"status"`
	SiteLimit    int        `json:"site_limit"`
	RequestLimit int64      `json:"request_limit"`
	ExpiresAt    *time.Time `json:"expires_at"`
	CreatedAt    time.Time  `json:"created_at"`
	Email        string     `json:"email,omitempty"`
	Application  any        `json:"application"`
}

func (a *App) me(w http.ResponseWriter, r *http.Request, u identity) {
	var tenant *Tenant
	if u.TenantID != "" {
		tenant = &Tenant{}
		e := a.db.QueryRow(r.Context(), "SELECT id,status,site_limit,request_limit,expires_at,created_at FROM tenants WHERE id=$1", u.TenantID).Scan(&tenant.ID, &tenant.Status, &tenant.SiteLimit, &tenant.RequestLimit, &tenant.ExpiresAt, &tenant.CreatedAt)
		if e != nil {
			dbError(w, e)
			return
		}
	}
	write(w, 200, map[string]any{"user": u, "tenant": tenant})
}

// resendVerification serializes changes per user; SMTP failure rolls back token replacement.
func (a *App) resendVerification(w http.ResponseWriter, r *http.Request, u identity) {
	if a.cfg.RegistrationCode != "" && !a.cfg.DisableRegistration {
		fail(w, 409, "当前使用注册验证码，无需发送验证邮件")
		return
	}
	if a.cfg.DisableRegistration {
		fail(w, http.StatusServiceUnavailable, "注册暂未开放：平台尚未配置验证邮件服务，请联系管理员")
		return
	}
	if !a.rate(r) {
		fail(w, 429, "请求过于频繁，请稍后再试")
		return
	}
	var body struct{}
	if !decode(w, r, &body) {
		return
	}
	ctx := r.Context()
	tx, err := a.db.Begin(ctx)
	if err != nil {
		dbError(w, err)
		return
	}
	defer tx.Rollback(ctx)
	var verified bool
	if err = tx.QueryRow(ctx, "SELECT email_verified FROM users WHERE id=$1 FOR UPDATE", u.ID).Scan(&verified); err != nil {
		dbError(w, err)
		return
	}
	if verified {
		fail(w, 409, "邮箱已经验证，无需重发")
		return
	}
	token := random()
	_, err = tx.Exec(ctx, "DELETE FROM email_tokens WHERE user_id=$1", u.ID)
	if err == nil {
		_, err = tx.Exec(ctx, "INSERT INTO email_tokens(hash,user_id,expires_at) VALUES($1,$2,now()+interval '24 hours')", digest(token), u.ID)
	}
	if err != nil {
		dbError(w, err)
		return
	}
	if err = a.sendVerification(u.Email, token); err != nil {
		fail(w, 503, "验证邮件发送失败，原验证链接仍保留，请稍后重试")
		return
	}
	if err = tx.Commit(ctx); err != nil {
		dbError(w, err)
		return
	}
	write(w, 200, map[string]string{"message": "验证邮件已重新发送，请使用最新链接"})
}
