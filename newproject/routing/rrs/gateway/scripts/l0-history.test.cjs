const test = require("node:test");
const assert = require("node:assert/strict");
const fs = require("node:fs");
const os = require("node:os");
const path = require("node:path");
const zlib = require("node:zlib");
const { createHistory, countEntries } = require("./l0-history.cjs");
function setup(t, extra = {}) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), "rrs-history-"));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  return { dir, h: createHistory({ dir, source: "test-host", ...extra }) };
}
function completed(h, status = "success") {
  const run = h.begin([{ name: "tor", previous_count: 3 }]);
  run.datasets[0] = {
    name: "tor",
    previous_count: 3,
    current_count: status === "success" ? 5 : 3,
    updated_count: status === "success" ? 5 : 0,
    status,
    error: status === "success" ? "" : "offline",
  };
  h.finish(run);
  return run;
}
test("counts published entries rather than IP addresses covered", (t) => {
  const { dir } = setup(t);
  const p = path.join(dir, "list.cidr");
  fs.writeFileSync(p, "# 2 entries\n\n8.8.8.0/24\n1.1.1.1/32\n");
  assert.equal(countEntries(p), 2);
  fs.writeFileSync(
    path.join(dir, "geo.gz"),
    zlib.gzipSync("8.8.8.0,8.8.8.255,US\n1.1.1.0,1.1.1.255,AU\n"),
  );
  assert.equal(countEntries(path.join(dir, "geo.gz")), 2);
  assert.equal(countEntries(path.join(dir, "missing")), null);
});
test("completed success and failure runs persist with counts", (t) => {
  const { dir, h } = setup(t);
  for (const status of ["success", "failed"]) {
    const run = completed(h, status),
      stored = JSON.parse(
        fs.readFileSync(path.join(dir, run.run_id + ".json")),
      );
    assert.equal(stored.status, status);
    assert.equal(
      stored.datasets[0].updated_count,
      status === "success" ? 5 : 0,
    );
    assert.ok(stored.finished_at);
  }
});
test("unfinished datasets become failed without overwriting successful ones", (t) => {
  const { h } = setup(t);
  const run = h.begin([
    { name: "tor", previous_count: 3 },
    { name: "vpn", previous_count: null },
  ]);
  run.datasets[0] = {
    name: "tor",
    previous_count: 3,
    current_count: 5,
    updated_count: 5,
    status: "success",
    error: "",
  };
  h.finish(run, "更新超时");
  assert.equal(run.status, "partial");
  assert.equal(run.datasets[1].error, "更新超时");
  assert.equal(run.datasets[1].current_count, null);
});
test("failed reporting persists for retry and acknowledged runs are not resent", async (t) => {
  let calls = 0;
  const { h, dir } = setup(t, {
    url: "https://console.example/api/internal/l0-updates",
    token: "test-token",
    fetchImpl: async (_url, opts) => {
      calls++;
      assert.equal(opts.headers.Authorization, "Bearer test-token");
      assert.equal(opts.redirect, "error");
      if (calls === 1) throw Error("offline");
      return {
        ok: true,
        status: 201,
        json: async () => ({ run_id: JSON.parse(opts.body).run_id }),
      };
    },
  });
  const run = completed(h);
  await assert.rejects(h.flush(), /上报/);
  assert.ok(fs.existsSync(path.join(dir, run.run_id + ".json")));
  await h.flush();
  await h.flush();
  assert.equal(calls, 2);
});
test("HTTP failures remain retryable, successful replay acknowledges", async (t) => {
  let success = false;
  const { h } = setup(t, {
    url: "https://console.example/api/internal/l0-updates",
    token: "test-token",
    fetchImpl: async (_url, opts) => ({
      ok: success,
      status: success ? 200 : 401,
      json: async () => ({ run_id: JSON.parse(opts.body).run_id }),
    }),
  });
  completed(h);
  await assert.rejects(h.flush(), /401/);
  success = true;
  assert.equal((await h.flush()).sent, 1);
});
test("unconfigured reporting retains local history", async (t) => {
  const { h } = setup(t);
  completed(h);
  const result = await h.flush();
  assert.equal(result.enabled, false);
  assert.equal(result.pending, 1);
});
test("non-local plaintext reporting is rejected before credentials are sent", async (t) => {
  let called = false;
  const { h } = setup(t, {
    url: "http://console.example/api/internal/l0-updates",
    token: "test-token",
    fetchImpl: async () => {
      called = true;
      return { ok: true };
    },
  });
  completed(h);
  await assert.rejects(h.flush(), /HTTPS/);
  assert.equal(called, false);
});
test("running history is not reported as completed", async (t) => {
  const { h } = setup(t, {
    url: "http://127.0.0.1:8090/api/internal/l0-updates",
    token: "test-token",
    fetchImpl: async () => {
      throw Error("should not report running run");
    },
  });
  h.begin([{ name: "tor", previous_count: 3 }]);
  assert.equal((await h.flush()).sent, 0);
});

test("HTTP 200 without a matching receipt is not acknowledged", async (t) => {
  const { h, dir } = setup(t, {
    url: "https://console.example/api/internal/l0-updates",
    token: "test-token",
    fetchImpl: async () => ({
      ok: true,
      status: 200,
      json: async () => ({ message: "unrelated page" }),
    }),
  });
  const run = completed(h);
  await assert.rejects(h.flush(), /回执/);
  assert.equal(fs.existsSync(path.join(dir, run.run_id + ".sent")), false);
});

test("stale interrupted runs are recovered and reported with an explicit recovery marker", async (t) => {
  let uploaded;
  const { h, dir } = setup(t, {
    url: "https://console.example/api/internal/l0-updates",
    token: "test-token",
    fetchImpl: async (_u, opts) => {
      uploaded = JSON.parse(opts.body);
      return {
        ok: true,
        status: 201,
        json: async () => ({ run_id: uploaded.run_id }),
      };
    },
  });
  const run = h.begin([{ name: "tor", previous_count: 3 }]);
  run.started_at = new Date(Date.now() - 2 * 86400000).toISOString();
  h.save(run);
  await h.flush();
  assert.equal(uploaded.status, "failed");
  assert.equal(uploaded.recovered, true);
  assert.equal(uploaded.datasets[0].current_count, null);
  assert.match(uploaded.datasets[0].error, /中断/);
  assert.ok(fs.existsSync(path.join(dir, run.run_id + ".sent")));
});

test("a permanently rejected report cannot block subsequent valid reports", async (t) => {
  let calls = 0;
  const { h, dir } = setup(t, {
    url: "https://console.example/api/internal/l0-updates",
    token: "test-token",
    fetchImpl: async (_u, opts) => {
      calls++;
      return {
        ok: calls !== 1,
        status: calls === 1 ? 400 : 201,
        json: async () => ({ run_id: JSON.parse(opts.body).run_id }),
      };
    },
  });
  const bad = completed(h),
    good = completed(h);
  bad.started_at = "2026-01-01T00:00:00Z";
  h.save(bad);
  await assert.rejects(h.flush(), /拒绝/);
  assert.equal(calls, 2);
  assert.ok(fs.existsSync(path.join(dir, good.run_id + ".sent")));
  assert.ok(fs.existsSync(path.join(dir, bad.run_id + ".rejected")));
  await h.flush();
  assert.equal(calls, 2);
});
