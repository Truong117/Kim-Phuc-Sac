# Reported sales totals

Revenue and sold quantities are calculated directly from authorized, locked employee reports for the exact inclusive day/week/month range. The calculation never trusts an AI-generated total, never invokes an AI provider, and does not alter saved snapshots, AI instructions, execution contracts, cache identities or budget settings.

## Reading and consistency

- Manager previews include `sales_metrics` for current locked sources and each employee. A saved analysis computes the same fields from its frozen snapshot. Historical results and Word exports therefore stay on the same source revision. The existing source-changed notice continues to identify later edits.
- Personal summary reads project only the signed-in user's authorized sources. They show current reported figures even before an AI analysis exists; a saved personal result uses its frozen sources. Company totals or other employees' quotes never enter the personal response.
- The new sales cards replace saved AI sales quantity chips and the old weekly-only revenue card when the new contract is available. Other work quantities and saved commentary remain available. Commentary is not the numerical source of truth.
- No migration, production SQL, backfill, new package, automatic generation or additional AI call is needed. Existing weekly fields remain for compatibility.

## Source convention

Clear examples include `Doanh thu hôm nay: 1.500.000 đồng; Đã bán 10 sp`, `Doanh thu từ đơn DH001: 500k` and `Bán 0,3 kg`. VND units support đồng/VND/VNĐ/đ/₫, k/nghìn/ngàn, tr/triệu and tỷ/tỉ. Legacy unambiguous bare revenue figures such as `1.500.000` are accepted. Product aliases `sp` and `sản phẩm` are normalized.

Money uses integer VND. Quantities use integer millionths and keep up to six decimal places. Addition and display do not use floating-point arithmetic. Limits and ambiguous numeric separators fail closed. An explicit zero differs from an absent number.

An explicit daily total supersedes its component order entries; conflicting day totals are not summed. A repeated source item is read once. A recognizable order code repeated across distinct items, people or dates blocks confirmation in the viewed scope rather than guessing attribution or whether it is a second payment. Different nonzero product units remain separate; bottles are never guessed as boxes or cartons. Quantities of orders, stock, gifts and completed work outputs are not treated as sold products. Unit prices are not multiplied into inferred revenue.

## Limits that remain visible

The source is what employees report, not a reconciled sales ledger. Reports without a figure are not zero, and the coverage count describes received locked reports rather than proving that all expected workdays or real transactions were reported. Missing, duplicated or false employee input cannot be corrected by arithmetic alone. Without an identifiable order code, the system cannot prove that two separately reported transactions are the same real transaction.

Free text is accepted only when the number, unit and incremental scope are clear. Cumulative figures, other dates/scopes, approximate values, foreign currency, negative figures, cancellations/returns, conflicting or unreadable numbers require source review. The service does not infer cash collection, accounting recognition or net revenue from those words. It returns `needs_confirmation` and source links instead of an apparently final total; `not_reported` means no usable figure was stated. Users can inspect/correct the original report through the existing authorized edit/amendment flow and create a new saved analysis only if needed.

Every value is labeled as reported revenue/sold quantity. `source_report_count / report_count`, issue reasons and source references are returned alongside it. Mixed-unit breakdowns are explicitly labeled as not added together. These boundaries are intentional; the feature does not claim unrestricted semantic understanding of arbitrary text.

## Employee report examples

`doanh số 4.800.000 (2 dưỡng sáng, 2 B5, tặng 1 dưỡng sáng và 3 miếng mặt nạ)` records 4,800,000 VND and four sold products. The gift segment is excluded; B5 remains a product name and never means a quantity of five.

`doanh số: 7.000.000 (khách M2: 4.500.000. kem đêm, kem ngày, mặt nạ, B5 và tặng 1 B5), (khách M5: 2.500.000. kem đêm, 1 dưỡng sáng và tặng 5 miếng mặt nạ)` records the declared 7,000,000 VND once. Customer amounts are detail, not additional revenue. Product names without quantities do not imply one item; quantity is `needs_confirmation` while revenue stays `confirmed`. Customer consultation references such as M2/M3/A06 are neither money nor sold quantities.
