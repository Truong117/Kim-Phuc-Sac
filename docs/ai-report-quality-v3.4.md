# Quy chuẩn tổng hợp báo cáo v3.4

Áp dụng cho lượt tổng hợp mới ở cả ngày, tuần và tháng/khoảng ngày. Hướng dẫn nằm tại `backend/app/Services/AI/WorkReportFocusedInstructions.php`; cấu trúc JSON vẫn là v3.2.

## Nội dung và số liệu

- Giữ đủ đầu việc, loại việc, kết quả riêng, mốc thay đổi, việc đang chờ và vướng mắc. Không đặt giới hạn số trang/số chữ mới. Chỉ giảm diễn giải trùng trong cùng bản; tổng kết công ty và bản cá nhân vẫn đọc độc lập.
- Phân biệt người thực hiện, bên đang chờ phản hồi và trạng thái: chờ kế toán không được đổi thành chờ đại lý; gửi hồ sơ không đồng nghĩa được duyệt.
- Nhận xét bổ sung ý nghĩa cho nhóm việc; đề xuất chỉ xuất hiện khi có hành động hoặc quyết định hữu ích. Bốn trường giải thích đề xuất được để rỗng khi không có thông tin riêng, cho cả ba kỳ. Hành động, kết quả mong đợi và căn cứ vẫn bắt buộc.
- `sales_metrics` do backend tính từ **snapshot đã chốt**. Phần nhân viên chỉ nhận số liệu của chính người đó; phần tổng kết nhận phạm vi công ty được phép. Khối gọn này không lặp nguyên văn nguồn.
- `sales_scope` đánh dấu đây là số của toàn kỳ/phạm vi đã chốt, độc lập với mức hoàn tất của AI. Các lô nhận cùng một bộ số; không cộng các bộ số giữa lô. `source_scope`, `employee_complete` và `missing_units` giới hạn riêng phần nhận xét công việc.
- Doanh thu và số lượng độc lập. Doanh thu 7.000.000 kèm các khoản 4.500.000 và 2.500.000 vẫn là 7.000.000 một lần; tên sản phẩm thiếu số lượng cần đối chiếu, không mặc định là 1 và không làm mất doanh thu đã chốt. Quà tặng không tính vào hàng bán.
- Số lượng công việc chỉ là số **ghi rõ** trong nguồn đã xử lý. Những lần báo cáo không ghi số lượng không phải 0. Web và Word giải thích lý do chưa thể cộng (lũy kế, chưa rõ phạm vi hoặc có thể chồng lấp) và chỉ tới báo cáo/đầu việc nguồn.

## Tương thích và chi phí

Tác vụ v3.3 đã chốt tiếp tục dùng đúng hướng dẫn cũ trong `WorkReportLegacyInstructions.php`, kiểm tra cả hash hướng dẫn/schema. Không tái sử dụng phần văn v3.3 thành v3.4. Kết quả cũ vẫn đọc/xuất được; GET không tạo tác vụ AI và không tự viết lại nội dung đã lưu.

Không đổi model, ngân sách, số lần thử, giới hạn đầu ra hoặc thêm vòng gọi AI tự rà soát. Khi thay đổi hướng dẫn, lượt mới dùng bộ nhớ đệm riêng; lần đầu có thể cần xử lý lại phần văn thay vì dùng kết quả phiên bản cũ. Không cần migration hoặc đổi biến môi trường.

Hướng dẫn cũ: 13.541 ký tự Unicode / 17.687 byte UTF-8. Hướng dẫn mới: 10.220 ký tự / 13.256 byte (giảm 24,53% số ký tự), có thêm khối số liệu gọn trong input. Đây **không phải tỷ lệ giảm token hoặc chi phí**: còn phụ thuộc tokenizer, dữ liệu, số lô, cache và đầu ra thực tế.

## Đánh giá trước khi phát hành rộng

Các kiểm thử tự động dùng provider mô phỏng/HTTP giả lập, kiểm tra phần mềm, quyền, phạm vi, cấu trúc, căn cứ và khả năng đọc/xuất; không chứng nhận chất lượng suy luận của model thật.

Sau khi người phụ trách duyệt PR và triển khai staging, đối chiếu lượt mới với hai báo cáo tuần mẫu và một kỳ ngày/tháng:

1. Đủ loại việc và kết quả riêng; không mất mốc chờ phản hồi hoặc đổi đối tượng.
2. Ít lặp giữa nhóm việc, nhận xét và đề xuất; không lấp các trường bằng câu chung chung.
3. Giữ doanh thu đã chốt khi số lượng chưa rõ; không cộng quà tặng, mã sản phẩm/khách hoặc lũy kế.
4. Có cả kết quả ghi số lượng và việc không ghi số lượng: không gọi phần đã đếm là toàn bộ kết quả.
5. Khi một phần AI lỗi, nhận xét báo thiếu phạm vi còn số bán hàng giữ đúng snapshot.
6. So sánh usage input/output/cache và chi phí với cùng nguồn/kỳ; chỉ kết luận tiết kiệm sau khi có số đo thật.

Tạo lại báo cáo là thao tác có thể phát sinh phí, do người quản lý chủ động thực hiện; triển khai không tự tạo lại lịch sử.
