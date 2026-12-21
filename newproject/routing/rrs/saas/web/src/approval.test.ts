import { expect, it } from "vitest";
import { expiryInput, expiryPayload } from "./approval";
it("shows expiry in Shanghai local time without losing the current entitlement", () => {
  const original = "2027-03-04T03:04:05.123Z";
  expect(expiryInput(original)).toBe("2027-03-04T11:04:05");
  expect(expiryPayload(expiryInput(original), original)).toBe(original);
});
it("converts edited Shanghai time to UTC explicitly", () => {
  expect(expiryPayload("2027-03-04T23:59:59", null)).toBe(
    "2027-03-04T15:59:59.000Z",
  );
});
