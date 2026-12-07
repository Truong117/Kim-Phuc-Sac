# Nhắc báo cáo ngày trước giờ khóa

Mail nhắc riêng cho từng tài khoản KPS chưa lưu báo cáo ngày. Chức năng độc lập với tổng hợp AI, mail tổng hợp quản lý và đăng ký nhận tổng hợp tuần của cá nhân; không gọi model, không phát sinh token AI.

## Quy tắc gửi

- Dùng `REPORT_TIMEZONE` và `REPORT_CUTOFF_TIME` hiện có (mặc định `Asia/Ho_Chi_Minh`, `23:00`). Chỉ xét ngày hiện tại theo múi giờ báo cáo.
- Chỉ gửi trong khoảng **[giờ khóa − 1 tiếng, giờ khóa)**. Ví dụ khóa 23:00: sớm nhất 22:00, 23:00 trở đi tuyệt đối không bắt đầu gửi. Máy chủ thức lúc 22:45 vẫn được nhắc; thức lúc 23:05 thì bỏ qua, không gửi bù hôm sau.
- Người nhận có membership KPS đang hoạt động, mặc định, thuộc đối tượng báo cáo theo `ReportParticipationService` (OWNER được miễn), có email thật hợp lệ. Không gửi cho tài khoản đã ngừng hoạt động, tổ chức khác hoặc địa chỉ tạm như `.local`, `.test`, `example.com`.
- Bỏ qua ngày không phải ngày báo cáo và ngày nghỉ đang bật trong Cài đặt → Ngày lễ. Không thay đổi quyền báo cáo bù.
- Chỉ cần có `daily_reports` của đúng người, đúng tổ chức, đúng ngày là đã báo cáo. Không yêu cầu mọi đầu việc hoàn thành; bản nháp cục bộ chưa lưu không được tính. Báo cáo hôm trước hoặc của tổ chức khác không thay thế báo cáo hôm nay.
- Một người tối đa một **thư nhắc** mỗi ngày. Khóa UUID v5 cố định theo môi trường/tổ chức/người/ngày và unique key của `mail_messages` bảo vệ qua các lần tick trùng, khởi động lại hoặc đổi tài khoản gửi/email/cấu hình. Trạng thái cuối không được tự động đặt lại để gửi lần nữa.

## Hàng đợi và thời hạn

Tái sử dụng Gmail đã kết nối và `MailOutbox`; mỗi thư chỉ có một người nhận, không CC/BCC, không có nội dung báo cáo người khác. Loại `report_reminder` hiển thị trong Tích hợp → Mail nhưng không có nút dùng lại hay API compose để phát lại.

Kiểm tra điều kiện khi tạo thư, khi outbox nhận xử lý, và **sau làm mới token Gmail/MIME, ngay trước POST gửi thư**. Nếu người nhận vừa báo cáo, nghỉ, đổi email/quyền, cấu hình thay đổi hoặc đã tới giờ khóa, thư bị hủy. Batch cũng dừng khi giờ khóa đến giữa các người nhận.

`429` có thể thử lại bằng cùng bản ghi, theo giới hạn hiện có của outbox (tối đa 3 lần), nhưng vẫn phải còn trong cửa sổ gửi. Timeout/5xx/kết quả không rõ và tiến trình bị ngắt chuyển `unknown`, không tự gửi lại vì Gmail có thể đã nhận thư. `accepted` chỉ có nghĩa Gmail chấp nhận, không bảo đảm thư đã tới inbox hay đã đọc. Thời điểm Gmail giao thư nằm ngoài kiểm soát của KPS; KPS kiểm soát thời điểm bắt đầu yêu cầu gửi.

Tick chỉ xử lý tối đa 20 thư (trần cấu hình nội bộ 50); quét/hủy tối đa 100 thư chờ không còn hợp lệ mỗi lượt. Không xóa lịch sử. Khóa gửi được giữ trong DB chứ không phụ thuộc bộ nhớ của máy chủ. Không giữ transaction/row lock trong khi gọi Gmail.

## Kích hoạt sau khi merge/deploy

Không cần migration mới, không cần thêm package, không cần tạo key AI hay dịch vụ Render trả phí. Mặc định **tắt**, không tự gửi khi deploy PR này.

Backend cần có nền tảng Mail và lịch ngày nghỉ đã migrate; Gmail đã kết nối và các cấu hình `KPS_MAIL_*`, `KPS_GMAIL_*`, `FRONTEND_URL=https://...` hiện có đang hoạt động. Chọn ID tài khoản KPS OWNER/ADMIN/EXECUTIVE_ASSISTANT đang hoạt động có quyền dùng Mail để gửi:

```dotenv
REPORT_REMINDERS_ENABLED=true
REPORT_REMINDERS_SCHEDULER_MODE=embedded
REPORT_REMINDERS_ACTOR_USER_ID=<ID tài khoản gửi>
```

`embedded` chạy riêng trong container web hiện có, mỗi 60 giây sau khi lượt trước kết thúc, không bật các worker AI. Supervisor đọc effective Laravel config sau `config:cache`; chuyển tiếp SIGTERM, chờ lượt đang chạy dừng trước khi tắt web, và phát hiện loop chết. Có thể tắt bằng `REPORT_REMINDERS_ENABLED=false`; lưu cấu hình rồi deploy theo quy trình hiện tại. Không bật tính năng trên staging có email thật nếu chưa muốn gửi thử cho nhân viên.

Với Render Free, tiến trình không chạy khi container ngủ. Chức năng **không đánh thức hoặc giữ máy chủ luôn hoạt động**, không bảo đảm chính xác 22:00. Khi tỉnh lại, nó chỉ gửi nếu vẫn còn trước giờ khóa. Khi cần lịch luôn đúng giờ, cân nhắc hạ tầng chạy liên tục riêng sau này.

