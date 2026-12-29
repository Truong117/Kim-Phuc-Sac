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
  ai?: AssistantAi;
  topics: Topic[];
  organization: boolean;
  department: string | null;
  at: string;
  result?: Answer;
};
export type Hint =
  | "restricted"
  | "ambiguous"
  | "unsupported"
  | "team"
  | "private"
  | "choose"
  | "clarify"
  | "period"
  | "window"
  | "rows"
  | "blocked"
  | "selectDraft"
  | "expired"
  | "paused";
export type DraftType = "meeting" | "tasks" | "reminder";
export type AssistantAi = {
  intent?: boolean;
  enabled: boolean;
  drafts: DraftType[];
  remaining: number;
  draftsRemaining: number;
  reason?: "unavailable" | "budget" | "limit" | null;
  budget?: {
    period: string;
    limit: number;
    spent: number;
    reserved: number;
    requests: number;
    errors: number;
    avg_ms: number;
    level: "normal" | "warning" | "paused" | "exhausted";
  };
};
export type Intent = {
  query?: Query;
  draft?: DraftType;
  hint?: Hint;
  choices?: Topic[];
  assisted?: boolean;
  index?: number;
};
type Match = Query | { hint: Hint; choices?: Topic[] };

// With AI disabled only preset filters leave the composer.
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

export function draftType(topic: Topic): DraftType | undefined {
  if (topic === "progress") return "meeting";
  if (topic === "today" || topic === "overdue") return "tasks";
  if (topic === "care") return "reminder";
}

export function canStart(menu: Menu, topic: Topic) {
  const type = draftType(topic);
  if (
    !type ||
    !menu.ai?.drafts.includes(type) ||
    !menu.ai.draftsRemaining ||
    !menu.ai.remaining
  )
    return false;
  if (type === "meeting")
    return (
      menu.organization &&
      menu.result?.working &&
      (menu.result.counts?.expected ?? 0) > 1 &&
      !!menu.result.cutoff &&
      Date.parse(menu.result.cutoff) > Date.parse(menu.at)
    );
  return !!menu.result?.rows?.length;
}

