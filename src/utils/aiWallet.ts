const walletFormatter = new Intl.NumberFormat("vi-VN", {
  minimumFractionDigits: 2,
  maximumFractionDigits: 2,
});
export const aiWalletAmount = (micros: number) =>
  walletFormatter.format(micros / 1_000_000);
export const aiWalletMoney = (micros: number) =>
  aiWalletAmount(micros) + " USD";

/** Decimal text is converted once to integer microUSD; no floating-point input arithmetic. */
export function aiWalletMicros(text: string): number | null {
  const clean = text.trim().replace(",", ".");
  if (!/^-?\d{1,7}(?:\.\d{1,6})?$/.test(clean)) return null;
  const sign = clean.startsWith("-") ? -1 : 1;
  const [whole, fraction = ""] = clean.replace("-", "").split(".");
  return sign * (Number(whole) * 1_000_000 + Number(fraction.padEnd(6, "0")));
}

export const aiWalletWhen = (value: string) =>
  new Intl.DateTimeFormat("vi-VN", {
    dateStyle: "short",
    timeStyle: "short",
    timeZone: "Asia/Ho_Chi_Minh",
  }).format(new Date(value));