Nếu có scheduler bên ngoài: chọn `external`, chạy Laravel `schedule:run` mỗi phút; hoặc chọn `off` và tự gọi `php artisan report-reminders:tick`. Không chạy đồng thời hai scheduler nếu không cần (idempotency vẫn bảo vệ). Lệnh tick có thể gửi mail thật khi bật và đang trong cửa sổ; không dùng như lệnh kiểm tra chỉ đọc.

Xem trạng thái mà không gửi:

```sh
php artisan report-reminders:status
```

Lệnh chỉ đọc cấu hình và tối đa 30 bản ghi gần nhất của loại thư này; không gọi Gmail/AI. Lịch sử chi tiết cũng nằm trong Tích hợp → Mail.

## Gửi thử riêng một người ngay trên giao diện

Trong **Tích hợp → Mail**, bấm **Gửi thử mail nhắc báo cáo**, chọn đúng một tài khoản đang hoạt động có email thật, xem nội dung rồi bấm **Gửi thử ngay cho người đã chọn**. Tài khoản có quyền Mail hiện có (OWNER/ADMIN/EXECUTIVE_ASSISTANT) được dùng nút này; không mở quyền cho các vai trò khác.

Thư có nhãn **[GỬI THỬ]**, ghi rõ là mô phỏng và không xác nhận người nhận đang thiếu báo cáo. Có thể thử với chính mình, kể cả OWNER, người đã báo cáo, ngày nghỉ, trước/sau giờ khóa; không cần thay đổi giờ khóa, bật tổng hợp AI hoặc thêm biến môi trường. Vẫn cần kết nối Gmail và hai cờ gửi mail hiện có đang bật. Có thể dùng trên staging khi nhắc tự động đang tắt.

Mẫu xem trước do server tạo; dấu vân tay nội dung được kiểm tra trước khi tạo lượt. Client không được gửi nội dung, email ngoài KPS, CC/BCC hay danh sách nhiều người. Mỗi tài khoản gửi tạo tối đa một lượt thử mới trong 60 giây, có khóa DB chống vượt giới hạn khi chạy nhiều instance.

Loại thư riêng `report_reminder_test` dùng UUID của lượt thử, không chiếm khóa nhắc thật của nhân viên/ngày, không sửa báo cáo hoặc lịch nghỉ. Không gọi AI. Mail được thử gửi trong chính request HTTP nên không cần chờ scheduler hoặc worker. Nếu bị rate limit Gmail, giao diện chỉ thử lại đúng thư đang chờ khi người dùng yêu cầu; mọi lần thử vẫn tái kiểm tra quyền/email/kết nối và hết hạn sau 10 phút, kể cả sau refresh OAuth.

Lượt được lưu trước khi gửi trong sessionStorage theo người/tổ chức. Mất mạng hoặc tải lại trang: mở lại nút thử và bấm **Tải lại / kiểm tra kết quả**; chỉ đọc trạng thái, không tự gửi thêm. Nếu server chưa ghi nhận, thao tác gửi tiếp vẫn dùng đúng khóa cũ. Trạng thái unknown/sending không có nút tạo lượt mới hoặc tự retry. Nếu trình duyệt chặn lưu trữ, chặn gửi trước khi gọi API. Lịch sử Mail hiển thị tiêu đề thử và trạng thái, không cho phát lại qua compose.

Nút này kiểm tra mẫu mail và đường gửi Gmail đến người được chọn; kết quả không tự xác nhận cấu hình actor/scheduler hay quy tắc thiếu báo cáo của luồng tự động. Cửa sổ trước giờ khóa và các điều kiện của nhắc thật vẫn giữ nguyên.

API: GET `/api/integrations/mail/reminder-tests/preview` và GET `/api/integrations/mail/reminder-tests/{request_key}` chỉ đọc; POST `/api/integrations/mail/reminder-tests` gửi thử một người; POST `/api/integrations/mail/reminder-tests/{id}/process` chỉ xử lý lượt do chính người gọi tạo. Đọc trạng thái không gọi Gmail/AI.

## Nội dung thư mẫu

**[KPS] Nhắc báo cáo ngày 05/12/2026 trước 23:00**

Chào anh/chị,

NHẮC BÁO CÁO NGÀY 05/12/2026

Hệ thống chưa ghi nhận báo cáo công việc của anh/chị ngày 05/12/2026.

Vui lòng lưu báo cáo trước 23:00 ngày 05/12/2026 (múi giờ Asia/Ho_Chi_Minh). Bản nháp trên thiết bị chưa được tính là đã báo cáo.

Mở báo cáo hôm nay: `https://<FRONTEND_URL>/reports/new`

Nếu anh/chị vừa lưu báo cáo, vui lòng bỏ qua thư này. Thư chỉ nhắc việc nộp báo cáo, không yêu cầu tất cả công việc phải hoàn thành.

Kim Phục Sắc - Nội bộ

## Kiểm chứng

`DailyReportRemindersTest` dùng SQLite in-memory và fake HTTP, chặn mọi request ngoài dự kiến. Bao gồm hai biên thời gian, tỉnh trễ, chuyển ngày/múi giờ, người đã báo cáo, ngày nghỉ, đối tượng miễn/không hợp lệ, trùng tick, batch, đổi quyền/email/cấu hình, gửi CLI, cutoff hoặc báo cáo mới trong lúc refresh Gmail, retry và unknown. Bộ kiểm thử supervisor dùng executable giả, không chạy PHP/DB/provider thật.
