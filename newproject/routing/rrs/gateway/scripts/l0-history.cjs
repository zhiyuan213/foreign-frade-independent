"use strict";
const fs = require("node:fs");
const path = require("node:path");
const zlib = require("node:zlib");
const { randomUUID } = require("node:crypto");

function countEntries(file) {
  try {
    const raw = fs.readFileSync(file);
    const text = (file.endsWith(".gz") ? zlib.gunzipSync(raw) : raw).toString(
      "utf8",
    );
    return text.split(/\r?\n/).filter((line) => {
      const s = line.trim();
      return s && !s.startsWith("#") && !s.startsWith(";");
    }).length;
  } catch {
    return null;
  }
}

function createHistory({
  dir,
  source,
  url = "",
  token = "",
  fetchImpl = globalThis.fetch,
}) {
  if (
    typeof source !== "string" ||
    !source.trim() ||
    Buffer.byteLength(source) > 128 ||
    /[\r\n\0]/.test(source)
  ) {
    throw new Error("L0_SOURCE_ID 必须为1–128字节且不含控制字符");
  }
  function atomic(file, data) {
    fs.mkdirSync(dir, { recursive: true });
    const temp = path.join(dir, "." + randomUUID() + ".tmp");
    try {
      fs.writeFileSync(temp, data, { mode: 0o600 });
      fs.renameSync(temp, file);
    } finally {
      if (fs.existsSync(temp)) fs.unlinkSync(temp);
    }
  }
  function save(run) {
    atomic(
      path.join(dir, run.run_id + ".json"),
      JSON.stringify(run, null, 2) + "\n",
    );
  }
  function begin(datasets) {
    const run = {
      run_id: randomUUID(),
      source,
      started_at: new Date().toISOString(),
      finished_at: null,
      status: "running",
      datasets: datasets.map((d) => ({
        ...d,
        current_count: d.previous_count,
        updated_count: 0,
        status: "pending",
        error: "",
      })),
    };
    save(run);
    return run;
  }
  function finish(run, interrupted = "更新中断，未完成该数据集") {
    if (run.finished_at) return;
    for (const dataset of run.datasets) {
      if (dataset.status === "pending") {
        dataset.status = "failed";
        dataset.error = interrupted;
      }
    }
    const successes = run.datasets.filter((d) => d.status === "success").length;
    run.status =
      successes === run.datasets.length
        ? "success"
        : successes === 0
          ? "failed"
          : "partial";
    run.finished_at = new Date().toISOString();
    save(run);
  }
  async function flush() {
    fs.mkdirSync(dir, { recursive: true });
    const pending = [];
    let rejected = 0;
    const rejectFile = (name, reason) => {
      atomic(
        path.join(dir, name.replace(/\.json$/, ".rejected")),
        JSON.stringify({ at: new Date().toISOString(), reason }) + "\n",
      );
      rejected++;
    };
    for (const name of fs.readdirSync(dir)) {
      if (
        !/^[0-9a-f-]{36}\.json$/.test(name) ||
        [".sent", ".rejected"].some((suffix) =>
          fs.existsSync(path.join(dir, name.replace(/\.json$/, suffix))),
        )
      )
        continue;
      let run;
      try {
        run = JSON.parse(fs.readFileSync(path.join(dir, name), "utf8"));
        if (
          !run ||
          run.run_id + ".json" !== name ||
          !Array.isArray(run.datasets) ||
          !Number.isFinite(Date.parse(run.started_at))
        )
          throw new Error("invalid history");
      } catch {
        rejectFile(name, "本地历史文件损坏");
        continue;
      }
      // 更新器有6分钟看门狗；超过15分钟仍未结束的旧记录按中断恢复。
      // 不处理刚启动的批次，避免与其它正常执行中的更新竞争。
      if (
        !run.finished_at &&
        Date.now() - Date.parse(run.started_at) > 15 * 60 * 1000
      ) {
        run.recovered = true;
        for (const dataset of run.datasets) {
          if (dataset.status === "pending") dataset.current_count = null;
        }
        finish(run, "更新中断，恢复时无法确认该数据集是否完成");
      }
      if (run.finished_at && run.status !== "running")
        pending.push({ name, run });
    }
    pending.sort((a, b) => a.run.started_at.localeCompare(b.run.started_at));
    if (!url && !token)
      return { enabled: false, sent: 0, pending: pending.length };
    if (!url || !token)
      throw new Error("上报需要同时配置 L0_REPORT_URL 和 L0_REPORT_TOKEN");
    const target = new URL(url);
    if (
      target.protocol !== "https:" &&
      !(
        target.protocol === "http:" &&
        ["localhost", "127.0.0.1", "[::1]"].includes(target.hostname)
      )
    ) {
      throw new Error("上报地址必须使用 HTTPS（本机回环地址除外）");
    }
    if (target.username || target.password || target.search || target.hash)
      throw new Error("上报地址不能含凭据、查询参数或片段");
    let sent = 0;
    const deadline = Date.now() + 30000;
    for (const { name, run } of pending.slice(0, 50)) {
      if (Date.now() >= deadline) break;
      let response;
      try {
        response = await fetchImpl(target.href, {
          method: "POST",
          redirect: "error",
          signal: AbortSignal.timeout(10000),
          headers: {
            "Content-Type": "application/json",
            Authorization: `Bearer ${token}`,
          },
          body: JSON.stringify(run),
        });
      } catch {
        throw new Error("更新记录上报失败或超时，本地记录保留待补报");
      }
      // 错误正文不写入日志；成功时校验批次回执。
      if (!response.ok) {
        if (response.body) await response.body.cancel();
        if (
          response.status === 400 ||
          response.status === 409 ||
          response.status === 413
        ) {
          rejectFile(
            name,
            `平台拒绝（HTTP ${response.status}），请检查记录后删除此标记再补报`,
          );
          continue;
        }
        throw new Error(
          `更新记录上报失败（HTTP ${response.status}），本地记录保留待补报`,
        );
      }
      let receipt;
      try {
        receipt = await response.json();
      } catch {
        throw new Error("上报回执格式无效，本地记录保留待补报");
      }
      if (!receipt || receipt.run_id !== run.run_id)
        throw new Error("上报回执批次不匹配，本地记录保留待补报");
      atomic(
        path.join(dir, name.replace(/\.json$/, ".sent")),
        new Date().toISOString() + "\n",
      );
      sent++;
    }
    if (rejected)
      throw new Error(
        `有${rejected}条历史记录被拒绝，已隔离为 .rejected；其余成功上报${sent}条`,
      );
    return { enabled: true, sent, pending: pending.length - sent };
  }
  return { begin, save, finish, flush };
}
module.exports = { createHistory, countEntries };
