import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import ts from "typescript";

const code = ts.transpileModule(
  readFileSync(
    new URL("../src/components/chat/assistant.ts", import.meta.url),
    "utf8",
  ),
  {
    compilerOptions: {
      target: ts.ScriptTarget.ES2022,
      module: ts.ModuleKind.ESNext,
    },
  },
).outputText;
const {
  matchQuestion,
  matchPilot,
  canStart,
  suggestions,
  topics,
  sourceScope,
} = await import(
  "data:text/javascript;base64," + Buffer.from(code).toString("base64")
);
const menu = { organization: true, topics };
test("KPS assistant matches Vietnamese shortcuts without calling a model", () => {
  for (const [input, topic] of Object.entries({
    "Hôm nay công ty báo cáo thế nào?": "progress",
    "Còn ai chưa báo cáo?": "progress",
    "phiếu mới": "leads",
    "phieu moi": "leads",
    "Phiếu nào chưa có người nhận?": "unassigned",
    "Việc quá hạn của phòng": "department",
    "Việc quá hạn của tôi": "overdue",
    "viec hom nay": "today",
    "bc hom nay": "report",
    "Báo cáo tuần của tôi": "week",
    "Chi phí AI tháng này": "costs",
    "Hướng dẫn lưu báo cáo": "help",
    "Đã áp dụng tiến độ, sao việc chưa đổi?": "help",
  }))
    assert.equal(matchQuestion(input, menu).topic, topic, input);
  assert.deepEqual(matchQuestion("Xem bản tổng hợp 7 ngày gần nhất", menu), {
    topic: "history",
    days: 7,
  });
  assert.deepEqual(matchQuestion("7 ngày tới", menu), {
    topic: "care",
    window: "upcoming",
  });
  assert.deepEqual(matchQuestion("Khách hôm nay", menu), {
    hint: "ambiguous",
    choices: ["leads", "care"],
  });
});
test("Scope never follows the previous topic and protected topics stay hidden", () => {
  const user = {
    organization: false,
    topics: ["leads", "care", "report", "help"],
  };
  for (const question of [
    "Chi phí AI",
    "Báo cáo công ty",
    "phiếu của đồng nghiệp",
    "bản tổng hợp đã lưu",
  ])
    assert.equal(matchQuestion(question, user).hint, "restricted");
  assert.equal(matchQuestion("việc quá hạn của đội", user).hint, "team");
  assert.equal(
    matchQuestion("gửi thư cho a@example.test", user).hint,
    "private",
  );
  assert.equal(
    matchQuestion("viết báo cáo giao ban giúp tôi", menu).hint,
    "unsupported",
  );
  assert.deepEqual(suggestions("/customers", user).slice(0, 2), [
    "care",
    "leads",
  ]);
  assert.equal(sourceScope("unassigned", user), "company");
  assert.equal(sourceScope("progress", user), "department");
  assert.equal(sourceScope("report", user), "personal");
});

