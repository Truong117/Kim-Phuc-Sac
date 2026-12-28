export const topics = [
  "today",
  "overdue",
  "department",
  "report",
  "week",
  "progress",
  "history",
  "leads",
  "unassigned",
  "care",
  "costs",
  "help",
] as const;
export type Topic = (typeof topics)[number];
export type Query = {
  topic: Topic;
  page?: number;
  window?: "today" | "upcoming";
  days?: 1 | 7 | 30;
};
export type Row = {
  label: string | null;
  detail?: string;
  status?: string;
  to?: string;
};
export type Answer = {
  total?: number;
  rows?: Row[];
  pages?: number;
  to?: string;
  state?: string;
  cutoff?: string;
  editable?: boolean;
  working?: boolean;
  counts?: { submitted: number; expected: number; missing: number };
  cost?: number;
  reserved?: number;
  missing?: number;
};
export type Menu = {
  topics: Topic[];
  organization: boolean;
  department: string | null;
  at: string;
  result?: Answer;
};
export type Hint =
  "restricted" | "ambiguous" | "unsupported" | "team" | "private" | "choose";
type Match = Query | { hint: Hint; choices?: Topic[] };

// Free text never leaves the composer. Only these preset filters are sent to the API.
export function matchQuestion(
  input: string,
  menu: Pick<Menu, "topics" | "organization">,
  previous?: Query,
): Match {
  const text = input
    .toLowerCase()
    .normalize("NFD")
    .replace(/\p{M}/gu, "")
    .replace(/đ/g, "d")
    .replace(/[^a-z0-9]+/g, " ")
    .trim();
  function allowed(topic: Topic, options: Omit<Query, "topic"> = {}): Match {
    return menu.topics.includes(topic)
      ? { topic, ...options }
      : { hint: "restricted" };
  }
  if (
    /@|(?:\d[\s.-]*){7}/.test(input) ||
    /\b(dien thoai|email|sdt|ghi chu|dia chi)\b/.test(text)
  )
    return { hint: "private" };
  if (
    /\b(huong dan|cach |tro giup|help|ap dung tien do|thieu quyen|khong co quyen|sao viec chua doi)/.test(
      text,
    )
  )
    return allowed("help");
  if (
    /\b(gui|xoa|viet|soan|tao|cap nhat|chinh sua|doi trang thai|giao viec|danh dau|chuyen phieu|luu giup)\b/.test(
      text,
    )
  )
    return { hint: "unsupported", choices: ["history", "help"] };
  if (
    /\b(dong nghiep|nguoi khac|cua anh|cua chi|cua ban|nhan vien khac)\b/.test(
      text,
    )
  )
    return { hint: "restricted" };
  if (/\b(chi phi|ngan sach|tien ai)\b/.test(text)) return allowed("costs");
  if (
    /\b(chua phan|chua co nguoi|khong co nguoi|chua giao|vo chu|chua nhan)\b/.test(
      text,
    )
  )
    return allowed("unassigned");
  if (
    /\b(hen|cham soc|cs kh|cskh|follow up|7 ngay toi|bay ngay toi)\b/.test(text)
  )
    return allowed("care", {
      window: /ngay toi|sap|tuan sau/.test(text) ? "upcoming" : "today",
    });
  if (/\b(phieu|tu van|lead|leads)\b/.test(text)) return allowed("leads");
  if (/\bkhach\b/.test(text))
    return { hint: "ambiguous", choices: ["leads", "care"] };
  if (/\b(qua han|tre han|qua deadline|tre deadline)\b/.test(text)) {
    if (/\b(doi|team|nhom)\b/.test(text)) return { hint: "team" };
    return allowed(/\bphong\b/.test(text) ? "department" : "overdue");
  }
  if (
    /\b(tong hop|phan tich|ban da luu|lich su ai|ky 30|ky 7|ky ngay)\b/.test(
      text,
    ) ||
    (previous?.topic === "history" && /^(1|7|30) ngay$/.test(text))
  )
    return allowed("history", {
      days: /\b30\b/.test(text)
        ? 30
        : /\b(1 ngay|hang ngay|ky ngay)\b/.test(text)
          ? 1
          : 7,
    });
  if (/\b(cong ty|toan bo|to chuc)\b/.test(text) && !menu.organization)
    return { hint: "restricted" };
  if (
    /\b(tien do|chua bao cao|chua nop|ai chua|cong ty|phong ban|bao cao phong|phong toi|da nop|bao cao cua phong)\b/.test(
      text,
    )
  )
    return allowed("progress");
  if (/\b(bao cao|bc|tuan cua toi)\b/.test(text)) {
    if (/tuan|7 ngay/.test(text)) return allowed("week");
    if (/^(bao cao|bc)$/.test(text))
      return { hint: "choose", choices: ["report", "week", "progress"] };
    return allowed("report");
  }
  if (/\b(viec|task|den han|deadline)\b/.test(text)) return allowed("today");
  return { hint: "unsupported" };
}

export function suggestions(path: string, menu: Menu, choices?: Topic[]) {
  const first: Topic[] = path.startsWith("/website-leads")
    ? ["unassigned", "leads", "care"]
    : path.startsWith("/customers")
      ? ["care", "leads", "unassigned"]
      : path.startsWith("/reports")
        ? ["report", "week", "progress"]
        : path.startsWith("/tasks")
          ? ["today", "overdue", "department"]
          : path.startsWith("/ai/insights")
            ? ["history", "week"]
            : [];
  const available = [...new Set(choices ?? [...first, ...menu.topics])].filter(
    (t) => menu.topics.includes(t),
  );
  return available.length ? available : menu.topics;
}

export function sourceScope(topic: Topic, menu: Menu) {
  if (topic === "department" || (topic === "progress" && !menu.organization))
    return "department";
  if (topic === "progress" || topic === "costs" || topic === "unassigned")
    return "company";
  if (topic === "history" || topic === "help") return "authorized";
  return "personal";
}