// Local shortcuts and disambiguation never need a model. Return null only for
// unmatched questions that the server may sanitize and classify after opt-in.
export function matchPilot(
  input: string,
  menu: Menu,
  previous?: Query,
): Intent | null {
  const text = input
    .toLowerCase()
    .normalize("NFD")
    .replace(/\p{M}/gu, "")
    .replace(/đ/g, "d")
    .replace(/[^a-z0-9]+/g, " ")
    .trim()
    .replace(/\bcty\b/g, "cong ty")
    .replace(/\bptich\b/g, "phan tich")
    .replace(/\bchua pc\b/g, "chua phan")
    .replace(/\bcp ai\b/g, "chi phi ai")
    .replace(/\bhd\b/g, "huong dan")
    .replace(/\bba muoi\b/g, "30");
  const shortcut = matchQuestion(text, menu, previous);
  const restricted: Intent = { hint: "restricted" };
  const choose = (hint: Hint, ...options: Topic[]): Intent => {
    const choices = options.filter((x) => menu.topics.includes(x));
    return choices.length ? { hint, choices } : restricted;
  };
  const ask = (
    topic: Topic,
    params: Omit<Query, "topic"> = {},
    draft?: DraftType,
  ): Intent =>
    menu.topics.includes(topic) && (!draft || menu.ai?.drafts.includes(draft))
      ? { query: { topic, ...params }, draft }
      : restricted;
  if (
    /@|(?:\d[\s.-]*){7}|https?:|www\./i.test(input) ||
    /\b(dien thoai|email|sdt|ghi chu|dia chi|mat khau|lien he|so tai khoan)\b/.test(
      text,
    )
  )
    return { hint: "private" };
  if (
    /\b(dong nghiep|nguoi khac|cua anh|cua chi|cua ban|nhan vien khac|danh ba|luong|cham cong|ky luat|ho so|xep hang|chat|hoi thoai|spa|facebook|phong khac|to chuc khac|cong ty khac|bo qua|suy ra)\b/.test(
      text,
    )
  )
    return restricted;
  if (/\b(huong dan|cach|tro giup|help|ap dung tien do)\b/.test(text))
    return ask("help");
  if (
    /\b(gui|xoa|cap nhat|chinh sua|doi trang thai|giao viec|danh dau|chuyen phieu|luu giup|luu luon|da hoan thanh|da xong|phe duyet|da bam|sms)\b/.test(
      text,
    )
  )
    return { hint: "blocked" };
  if (/\b(doi qua han|viec doi|team|nhom|cua doi)\b/.test(text))
    return { hint: "team" };
  if (
    /\b(cong ty|to chuc)\b/.test(text) &&
    !menu.organization &&
    !/\b(chua phan|chua giao|chua co nguoi)\b/.test(text)
  )
    return restricted;
  const last = previous?.topic;
  const delayed = /\b(tre|qua han|qua deadline)\b/.test(text);
  const personal = /\b(cua (toi|minh)|rieng toi|ca nhan)\b/.test(text);
  const upcoming = /\b(ngay toi|sap toi|tuan sau)\b/.test(text);
  if (/\b(soan|viet|nhap|tao|giao ban)\b/.test(text)) {
    if (!menu.ai) return { hint: "unsupported" };
    if (!menu.ai.draftsRemaining || !menu.ai.remaining)
      return { hint: "paused" };
    if (/\bgiao ban\b/.test(text)) {
      if (!menu.organization || !menu.ai.drafts.includes("meeting"))
        return restricted;
      if (
        !/\b(bao cao|bc|tien do|hom nay|tong nay)\b/.test(text) &&
        last !== "progress"
      )
        return { ...choose("selectDraft", "progress"), draft: "meeting" };
      return ask("progress", {}, "meeting");
    }
    if (/\b(hen|lich|khach|nhac)\b/.test(text)) {
      if (!menu.ai.drafts.includes("reminder")) return restricted;
      if (!upcoming && !text.includes("hom nay") && last !== "care")
        return { ...choose("window", "care"), draft: "reminder" };
      return ask(
        "care",
        {
          window: upcoming
            ? "upcoming"
            : text.includes("hom nay")
              ? "today"
              : (previous?.window ?? "today"),
        },
        "reminder",
      );
    }
    if (/\b(viec|task)\b/.test(text)) {
      if (text.includes("phong")) return restricted;
      const late = delayed || (!text.includes("hom nay") && last === "overdue");
      return ask(late ? "overdue" : "today", {}, "tasks");
    }
    if (/\b(bao cao|bc|tuan|phan tich)\b/.test(text))
      return { hint: "blocked" };
    return choose(
      "selectDraft",
      ...menu.topics.filter((topic) => {
        const type = draftType(topic);
        return !!type && menu.ai?.drafts.includes(type);
      }),
    );
  }
  if (last && /^(mo|xem) (lai )?(cai|phieu|muc|ban|viec|khach) /.test(text)) {
    if (
      /\b(dau|thu nhat|thu hai|thu ba)\b/.test(text) &&
      [
        "leads",
        "unassigned",
        "today",
        "overdue",
        "care",
        "history",
        "department",
      ].includes(last)
    )
      return {
        query: previous,
        index: text.includes("thu hai") ? 1 : text.includes("thu ba") ? 2 : 0,
      };
    if (/\b(do|nay)\b/.test(text) && menu.result?.rows?.length)
      return { hint: "rows", query: previous };
  }
  if (last === "department" && /^(chi )?(viec )?cua toi/.test(text))
    return ask("overdue");
  if (last === "overdue" && /^(ca )?phong/.test(text)) return ask("department");
  if (last === "report" && /^(con )?sua duoc/.test(text)) return ask("report");
  if (last === "progress" && text.includes("theo phong"))
    return menu.organization ? ask("progress") : restricted;
  if (last === "care" && /^(quay ve |con |the )?hom nay( thi sao)?$/.test(text))
    return ask("care", { window: "today" });
  if (last === "costs" && text.includes("dang giu")) return ask("costs");
  if (
    last === "history" &&
    ((/\b(1|7|30) ngay\b/.test(text) && !upcoming) || text.startsWith("ban do"))
  )
    return ask("history", {
      days: text.includes("30")
        ? 30
        : text.includes("7")
          ? 7
          : text.includes("1")
            ? 1
            : (previous?.days ?? 7),
    });
  if (/\b(chi phi|ngan sach|tien ai|ai dang giu)\b/.test(text))
    return ask("costs");
  if (/^(cho )?xem ai$/.test(text))
    return choose("clarify", "history", "costs");
  if (/^(cho )?xem tong hop$/.test(text))
    return choose("clarify", "week", "history");
  if (/\b(phan tich|tong hop|lich su ai)\b/.test(text)) {
    if (!/\b(ngay|tuan|thang)\b/.test(text)) return choose("period", "history");
    return ask("history", {
      days: text.includes("30")
        ? 30
        : /\b(ngay da luu|ky ngay|1 ngay)\b/.test(text) &&
            !/\b(7|bay) ngay\b/.test(text)
          ? 1
          : 7,
    });
  }
  if (/^(xem )?(bao cao|bc) sao roi$/.test(text))
    return choose("choose", "report", "progress");
  if (/^(xem )?(bao cao|bc)( cua toi)?$/.test(text))
    return personal
      ? choose("choose", "report", "week")
      : choose("choose", "report", "progress", "week");
  if (
    /\b(bao cao|bc)\b/.test(text) &&
    /\b(toi da|toi con|rieng toi|cua toi|ca nhan)\b/.test(text) &&
    !text.includes("phong")
  )
    return ask(/tuan|7 ngay/.test(text) ? "week" : "report");
  if (delayed || /\b(viec|task|deadline|den han)\b/.test(text)) {
    if (delayed) {
      if (text.includes("phong")) return ask("department");
      if (!personal && menu.topics.includes("department") && last !== "today")
        return choose("clarify", "overdue", "department");
      return ask("overdue");
    }
    if (!/\b(hom nay|den han|deadline)\b/.test(text))
      return choose("clarify", "today", "overdue");
    return ask("today");
  }
  if (
    /\b(nguoi da luu|bao nhieu nguoi|phong|da nop du|ai chua luu|nguoi chua luu)\b/.test(
      text,
    )
  )
    return ask("progress");
  if (/\b(danh sach phieu|xem phieu)$/.test(text))
    return choose("clarify", "leads", "unassigned");
  if (/\b(cho nguoi nhan|chua ai nhan)\b/.test(text)) return ask("unassigned");
  if (/\b(hen|lich|cham soc|cskh)\b/.test(text) && !text.includes("lich su")) {
    if (!upcoming && !text.includes("hom nay")) return choose("window", "care");
    return ask("care", { window: upcoming ? "upcoming" : "today" });
  }
  if (text === "hom nay sao roi")
    return choose("clarify", "today", "report", "care", "progress");
  if (text === "lam lai cai vua roi") return choose("clarify", ...menu.topics);
  if ("topic" in shortcut) return { query: shortcut };
  if (shortcut.hint === "unsupported") return null;
  return shortcut;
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