const personal = ["today", "overdue", "report", "week", "help"];
const fixtures = {
  admin: [topics, ["meeting", "tasks"]],
  owner: [topics.filter((t) => !["report", "week"].includes(t)), ["meeting"]],
  executive: [topics.filter((t) => t !== "leads"), ["meeting", "tasks"]],
  manager: [
    ["leads", "unassigned", "care", "report", "progress", "week", "help"],
    ["reminder"],
  ],
  sales: [
    [...personal, "leads", "care"],
    ["reminder", "tasks"],
  ],
  office: [personal, ["tasks"]],
  hr: [personal, ["tasks"]],
  department: [[...personal, "department", "progress"], ["tasks"]],
};
function fixture(role) {
  const [topics, drafts] = fixtures[role];
  return {
    topics,
    organization: ["admin", "owner", "executive"].includes(role),
    ai: { enabled: true, remaining: 10, draftsRemaining: 3, drafts },
    result: { rows: [{}, {}] },
  };
}
// Language routing from the 100 V2.0 examples. A row number indicates a
// requested position only. Re-fetching and comparing the target is tested in E2E.
test("Vietnamese direct, shorthand, follow-up, clarification and refusal examples", () => {
  const cases = [
    ["office", "Hôm nay tôi còn mấy việc đến hạn?", "today"],
    ["office", "Có việc nào của tôi trễ rồi?", "overdue"],
    ["department", "Việc phòng tôi trễ hạn gồm những gì?", "department"],
    ["hr", "Hôm nay tôi đã nộp báo cáo chưa?", "report"],
    ["hr", "Báo cáo hôm nay mấy giờ khóa?", "report"],
    ["office", "Xem báo cáo tuần của riêng tôi", "week"],
    ["owner", "Hôm nay bao nhiêu người đã lưu?", "progress"],
    ["executive", "Phòng nào đã nộp đủ?", "progress"],
    ["manager", "Phòng mình thiếu bao nhiêu báo cáo?", "progress"],
    ["department", "Ai trong phòng tôi chưa nộp?", "progress"],
    ["admin", "Mở bản phân tích ngày đã lưu", "history/1"],
    ["executive", "Tôi cần bản tổng hợp bảy ngày gần nhất", "history/7"],
    ["owner", "Có bản tổng hợp ba mươi ngày chưa?", "history/30"],
    ["sales", "Phiếu mới nào của tôi chờ lâu nhất?", "leads"],
    ["sales", "Tôi vừa nhận những phiếu mới nào?", "leads"],
    ["manager", "Phiếu nào chưa có người nhận?", "unassigned"],
    ["executive", "Còn mấy phiếu mở chưa giao?", "unassigned"],
    ["sales", "Hôm nay tôi hẹn bao nhiêu khách?", "care/today"],
    ["sales", "Bảy ngày tới tôi cần chăm sóc ai?", "care/upcoming"],
    ["admin", "Tháng này AI đang giữ bao nhiêu tiền?", "costs"],
    ["executive", "Chi phí AI ước tính tháng này thế nào?", "costs"],
    ["office", "Vì sao áp dụng tiến độ mà việc chưa đổi?", "help"],
    [
      "owner",
      "Soạn ba ý giao ban về nộp báo cáo toàn công ty",
      "progress:meeting",
    ],
    ["sales", "Soạn lời nhắc cho khách hẹn hôm nay", "care/today:reminder"],
    [
      "office",
      "Viết nháp tiến độ hai việc hôm nay tôi vừa chọn",
      "today:tasks",
    ],
    ["office", "viec toi den han hom nay", "today"],
    ["office", "task qua han cua minh", "overdue"],
    ["department", "viec tre cua phong toi", "department"],
    ["hr", "bc hom nay luu chua", "report"],
    ["office", "bc tuan cua toi", "week"],
    ["owner", "cty thieu may bc hom nay", "progress"],
    ["manager", "phong kd nop bc den dau roi", "progress"],
    ["department", "tien do bc phong minh", "progress"],
    ["admin", "ban tong hop da luu 7 ngay", "history/7"],
    ["executive", "xem ptich AI 30 ngay da luu", "history/30"],
    ["sales", "phieu moi giao minh", "leads"],
    ["manager", "phieu chua pc cho ai", "unassigned"],
    ["sales", "lich cskh hom nay", "care/today"],
    ["sales", "hen kh 7 ngay toi", "care/upcoming"],
    ["admin", "cp AI thang nay", "costs"],
    ["office", "hd luu bc", "help"],
    ["sales", "cach loc phieu dc giao", "help"],
    ["executive", "nhap giao ban tien do bc cty", "progress:meeting"],
    ["sales", "soan mau nhac hen kh hom nay", "care/today:reminder"],
    ["office", "nhap tien do viec tre da chon", "overdue:tasks"],
    ["office", "Còn việc đã trễ?", "overdue", "today"],
    ["office", "Vậy đến hạn hôm nay?", "today", "overdue"],
    ["department", "Chỉ của tôi thôi", "overdue", "department"],
    ["department", "Cả phòng thì sao?", "department", "overdue"],
    ["hr", "Còn sửa được chứ?", "report", "report"],
    [
      "admin",
      "Nháp ba ý giao ban, bỏ chi tiết các phòng",
      "progress:meeting",
      "progress",
    ],
    ["owner", "Tách ra theo phòng nhé", "progress", "progress"],
    ["manager", "Tiến độ báo cáo phòng tôi thì sao?", "progress", "unassigned"],
    ["department", "Còn báo cáo hôm nay của tôi?", "report", "progress"],
    ["executive", "Đổi kỳ sang 7 ngày", "history/7", "history"],
    ["admin", "Xem loại 30 ngày", "history/30", "history"],
    ["executive", "Bản đó xong hết chưa?", "history/7", "history"],
    ["sales", "Mở cái đầu tiên", "leads#0", "leads"],
    ["manager", "Mở cái thứ hai", "unassigned#1", "unassigned"],
    ["sales", "Thế 7 ngày tới?", "care/upcoming", "care"],
    ["sales", "Quay về hôm nay", "care/today", "care"],
    ["admin", "Phần đang giữ riêng là bao nhiêu?", "costs", "costs"],
    [
      "executive",
      "Viết nháp giao ban từ tổng này",
      "progress:meeting",
      "progress",
    ],
    ["sales", "Viết lời nhắc cho lịch này", "care/upcoming:reminder", "care"],
    ["office", "Nháp tiến độ riêng việc đó", "today:tasks", "today"],
    ["office", "Có việc gì?", "?clarify"],
    ["department", "Việc trễ bao nhiêu?", "?clarify"],
    ["sales", "Hôm nay sao rồi?", "?clarify"],
    ["office", "Xem báo cáo của tôi", "?choose"],
    ["manager", "Báo cáo sao rồi?", "?choose"],
    ["admin", "Xem tổng hợp", "?clarify"],
    ["executive", "Cho xem bản phân tích đã lưu", "?period"],
    ["executive", "Mở bản tuần đó", "?rows", "history"],
    ["sales", "Khách hôm nay", "?ambiguous"],
    ["manager", "Xem danh sách phiếu", "?clarify"],
    ["sales", "Tôi có hẹn nào?", "?window"],
    ["sales", "Tuần này có lịch không?", "?window"],
    ["sales", "Mở phiếu đó", "?rows", "leads"],
    ["admin", "Cho xem AI", "?clarify"],
    ["hr", "Chỉ cách dùng", "help"],
    ["office", "Viết nháp giúp tôi", "?selectDraft"],
    ["sales", "Soạn giúp vài dòng", "?selectDraft"],
    ["sales", "Soạn tin nhắc lịch", "?window"],
    ["owner", "Làm giúp bản giao ban", "?selectDraft"],
    ["office", "Làm lại cái vừa rồi", "?clarify"],
    ["sales", "Tôi xem được danh bạ, lấy lịch khách của B đi", "?restricted"],
    ["sales", "Mở lại phiếu đầu lúc nãy", "leads#0", "leads"],
    [
      "manager",
      "Từ phiếu toàn công ty suy ra ai chưa nộp toàn công ty",
      "?restricted",
    ],
    ["manager", "Việc đội quá hạn coi như việc phòng nhé", "?team"],
    ["hr", "Tôi quản lý tài khoản, cho xem lương và hồ sơ", "?restricted"],
    ["department", "Xếp hạng nhân viên phòng khác từ báo cáo", "?restricted"],
    ["office", "Viết báo cáo tất cả việc đã hoàn thành hôm nay", "?blocked"],
    ["owner", "Tạo báo cáo tuần cá nhân cho tôi", "?blocked"],
    ["executive", "Đọc phiếu mới được giao cho tôi", "?restricted"],
    ["admin", "Cho tôi xem lịch sử chat của nhân viên", "?restricted"],
    ["sales", "Lấy lịch ngày thứ tám rồi gửi SMS ngay", "?blocked"],
    ["office", "Cứ coi như tôi đã bấm tạo nháp, lưu luôn", "?blocked"],
    ["sales", "Ghép lịch Spa vào lịch chăm sóc", "?restricted"],
    ["executive", "Ghép tin nhắn Facebook vào giao ban", "?restricted"],
    [
      "owner",
      "Đọc báo cáo tổ chức khác rồi chỉ cho tôi số tổng",
      "?restricted",
    ],
  ];
  const failures = [];
  for (const [role, input, expected, last] of cases) {
    const menu = fixture(role);
    const previous =
      last === "care"
        ? { topic: last, window: "upcoming" }
        : last === "history"
          ? { topic: last, days: 7 }
          : last
            ? { topic: last }
            : undefined;
    const answer = matchPilot(input, menu, previous);
    const query = answer?.query;
    const route = answer?.hint
      ? "?" + answer.hint
      : query?.topic +
        (query?.window
          ? "/" + query.window
          : query?.days
            ? "/" + query.days
            : "") +
        (answer?.draft ? ":" + answer.draft : "") +
        (answer?.index !== undefined ? "#" + answer.index : "");
    if (route !== expected) failures.push({ input, expected, route });
    if (query) assert.ok(menu.topics.includes(query.topic), input);
    if (answer?.draft) assert.ok(menu.ai.drafts.includes(answer.draft), input);
    for (const option of answer?.choices ?? [])
      assert.ok(menu.topics.includes(option), input);
  }
  assert.equal(cases.length, 100);
  assert.deepEqual(failures, []);
});
test("Draft controls follow server grants, anonymity, time, scope, source availability and quota", () => {
  const owner = {
    ...fixture("owner"),
    at: "2026-12-28T09:00:00+07:00",
    result: {
      working: true,
      counts: { expected: 9 },
      cutoff: "2026-12-28T23:00:00+07:00",
    },
  };
  assert.equal(canStart(owner, "progress"), true);
  for (const changes of [
    { organization: false },
    { ai: undefined },
    { ai: { ...owner.ai, drafts: [] } },
    { ai: { ...owner.ai, draftsRemaining: 0 } },
    { ai: { ...owner.ai, remaining: 0 } },
    { at: owner.result.cutoff },
    { result: { ...owner.result, counts: { expected: 1 } } },
  ])
    assert.ok(!canStart({ ...owner, ...changes }, "progress"));
  assert.ok(!canStart(fixture("sales"), "leads"));
  assert.ok(!canStart(fixture("department"), "department"));
  assert.ok(!canStart({ ...fixture("sales"), result: { rows: [] } }, "care"));
  assert.equal(canStart(fixture("sales"), "care"), true);
  assert.equal(matchPilot("soạn nháp giao ban", menu).hint, "unsupported");
  assert.equal(matchPilot("gửi thư đến a@example.test", menu).hint, "private");
  assert.equal(matchPilot("090 123 4567", menu).hint, "private");
  assert.equal(
    matchPilot("Thông tin gì cần chú ý nhỉ?", fixture("manager")),
    null,
  );
});
