import { describe, it, expect } from "vitest";
import { renderToStaticMarkup } from "react-dom/server";
import { UpdateRun, writtenTotal } from "./DataUpdates";
import type { L0UpdateRun } from "./types";
const run: L0UpdateRun = {
  id: "1",
  run_id: "12345678-1234-4234-8234-123456789abc",
  source: "gateway-a",
  started_at: "2026-10-24T00:00:00Z",
  finished_at: "2026-10-24T00:01:00Z",
  received_at: "2026-10-24T00:02:00Z",
  status: "partial",
  datasets: [
    {
      name: "tor",
      status: "success",
      previous_count: 10,
      current_count: 12,
      updated_count: 12,
      error: "",
    },
    {
      name: "geo",
      status: "failed",
      previous_count: null,
      current_count: null,
      updated_count: 0,
      error: "下载超时",
    },
  ],
};
describe("数据更新记录", () => {
  it("写入条数表示全量发布条数，不误显示为净增量", () => {
    expect(writtenTotal(run)).toBe(12);
    const html = renderToStaticMarkup(<UpdateRun run={run} />);
    expect(html).toContain("部分失败");
    expect(html).toContain("gateway-a");
    expect(html).toContain("下载超时");
    expect(html).toContain("更新前条数");
    expect(html).toContain("实际写入");
    expect(html).toContain("—");
    expect(html).not.toContain("NaN");
  });
  it("错误信息只作为文本展示", () => {
    const changed = {
      ...run,
      datasets: [{ ...run.datasets[1], error: "<img src=x onerror=alert(1)>" }],
    };
    const html = renderToStaticMarkup(<UpdateRun run={changed} />);
    expect(html).toContain("&lt;img");
    expect(html).not.toContain("<img");
  });
});
