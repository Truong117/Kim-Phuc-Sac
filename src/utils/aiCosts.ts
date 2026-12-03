export const aiCostMoney = (micros: number) =>
  new Intl.NumberFormat("vi-VN", {
    style: "currency",
    currency: "USD",
    minimumFractionDigits: 4,
    maximumFractionDigits: 6,
  }).format(micros / 1_000_000);
export const aiCostNumber = (value: number) =>
  new Intl.NumberFormat("vi-VN").format(value);
