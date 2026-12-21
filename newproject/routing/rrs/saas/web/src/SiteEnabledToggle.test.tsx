import { describe, it, expect } from "vitest";
import { renderToStaticMarkup } from "react-dom/server";
import { SiteEnabledToggle } from "./SiteEnabledToggle";
describe("站点配置启停", () => {
  it("启用状态不宣称已线上生效", () => {
    const html = renderToStaticMarkup(
      <SiteEnabledToggle
        name="商店"
        enabled
        busy={false}
        disabled={false}
        onToggle={() => {}}
      />,
    );
    expect(html).toContain('role="switch"');
    expect(html).toContain('aria-checked="true"');
    expect(html).toContain("已启用");
    expect(html).toContain("尚未下发");
    expect(html).not.toContain("已生效");
  });
  it("保存中及无权限时禁用开关", () => {
    const html = renderToStaticMarkup(
      <SiteEnabledToggle
        name="商店"
        enabled={false}
        busy
        disabled={false}
        onToggle={() => {}}
      />,
    );
    expect(html).toContain('aria-checked="false"');
    expect(html).toContain("保存中…");
    expect(html).toContain('disabled=""');
    const locked = renderToStaticMarkup(
      <SiteEnabledToggle
        name="商店"
        enabled={false}
        busy={false}
        disabled
        onToggle={() => {}}
      />,
    );
    expect(locked).toContain("已停用");
    expect(locked).toContain('disabled=""');
  });
});
