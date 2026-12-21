import { afterEach, expect, it, vi } from "vitest";
import { api } from "./api";
afterEach(() => vi.unstubAllGlobals());
it("uses the authenticated same-origin API and reports server errors", async () => {
  const fetch = vi.fn().mockResolvedValue(
    new Response(JSON.stringify({ error: "未通过开户审核" }), {
      status: 403,
    }),
  );
  vi.stubGlobal("fetch", fetch);
  await expect(api("/sites", "POST", { name: "示例" })).rejects.toThrow(
    "未通过开户审核",
  );
  expect(fetch).toHaveBeenCalledWith(
    "/api/sites",
    expect.objectContaining({ method: "POST", credentials: "same-origin" }),
  );
});
it("does not silently accept an HTML login page as API success", async () => {
  vi.stubGlobal(
    "fetch",
    vi
      .fn()
      .mockResolvedValue(new Response("<html>error</html>", { status: 200 })),
  );
  await expect(api("/auth/me")).rejects.toThrow();
});
it("returns empty success for logout without trying to parse JSON", async () => {
  vi.stubGlobal(
    "fetch",
    vi.fn().mockResolvedValue(new Response(null, { status: 204 })),
  );
  await expect(api("/auth/logout", "POST")).resolves.toBeUndefined();
});
it("preserves failure status to distinguish session expiry from outages", async () => {
  vi.stubGlobal(
    "fetch",
    vi
      .fn()
      .mockResolvedValue(
        new Response(JSON.stringify({ error: "数据库操作失败" }), {
          status: 500,
        }),
      ),
  );
  await expect(api("/auth/me")).rejects.toMatchObject({ status: 500 });
});
