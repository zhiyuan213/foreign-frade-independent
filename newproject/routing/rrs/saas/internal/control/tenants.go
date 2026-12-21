package control

import (
	"encoding/json"
	"github.com/jackc/pgx/v5"
	"net/http"
	"strings"
	"time"
)

type Application struct {
	Purpose     string    `json:"purpose"`
	Domains     []string  `json:"domains"`
	SubmittedAt time.Time `json:"submitted_at"`
}

func (a *App) application(w http.ResponseWriter, r *http.Request, u identity) {
	if u.TenantID == "" {
		fail(w, 403, "管理员不提交开户申请")
		return
	}
	ctx := r.Context()
	if r.Method == "GET" {
		var ap Application
		var raw []byte
		e := a.db.QueryRow(ctx, "SELECT purpose,domains,submitted_at FROM applications WHERE tenant_id=$1", u.TenantID).Scan(&ap.Purpose, &raw, &ap.SubmittedAt)
		if e == pgx.ErrNoRows {
			write(w, 200, map[string]any{"application": nil})
			return
		}
		if e != nil {
			dbError(w, e)
			return
		}
		json.Unmarshal(raw, &ap.Domains)
		write(w, 200, map[string]any{"application": ap})
		return
	}
	if r.Method != "POST" {
		fail(w, 405, "方法不支持")
		return
	}
	if !u.Verified && !u.CodeVerified {
		fail(w, 403, "请先验证邮箱")
		return
	}
	var b struct {
		Purpose string   `json:"purpose"`
		Domains []string `json:"domains"`
	}
	if !decode(w, r, &b) {
		return
	}
	b.Purpose = strings.TrimSpace(b.Purpose)
	if len(b.Purpose) < 5 || len(b.Purpose) > 2000 || len(b.Domains) < 1 || len(b.Domains) > 10 {
		fail(w, 400, "用途需5–2000字节，域名需1–10个")
		return
	}
	for i, d := range b.Domains {
		v, e := normalizeApplicationDomain(d)
		if e != nil {
			fail(w, 400, e.Error())
			return
		}
		b.Domains[i] = v
	}
	tx, e := a.db.Begin(ctx)
	if e != nil {
		dbError(w, e)
		return
	}
	defer tx.Rollback(ctx)
	var status string
	e = tx.QueryRow(ctx, "SELECT status FROM tenants WHERE id=$1 FOR UPDATE", u.TenantID).Scan(&status)
	if e != nil {
		dbError(w, e)
		return
	}
	if status != "pending" && status != "applied" {
		fail(w, 409, "当前账户状态不能提交申请")
		return
	}
	raw, _ := json.Marshal(b.Domains)
	_, e = tx.Exec(ctx, "INSERT INTO applications(tenant_id,purpose,domains) VALUES($1,$2,$3) ON CONFLICT(tenant_id) DO UPDATE SET purpose=$2,domains=$3,submitted_at=now()", u.TenantID, b.Purpose, raw)
	if e == nil {
		_, e = tx.Exec(ctx, "UPDATE tenants SET status='applied' WHERE id=$1", u.TenantID)
	}
	if e == nil {
		e = auditTx(ctx, tx, u, u.TenantID, "application.submit", map[string]any{})
	}
	if e == nil {
		e = tx.Commit(ctx)
	}
	if e != nil {
		dbError(w, e)
		return
	}
	write(w, 200, map[string]string{"message": "申请已提交，等待管理员审核"})
}
func (a *App) admin(w http.ResponseWriter, r *http.Request, u identity) {
	if strings.TrimSuffix(r.URL.Path, "/") == "/api/admin/l0-updates" && r.Method == "GET" {
		a.l0Updates(w, r)
		return
	}
	ctx := r.Context()
	if r.URL.Path == "/api/admin/tenants" && r.Method == "GET" {
		rows, e := a.db.Query(ctx, "SELECT t.id,t.status,t.site_limit,t.request_limit,t.expires_at,t.created_at,u.email,a.purpose,a.domains,a.submitted_at FROM tenants t JOIN users u ON u.tenant_id=t.id LEFT JOIN applications a ON a.tenant_id=t.id ORDER BY t.created_at DESC LIMIT 500")
		if e != nil {
			dbError(w, e)
			return
		}
		defer rows.Close()
		items := []Tenant{}
		for rows.Next() {
			var v Tenant
			var purpose *string
			var raw []byte
			var at *time.Time
			if e = rows.Scan(&v.ID, &v.Status, &v.SiteLimit, &v.RequestLimit, &v.ExpiresAt, &v.CreatedAt, &v.Email, &purpose, &raw, &at); e != nil {
				dbError(w, e)
				return
			}
			if purpose != nil {
				var domains []string
				json.Unmarshal(raw, &domains)
				v.Application = Application{*purpose, domains, *at}
			}
			items = append(items, v)
		}
		if rows.Err() != nil {
			dbError(w, rows.Err())
			return
		}
		write(w, 200, map[string]any{"items": items})
		return
	}
	parts := strings.Split(strings.Trim(r.URL.Path, "/"), "/")
	if len(parts) != 5 || parts[2] != "tenants" || r.Method != "POST" {
		fail(w, 404, "接口不存在")
		return
	}
	id, action := parts[3], parts[4]
	var b struct {
		SiteLimit    int       `json:"site_limit"`
		RequestLimit int64     `json:"request_limit"`
		ExpiresAt    time.Time `json:"expires_at"`
		Reason       string    `json:"reason"`
	}
	if !decode(w, r, &b) {
		return
	}
	if len(strings.TrimSpace(b.Reason)) < 2 || len(b.Reason) > 1000 {
		fail(w, 400, "请填写2–1000字节的操作原因")
		return
	}
	if action != "approve" && action != "suspend" {
		fail(w, 404, "接口不存在")
		return
	}
	if action == "approve" && (b.SiteLimit < 1 || b.SiteLimit > 1000 || b.RequestLimit < 1 || b.RequestLimit > 9007199254740991 || !b.ExpiresAt.After(time.Now())) {
		fail(w, 400, "额度或有效期无效")
		return
	}
	tx, e := a.db.Begin(ctx)
	if e != nil {
		dbError(w, e)
		return
	}
	defer tx.Rollback(ctx)
	var status string
	var oldLimit int
	var oldRequests int64
	var oldExpiry *time.Time
	e = tx.QueryRow(ctx, "SELECT status,site_limit,request_limit,expires_at FROM tenants WHERE id=$1 FOR UPDATE", id).Scan(&status, &oldLimit, &oldRequests, &oldExpiry)
	if e == pgx.ErrNoRows {
		fail(w, 404, "租户不存在")
		return
	}
	if e != nil {
		dbError(w, e)
		return
	}
	if action == "approve" {
		if status != "applied" && status != "approved" && status != "suspended" {
			fail(w, 409, "租户尚未提交申请")
			return
		}
		var verified, applied bool
		e = tx.QueryRow(ctx, "SELECT (u.email_verified OR u.registration_code_verified),EXISTS(SELECT 1 FROM applications WHERE tenant_id=$1) FROM users u WHERE u.tenant_id=$1", id).Scan(&verified, &applied)
		if e != nil {
			dbError(w, e)
			return
		}
		if !verified || !applied {
			fail(w, 409, "租户尚未完成注册验证和开户申请")
			return
		}
		var count int
		e = tx.QueryRow(ctx, "SELECT count(*) FROM sites WHERE tenant_id=$1", id).Scan(&count)
		if e != nil {
			dbError(w, e)
			return
		}
		if b.SiteLimit < count {
			fail(w, 409, "站点额度不能低于现有站点数")
			return
		}
		_, e = tx.Exec(ctx, "UPDATE tenants SET status='approved',site_limit=$2,request_limit=$3,expires_at=$4 WHERE id=$1", id, b.SiteLimit, b.RequestLimit, b.ExpiresAt)
	} else {
		_, e = tx.Exec(ctx, "UPDATE tenants SET status='suspended' WHERE id=$1", id)
	}
	if e == nil {
		e = auditTx(ctx, tx, u, id, "tenant."+action, map[string]any{"before": map[string]any{"status": status, "site_limit": oldLimit, "request_limit": oldRequests, "expires_at": oldExpiry}, "reason": b.Reason, "site_limit": b.SiteLimit, "request_limit": b.RequestLimit, "expires_at": b.ExpiresAt})
	}
	if e == nil {
		e = tx.Commit(ctx)
	}
	if e != nil {
		dbError(w, e)
		return
	}
	write(w, 200, map[string]string{"message": "租户设置已保存"})
}
func (a *App) audit(w http.ResponseWriter, r *http.Request, u identity) {
	rows, e := a.db.Query(r.Context(), "SELECT id::text,tenant_id,actor_id,action,details,created_at FROM audit_logs WHERE ($1='admin' OR tenant_id=$2) ORDER BY id DESC LIMIT 200", u.Role, u.TenantID)
	if e != nil {
		dbError(w, e)
		return
	}
	defer rows.Close()
	items := []map[string]any{}
	for rows.Next() {
		var id, tenant, actor, action string
		var raw []byte
		var at time.Time
		if e = rows.Scan(&id, &tenant, &actor, &action, &raw, &at); e != nil {
			dbError(w, e)
			return
		}
		items = append(items, map[string]any{"id": id, "tenant_id": tenant, "actor_id": actor, "action": action, "details": json.RawMessage(raw), "created_at": at})
	}
	if rows.Err() != nil {
		dbError(w, rows.Err())
		return
	}
	write(w, 200, map[string]any{"items": items})
}
