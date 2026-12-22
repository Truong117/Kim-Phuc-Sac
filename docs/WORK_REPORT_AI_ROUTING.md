# Cấu hình Luna, Terra và Sol cho báo cáo KPS

Áp dụng cho backend, worker và lịch tổng hợp công việc. Không cần migration hay khóa API mới nếu dự án OpenAI của khóa hiện có được phép dùng cả ba model và gọi Responses API.

## Bật trên Render

1. Chờ các lượt tổng hợp đang xử lý hoàn tất. Triển khai cùng bản mã cho web, worker và scheduler. Với chế độ `embedded` mặc định, chỉ cần chỉnh backend web.
2. Trong **Environment** của backend, thêm hoặc sửa hai biến sau. Đồng bộ cho worker và scheduler nếu chạy dịch vụ riêng. Chọn **Save and deploy**. Backend tự chạy `php artisan config:cache` khi khởi động.

```dotenv
WORK_REPORT_AI_ROUTING_ENABLED=true
WORK_REPORT_AI_USE_DAILY_DOCUMENTS=true
```

Biến thứ nhất bật chọn model theo kỳ và tách bước đề xuất ngày. Biến thứ hai yêu cầu tài liệu Luna đã hoàn thành và khớp nguồn cho mọi báo cáo đã khóa. Nếu báo cáo cũ chưa đủ tài liệu, mở mục nguồn ngày để xử lý phần thiếu trước khi bật biến thứ hai. Lịch tự động chờ nguồn, còn thao tác thủ công sẽ báo thiếu tài liệu. Có thể bật riêng biến thứ nhất để đổi model trước, giữ nguyên cách lấy nguồn hiện hành.

## Giá trị mặc định khi bật

| Công việc | Model | Biến ghi đè tùy chọn |
|---|---|---|
| Chuẩn hóa từng báo cáo nhân viên | `gpt-6-luna` | Cố định trong `daily_report_ai.php` |
| Phân tích nhân viên, lô và tổng hợp công ty trong một ngày | `gpt-6.1-terra` | `WORK_REPORT_AI_DAILY_MODEL` |
| Đề xuất quản lý cho báo cáo ngày đã tổng hợp đầy đủ | `gpt-6.2-sol` | `WORK_REPORT_AI_MANAGEMENT_MODEL` |
| Báo cáo 7 ngày và đề xuất | `gpt-6.2-sol` | `WORK_REPORT_AI_WEEKLY_MODEL` |
| Báo cáo tháng và kỳ nhiều ngày khác, gồm đề xuất | `gpt-6.2-sol` | `WORK_REPORT_AI_MONTHLY_MODEL` |

Các biến ghi đè của tổng hợp hỗ trợ hai model trong bảng giá của `backend/config/work_report_ai.php`. KPS từ chối lượt mới nếu không có đơn giá hợp lệ cho model được chọn. Khi model đề xuất ngày trùng model tổng hợp ngày, cả hai phần được tạo trong cùng lượt. Kỳ nhiều ngày luôn tạo đề xuất ngay trong phần tổng hợp.

Giữ nguyên `OPENAI_API_KEY`, `KPS_AI_MODEL`, `WORK_REPORT_AI_MODEL`, hai đơn giá tổng hợp cũ và hạn mức. Các biến tổng hợp cũ vẫn dùng được khi tắt phân model. Không đặt thêm khóa theo model. Không đổi cấu hình Weekly Planning hay Facebook.

## Kiểm tra trước khi dùng thật

- Với hệ thống đã chạy Luna, giữ `DAILY_REPORT_AI_ENABLED=true`, `DAILY_REPORT_AI_DRIVER=openai` và kiểm tra `DAILY_REPORT_AI_INPUT_USD_PER_MILLION_TOKENS=0.1`, `DAILY_REPORT_AI_OUTPUT_USD_PER_MILLION_TOKENS=0.5`. Giữ ngân sách tháng dương như hiện tại. Luồng tổng hợp cần `WORK_REPORT_AI_ENABLED=true` và `WORK_REPORT_AI_DRIVER=openai`.
- Kiểm tra quyền model và quyền gửi yêu cầu Responses của khóa hiện có trong [dự án OpenAI](https://help.openai.com/en/articles/9186755-managing-projects-in-the-api-platform). Không đưa khóa vào Git, nhật ký hay ảnh chụp.
- Dùng kỳ nhỏ trên staging với nguồn thử và tắt gửi thư. Kiểm tra mục **Chi phí AI** và chi tiết kết quả. Chạy mới có thể phát sinh phí. Kỳ ngày có thêm một lần gọi Sol sau khi tổng hợp thành công. Báo cáo tuần và tháng dùng Sol trực tiếp trên dữ liệu theo kỳ, không lấy văn bản kết luận của Terra làm nguồn duy nhất.
- Nếu bước đề xuất lỗi, báo cáo ngày ở trạng thái một phần và không được gửi tự động. Khi lỗi có thể thử lại, chỉ đơn vị lỗi chạy lại. Hạn mức mỗi lượt bao gồm cả phần dự phòng cho Sol. Nếu gặp `AI_RUN_BUDGET_EXCEEDED`, kiểm tra số phần, trần token và dự phòng trước khi điều chỉnh hạn mức.
- Đơn giá ước tính Standard cho một triệu token đầu vào và đầu ra lần lượt là 1 và 5 USD cho Terra, 2 và 10 USD cho Sol. Các biến ghi đè giá được liệt kê trong [mẫu cấu hình](../backend/.env.example). Xem [bảng giá OpenAI](https://developers.openai.com/api/docs/pricing). Nhật ký gateway ghi số token đầu vào, đọc và ghi cache nếu có. Chi phí trong ứng dụng vẫn là ước tính theo giá Standard, chưa đối soát phí cache hoặc hóa đơn.

## Quay lại cấu hình cũ

Đặt `WORK_REPORT_AI_ROUTING_ENABLED=false`, khôi phục giá trị trước đó của `WORK_REPORT_AI_USE_DAILY_DOCUMENTS` nếu đã đổi rồi deploy lại. Giữ bản mã mới cho đến khi mọi lượt đang chờ đã kết thúc. Lượt đã tạo giữ model và giá tại thời điểm tạo, kể cả khi thử lại. Lịch tự động có thể tổng hợp lại các kỳ còn mở khi cấu hình thay đổi. Không cần xóa báo cáo hay cache.

Tham khảo [cách lưu biến trên Render](https://render.com/docs/configure-environment-variables#in-the-render-dashboard).
