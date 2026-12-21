// Date inputs are explicitly Shanghai time, independent of the browser timezone.
export function expiryInput(value: string | null): string {
  const date = value ? new Date(value) : new Date(Date.now() + 30 * 86400000);
  return new Date(date.getTime() + 8 * 3600000).toISOString().slice(0, 19);
}
export function expiryPayload(input: string, original: string | null): string {
  if (original && input === expiryInput(original)) return original;
  return new Date(input + "+08:00").toISOString();
}
