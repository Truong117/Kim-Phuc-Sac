/** Preserve every digit; the API sends fixed-point values as decimal strings. */
export function formatReportedSalesValue(value: string | null): string | null {
  if (value === null || !/^\d+(?:\.\d{1,6})?$/.test(value)) return null;
  const [whole, fraction] = value.split(".");
  const formatted = new Intl.NumberFormat("vi-VN").format(BigInt(whole));
  return fraction ? `${formatted},${fraction}` : formatted;
}

export const isReportedSalesMetric = (label: string): boolean =>
  /^(?:tổng\s+)?(?:doanh\s*(?:thu|số)|(?:số(?:\s*lượng)?\s*)?(?:sản phẩm|sp|hàng)\s+(?:đã\s+)?bán|(?:đã\s+)?bán\s+(?:được|ra|hàng|sản phẩm|sp)|tiêu thụ)/iu.test(
    label.trim(),
  );
