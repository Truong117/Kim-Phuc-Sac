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
const { matchQuestion, suggestions, topics, sourceScope } = await import(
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
