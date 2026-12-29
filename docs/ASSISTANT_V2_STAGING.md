# Trợ lý KPS V2.0 trên staging

## Trạng thái khi phát hành

AI tắt, danh sách thử trống. Không đổi quyền, dữ liệu mẫu, khóa API hoặc lịch báo cáo. Màn Trợ lý tại `/ai/assistant` và nút nổi vẫn cho phép người có quyền V1 tra cứu, hỏi tiếp và làm rõ bằng quy tắc nội bộ. Không thấy công tắc Hỗ trợ AI khi chưa được chọn. Không mở trợ lý trên production.

## Điều kiện thử sau khi duyệt danh sách

Chỉ thay đổi cấu hình dịch vụ API staging. Xác nhận dữ liệu thử, quyền sử dụng nhà cung cấp và ngân sách trước khi mở. Dùng ID tài khoản KPS dạng số dương, cách nhau bằng dấu phẩy, tối đa 10 ID mỗi biến. Danh sách sai định dạng, rỗng hoặc chứa dấu sao đều không cho phép truy cập. Không lưu ID thật vào kho mã.

| Cấu hình | Ý nghĩa |
|---|---|
| KPS_ASSISTANT_V2_ENABLED | Mặc định false. Chỉ đặt true sau khi duyệt và kiểm tra các danh sách |
| KPS_ASSISTANT_V2_USER_IDS | Danh sách thử bắt buộc, độc lập với danh sách V1 |
| KPS_ASSISTANT_V2_INTENT_IDS | Nhận diện câu chưa khớp quy tắc sau khi người dùng chủ động bật hỗ trợ AI |
| KPS_ASSISTANT_V2_MEETING_IDS | Nháp giao ban cho Chủ sở hữu, Quản trị viên hoặc Trợ lý Giám đốc có tiến độ toàn công ty |
| KPS_ASSISTANT_V2_TASK_IDS | Nháp việc cá nhân cho Quản trị viên, Trợ lý Giám đốc, Nhân viên kinh doanh, Quản lý nhân sự, Quản lý phòng hoặc Nhân viên văn phòng có quyền nguồn. Chủ sở hữu kiêm nhiệm vẫn miễn |
| KPS_ASSISTANT_V2_REMINDER_IDS | Nhắc hẹn cho Quản lý hoặc Nhân viên kinh doanh, chỉ từ lịch khách bản thân phụ trách |
| KPS_ASSISTANT_AI_MONTHLY_USD | Mặc định và tối đa 2 USD riêng cho chat, có thể giảm |
| KPS_ASSISTANT_AI_TOTAL_MONTHLY_USD | Nếu có trần tổng, đặt bằng ngân sách tổng đã được duyệt. Trừ phần dành cho báo cáo trước khi tính hạn mức chat |

Không thêm quyền trợ lý chỉ vì tài khoản nằm trong danh sách. Nhân sự, quản lý phòng và văn phòng chưa có quyền V1 mặc định. Không dùng nguồn Spa hoặc Facebook. Cần phiên đăng nhập Nội bộ và quyền tại từng nguồn. Kiểm tra cấp phép model của dự án OpenAI trước khi mở với người thật. Ưu tiên 3 người thử trước khi xét mở đủ 10.

## Kiểm tra chức năng

