import { useState } from "react";
import { ShieldCheck } from "lucide-react";
import { api } from "./api";
import { Notice, errorText } from "./common";
export function Verify({ token }: { token: string }) {
  const [message, setMessage] =
      useState("请确认验证此邮箱，链接仅可使用一次。"),
    [done, setDone] = useState(false),
    [busy, setBusy] = useState(false),
    [error, setError] = useState(false);
  async function verify() {
    setBusy(true);
    try {
      await api("/auth/verify", "POST", { token });
      setMessage("邮箱验证成功，可以登录并申请开户。");
      setDone(true);
      setError(false);
      history.replaceState(null, "", "/");
    } catch (e) {
      setMessage(errorText(e));
      setError(true);
    } finally {
      setBusy(false);
    }
  }
  return (
    <div className="verify">
      <ShieldCheck size={40} />
      <h1>邮箱验证</h1>
      <Notice error={error}>{message}</Notice>
      {!done ? (
        <button className="button primary" disabled={busy} onClick={verify}>
          {busy ? "验证中…" : "确认验证"}
        </button>
      ) : (
        <a className="button primary" href="/">
          前往登录
        </a>
      )}
    </div>
  );
}
