package control

import (
	"crypto/subtle"
	"encoding/json"
	"fmt"
	"net/http"
	"regexp"
	"strconv"
	"strings"
	"time"
)

const l0IngestPath = "/api/internal/l0-updates"

var l0RunID = regexp.MustCompile(`^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$`)

type L0DatasetUpdate struct {
	Name          string `json:"name"`
	Status        string `json:"status"`
	PreviousCount *int64 `json:"previous_count"`
	CurrentCount  *int64 `json:"current_count"`
	UpdatedCount  int64  `json:"updated_count"`
	Error         string `json:"error"`
}
type L0UpdateReport struct {
	Recovered  bool              `json:"recovered,omitempty"`
	RunID      string            `json:"run_id"`
	Source     string            `json:"source"`
	StartedAt  time.Time         `json:"started_at"`
	FinishedAt time.Time         `json:"finished_at"`
	Status     string            `json:"status"`
	Datasets   []L0DatasetUpdate `json:"datasets"`
}
type l0HistoryItem struct {
	L0UpdateReport
	ID         string    `json:"id"`
	ReceivedAt time.Time `json:"received_at"`
}

func (v L0UpdateReport) validate() error {
	if !l0RunID.MatchString(v.RunID) || strings.TrimSpace(v.Source) == "" || len(v.Source) > 128 || strings.ContainsAny(v.Source, "\r\n\x00") {
		return fmt.Errorf("批次编号或来源无效")
	}
	if v.StartedAt.IsZero() || v.FinishedAt.Before(v.StartedAt) || (!v.Recovered && v.FinishedAt.Sub(v.StartedAt) > 24*time.Hour) || v.FinishedAt.After(time.Now().Add(10*time.Minute)) {
		return fmt.Errorf("更新时间无效")
	}
	expected := map[string]bool{"facebook": true, "google": true, "datacenter": true, "vpn": true, "blacklist": true, "tor": true, "tiktok": true, "geo": true}
	if len(v.Datasets) != len(expected) {
		return fmt.Errorf("必须包含八个数据集的更新结果")
	}
	success := 0
	for _, d := range v.Datasets {
		if !expected[d.Name] {
			return fmt.Errorf("数据集名称无效或重复")
		}
		delete(expected, d.Name)
		for _, n := range []*int64{d.PreviousCount, d.CurrentCount, &d.UpdatedCount} {
			if n != nil && (*n < 0 || *n > 1000000000) {
				return fmt.Errorf("记录条数无效")
			}
		}
		if len(d.Error) > 2048 {
			return fmt.Errorf("失败原因过长")
		}
		switch d.Status {
		case "success":
			if d.CurrentCount == nil || *d.CurrentCount <= 0 || d.UpdatedCount != *d.CurrentCount || d.Error != "" {
				return fmt.Errorf("成功数据集的写入条数或状态无效")
			}
			success++
		case "failed":
			if d.UpdatedCount != 0 || strings.TrimSpace(d.Error) == "" {
				return fmt.Errorf("失败数据集必须包含原因，写入条数为零")
			}
		default:
			return fmt.Errorf("数据集状态无效")
		}
	}
	want := "partial"
	if success == 0 {
		want = "failed"
	} else if success == len(v.Datasets) {
		want = "success"
	}
	if v.Status != want {
		return fmt.Errorf("批次状态与数据集结果不一致")
	}
	return nil
}

func (a *App) ingestL0Update(w http.ResponseWriter, r *http.Request) {
	if a.cfg.L0ReportToken == "" {
		fail(w, 503, "数据更新上报未启用")
		return
	}
	token := strings.TrimPrefix(r.Header.Get("Authorization"), "Bearer ")
	if r.Header.Get("Authorization") == token || subtle.ConstantTimeCompare([]byte(digest(token)), []byte(digest(a.cfg.L0ReportToken))) != 1 {
		fail(w, 401, "上报凭据无效")
		return
	}
	var v L0UpdateReport
	if !decode(w, r, &v) {
		return
	}
	if err := v.validate(); err != nil {
		fail(w, 400, err.Error())
		return
	}
	raw, err := json.Marshal(v)
	if err != nil {
		fail(w, 400, "更新记录格式无效")
		return
	}
	tag, err := a.db.Exec(r.Context(), `INSERT INTO l0_update_runs(run_id,source,started_at,finished_at,status,report) VALUES($1,$2,$3,$4,$5,$6) ON CONFLICT(run_id) DO NOTHING`, v.RunID, v.Source, v.StartedAt, v.FinishedAt, v.Status, raw)
	if err != nil {
		dbError(w, err)
		return
	}
	if tag.RowsAffected() == 0 {
		var same bool
		if err = a.db.QueryRow(r.Context(), "SELECT report=$2::jsonb FROM l0_update_runs WHERE run_id=$1", v.RunID, raw).Scan(&same); err != nil {
			dbError(w, err)
			return
		}
		if !same {
			fail(w, 409, "批次编号已存在且内容不同")
			return
		}
		write(w, 200, map[string]string{"message": "记录已接收", "run_id": v.RunID})
		return
	}
	write(w, 201, map[string]string{"message": "记录已保存", "run_id": v.RunID})
}

func (a *App) l0Updates(w http.ResponseWriter, r *http.Request) {
	limit := 50
	if s := r.URL.Query().Get("limit"); s != "" {
		n, err := strconv.Atoi(s)
		if err != nil || n < 1 || n > 100 {
			fail(w, 400, "分页条数需为1–100")
			return
		}
		limit = n
	}
	var before int64
	if s := r.URL.Query().Get("before"); s != "" {
		n, err := strconv.ParseInt(s, 10, 64)
		if err != nil || n <= 0 {
			fail(w, 400, "分页游标无效")
			return
		}
		before = n
	}
	status := r.URL.Query().Get("status")
	if status != "" && status != "success" && status != "partial" && status != "failed" {
		fail(w, 400, "状态筛选无效")
		return
	}
	rows, err := a.db.Query(r.Context(), `SELECT id::text,report,received_at FROM l0_update_runs WHERE ($1::bigint=0 OR id<$1) AND ($2='' OR status=$2) ORDER BY l0_update_runs.id DESC LIMIT $3`, before, status, limit+1)
	if err != nil {
		dbError(w, err)
		return
	}
	defer rows.Close()
	items := []l0HistoryItem{}
	for rows.Next() {
		var item l0HistoryItem
		var raw []byte
		if err = rows.Scan(&item.ID, &raw, &item.ReceivedAt); err != nil {
			dbError(w, err)
			return
		}
		if err = json.Unmarshal(raw, &item.L0UpdateReport); err != nil {
			dbError(w, err)
			return
		}
		items = append(items, item)
	}
	if err = rows.Err(); err != nil {
		dbError(w, err)
		return
	}
	next := ""
	if len(items) > limit {
		items = items[:limit]
		next = items[len(items)-1].ID
	}
	write(w, 200, map[string]any{"items": items, "next_cursor": next})
}