1. Khi tắt AI, mở trợ lý bằng tài khoản V1 và kiểm tra các thẻ cùng bộ lọc. Câu chưa hiểu chỉ hiện gợi ý, không gửi câu tự do sang API. Tài khoản ngoài nhóm thử không nhận trường `ai` trong menu. API V2 từ chối truy cập.
2. Khi được bật, thử từ chối hỗ trợ AI trước. Sau đó chủ động chọn Hỗ trợ AI. Các câu khớp V1 không phát sinh phí. Chỉ khi cần phân loại, máy chủ biến câu hỏi thành tập nhãn nghiệp vụ định sẵn và bộ lọc tối thiểu. GPT-6 Luna chỉ được đề xuất mục tra cứu và kỳ trong danh sách hợp lệ. Máy chủ đọc lại dữ liệu nguồn theo phiên hiện tại.
3. Chọn nháp trên thẻ đủ điều kiện. Dữ liệu ra ngoài chỉ gồm các dòng trong bản xem trước cùng hướng dẫn và mẫu câu cố định. Nháp giao ban cần ngày làm việc, chưa đến giờ khóa và ít nhất hai người thuộc diện báo cáo. Nháp tiến độ nhận tối đa 15 việc cá nhân đang mở, theo trạng thái và hạn tương đối. Nhắc hẹn chỉ gửi mục đích và giọng văn.
4. Xác nhận tạo. GPT-6.1 Terra chọn các câu hợp lệ, KPS điền số đã đối chiếu. Không cho nhập trường tùy ý vào dữ liệu gửi AI. Hủy trước xác nhận không gọi Terra. Không ghi, nộp báo cáo hay gửi cho khách. Khi sao chép, kiểm tra lại quyền và phiên bản nguồn. Đổi người phụ trách hoặc thay đổi tổng trước khi xác nhận phải chặn nháp cũ.
5. Kiểm tra Quản trị viên có quyền chi phí tại Chi phí AI → Trợ lý KPS. Xem riêng số tiền đã dùng và đang giữ, không hiển thị câu hỏi hay bản nháp. Cảnh báo trên màn hình và nhật ký tại 70%, dừng nháp mới tại 90%, ngừng gọi khi không đủ quỹ. Hạn mức 10 lượt AI mỗi tài khoản mỗi ngày theo giờ Việt Nam, trong đó tối đa 3 lượt nháp. Kỳ tiền tính theo UTC.
6. Khi chuyển tab, hết phiên 15 phút hoặc mất quyền, kiểm tra nguồn trước khi tiếp tục. Mã xác nhận nháp dùng một lần, gắn người và phiên. Cache chỉ lưu bộ chọn đã mã hóa, dấu kiểm tra và thời hạn. Không lưu hội thoại hay phản hồi AI vào bảng báo cáo. Tham số lưu phản hồi của OpenAI tắt. Việc xử lý dữ liệu tại nhà cung cấp vẫn phụ thuộc chính sách dự án.

## Dừng thử và đối soát

Đặt KPS_ASSISTANT_V2_ENABLED=false trên dịch vụ staging và triển khai lại. Có thể xóa riêng một danh sách mẫu hoặc loại tài khoản khỏi nhóm thử. Không cần migration. Xác nhận GET menu không còn phần AI và các đường dẫn intent, preview, draft, verify đã bị chặn. Giữ V1 nếu nguồn vẫn an toàn.

Quỹ chat dùng kỳ riêng `openai-assistant`. Các bản ghi sử dụng chỉ ghi metadata, nhà cung cấp, token, phí và trạng thái. Khi chưa xác định phí của một yêu cầu, giữ chỗ, không tự gọi lại. Đối chiếu số liệu nhà cung cấp trước khi quyết toán. Không chỉnh quỹ báo cáo. Dừng mở rộng nếu có sai quyền, sai số liệu, lộ thông tin hoặc ghi dữ liệu ngoài ý muốn.

## Kiểm thử

- PHPUnit với cơ sở dữ liệu test độc lập cho AssistantTest, AssistantPilotTest, AssistantDraftTest, AssistantAiTest và các kiểm thử cổng AI, chi phí hiện có.
- Bộ kiểm thử định tuyến trong tests/assistant.test.mjs dùng menu giả lập cho tám vai trò. Điểm định tuyến không đo chất lượng model thật.
- Playwright trong website-leads-ui.spec.ts kiểm tra V1, V2, xem trước, đồng ý và thu hồi quyền sao chép với API mô phỏng. Không dùng tài khoản staging thật trong kiểm thử tự động.
- Trước khi mở rộng, đo riêng chất lượng 30 bản nháp và thời gian thao tác với 10 người dùng. Phát hành production cần quyết định riêng.
