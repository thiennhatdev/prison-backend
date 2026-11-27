# API đặt hàng, gửi tiền lưu ký và SePay

## Cấu hình

Migration `2026_11_13_000000_create_commerce_tables.php` tạo các bảng mới, không sửa dữ liệu cũ.
Trong `.env`, điền:

```dotenv
SEPAY_BANK=MB
SEPAY_ACCOUNT_NUMBER=SO_TAI_KHOAN_NHAN
SEPAY_ACCOUNT_NAME="TEN CHU TAI KHOAN"
SEPAY_WEBHOOK_KEY=KHOA_BI_MAT_DU_DAI
PAYMENT_EXPIRES_MINUTES=30
```

Chạy `php artisan config:clear` sau khi đổi cấu hình. Không đưa khóa thật vào Git hoặc frontend.
Thiếu cấu hình, API tạo thanh toán trả 503 và không tạo đơn dở dang.

Trong SePay:

- Liên kết tài khoản nhận tiền tương ứng.
- Tạo webhook tiền vào, URL HTTPS công khai: `https://TEN_MIEN/api/webhooks/sepay`.
- Chọn xác thực **API Key**, nhập cùng khóa `SEPAY_WEBHOOK_KEY`, định dạng JSON.
- Gửi cả giao dịch không có mã để giữ lịch sử đối soát; không bật bỏ qua giao dịch thiếu mã.
- Có thể cấu hình hai tiền tố DH và LK để lấy trường `code`. Backend cũng tìm mã DH/LK kèm 6–20 ký tự trong `content` khi `code` trống hoặc không khớp; nhiều mã thanh toán hợp lệ trong cùng giao dịch được giữ lại để đối soát.
- Bật gửi lại khi HTTP status ngoài 2xx. Thành công trả 201 và `{"success":true}`. Khi lỗi lâu, kiểm tra nhật ký SePay và gửi lại webhook; chưa có tác vụ đồng bộ bù bằng API SePay.
- Với tài khoản VietinBank cá nhân, nội dung QR bắt đầu bằng `SEVQR` để SePay nhận biến động số dư; API trả `payment.transfer_content` là nội dung cần chuyển khoản. Mã `payment.code` vẫn dùng để ghép đơn.
- Bản này dùng tài khoản ngân hàng trực tiếp, không dùng tài khoản ảo/subAccount.

Tài liệu nguồn: https://docs.sepay.vn/tich-hop-webhooks.html

## Xác thực và quyền

`GET /api/prisoners` yêu cầu đăng nhập (role `CUSTOMER`, `GATE` hoặc `NEW`) và chỉ trả `id`, `username`, `prisoner_code`, `prisoner_sex`, `is_allow_visit`, `to`; không trả số điện thoại, địa chỉ, ngày sinh.

API frontend dùng `Authorization: Bearer TOKEN`, `Accept: application/json`.
Chỉ tài khoản có role `NEW` đang hoạt động được truy cập các API sản phẩm, đơn hàng, lưu ký và thanh toán bên dưới. Quản trị viên có thể gán role `NEW` trong mục User của admin. Khi tạo đơn/gửi tiền, số điện thoại phải có trong `phones` của đúng phạm nhân đã được xuất bản; chuẩn hóa đầu 84 thành 0.
Danh sách/chi tiết đơn, lưu ký, thanh toán chỉ trả bản ghi của tài khoản hiện tại.
Webhook không dùng token thân nhân, dùng `Authorization: Apikey KHOA_BI_MAT`.

## Endpoint

Nội dung chuyển khoản phải dùng `payment.transfer_content` do API trả về (hoặc mã `payment.code` khi nhập tay). Webhook đối chiếu mã `DH`/`LK` trong `content` với mã thanh toán đã lưu. Để tương thích với các đơn cũ dùng `Idempotency-Key` làm nội dung chuyển khoản, webhook cũng đối chiếu chính xác key đã lưu. Trường `code` do SePay tách có thể chỉ là tiền tố nên không thay thế việc đọc `content`.

| Method | Path | Chức năng |
|---|---|---|
| GET | /api/product-categories | Danh mục đang hiển thị, sắp xếp theo `position` và `name` |
| GET | /api/products | Hàng đang bán, 30 mục/trang; lọc `?category_id=1&search=nước` |
| GET | /api/products/{id} | Chi tiết một mặt hàng đang bán (404 nếu ngừng bán hoặc danh mục bị ẩn) |
| POST | /api/orders/validate-recipient | Kiểm tra tên + mã giam phạm nhân trước khi đặt hàng |
| POST | /api/orders | Tạo đơn, trả `data` và `payment` |
| GET | /api/orders | Đơn của tôi, 20 mục/trang; lọc `?status=` |
| GET | /api/orders/{id} | Chi tiết đơn, mặt hàng và thanh toán |
| POST | /api/orders/{id}/cancel | Hủy đơn chưa thanh toán |
| POST | /api/orders/{id}/renew-payment | Tạo lại mã QR khi mã cũ hết hạn |
| POST | /api/deposit-requests/validate-recipient | Kiểm tra tên + mã giam phạm nhân trước khi gửi lưu ký |
| POST | /api/deposit-requests | Tạo yêu cầu gửi tiền, trả `data` và `payment` |
| GET | /api/deposit-requests | Lịch sử yêu cầu của tôi, 20 mục/trang; lọc `?status=` |
| GET | /api/deposit-requests/{id} | Chi tiết yêu cầu |
| POST | /api/deposit-requests/{id}/cancel | Hủy yêu cầu lưu ký chưa thanh toán |
| POST | /api/deposit-requests/{id}/renew-payment | Tạo lại mã QR khi mã cũ hết hạn |
| GET | /api/payments/{id} | Thông tin thanh toán và QR |
| POST | /api/webhooks/sepay | Nhận giao dịch SePay |

POST tạo đơn/yêu cầu bắt buộc header `Idempotency-Key`, tối đa 100 ký tự chữ, số, `_`, `-`. Frontend sinh UUID cho một thao tác, giữ cùng key khi gửi lại. Cùng key và dữ liệu trả cùng kết quả; khác dữ liệu trả 409. Một key không dùng chung giữa đơn hàng và lưu ký.

### Tạo đơn

```json
{
  "key": "DH261120UWAVV2",
  "sender": {
    "name": "Nguyễn Văn A",
    "identity_number": "012345678901",
    "phone": "0901234567",
    "birth_year": 1985,
    "address": "Hà Nội"
  },
  "recipient": {
    "name": "Trần Văn B",
    "prisoner_code": "PN001",
    "birth_year": 1992,
    "gender": "MALE",
    "address": "Hà Nội",
    "group": "UNKNOWN",
    "subcamp": "Phân trại 1"
  },
  "items": [
    {"product_id": 1, "quantity": 2},
    {"product_id": 2, "quantity": 1}
  ],
  "note": "Ghi chú giao hàng"
}
```

`key` trong body tạo đơn là mã chuyển khoản do frontend tạo (tiền tố `DH` và 6–20 chữ/số). Nếu gửi trường này, backend lưu đúng mã đó vào `payment.code` và trả `payment.transfer_content`/`payment.qr_url` chứa cùng mã. Nếu không gửi, backend tự sinh mã. `key` trong body khác với header `Idempotency-Key` dùng để chống tạo đơn lặp; nội dung chuyển khoản phải khớp `payment.transfer_content` trong response.

`sender` và `recipient` bắt buộc; FE không cần gửi `prisoner_id`. Backend tìm hồ sơ đã xuất bản bằng `recipient.prisoner_code` (số giam) và **tên (từ cuối)** trong `recipient.name`, so với từ cuối của tên phạm nhân trong DB (không phân biệt hoa thường, bỏ khoảng trắng thừa). Sau đó backend kiểm tra số điện thoại tài khoản có trong hồ sơ phạm nhân và tự gắn `prisoner_id` nội bộ. Không tìm thấy hoặc trùng nhiều hồ sơ thì trả 422; tài khoản không được phép gửi cho phạm nhân đó thì trả 403. `sender.identity_number` là CMND 9 số hoặc CCCD 12 số; `sender.phone` phải trùng số tài khoản đăng nhập. `recipient.gender` nhận `MALE` hoặc `FEMALE`; `recipient.group` nhận mã tổ `TO_1` đến `TO_7`, `TO_NU` hoặc `UNKNOWN`. Các thông tin này được lưu lại trong `sender_details`, `recipient_details` của đơn để đối chiếu sau này. `subcamp` là tên phân trại nhập từ form vì hồ sơ phạm nhân chưa có trường này.

Giá được lấy từ database, lưu snapshot tên và giá. Không nhận giá/tổng tiền từ client.
Tối đa 100 loại hàng khác nhau, mỗi loại 1–100 đơn vị. Tổng đơn tối đa 100.000.000 VNĐ.
Mặt hàng trả thêm `category_id`, `category` (tên danh mục), `product_category` và `image_url` (có thể null). FE lấy ID từ `/api/product-categories` rồi truyền `category_id` khi lọc; tham số cũ `category` theo tên vẫn được hỗ trợ. Admin quản lý danh mục riêng, sau đó chọn danh mục khi tạo/sửa mặt hàng. Ảnh được tải trực tiếp lên bằng trường `image` trong form `multipart/form-data` (JPEG, PNG hoặc WebP, tối đa 5 MB); backend lưu trên đĩa `public` và trả URL qua `image_url`. Khi triển khai môi trường mới, chạy `php artisan storage:link` để ảnh truy cập được qua `/storage`. Danh mục bị ẩn sẽ không xuất hiện trong API và mặt hàng thuộc danh mục ấy cũng không được bán. Chưa quản lý tồn kho hoặc giữ hàng.

### Kiểm tra phạm nhân trước khi đặt hàng / gửi lưu ký

`POST /api/orders/validate-recipient` hoặc `POST /api/deposit-requests/validate-recipient` (cùng quy tắc):

```json
{ "recipient": { "name": "Trần Văn B", "prisoner_code": "PN001" } }
```

- 200: `{"valid": true, "data": {"id", "name", "prisoner_code", "birthday", "gender", "address", "group"}}`, FE có thể dùng để điền sẵn form.
- 422: lỗi ở `recipient.prisoner_code` (không có mã giam hoặc trùng nhiều hồ sơ) hoặc `recipient.name` (tên không khớp mã giam).
- 403: số điện thoại tài khoản không có trong hồ sơ phạm nhân.

API tạo đơn/lưu ký vẫn kiểm tra lại đúng quy tắc này, FE không thể bỏ qua.

### Tạo yêu cầu gửi tiền

```json
{
  "sender": {
    "name": "Nguyễn Văn A", "identity_number": "012345678901",
    "phone": "0901234567", "birth_year": 1985, "address": "Hà Nội"
  },
  "recipient": {
    "name": "Trần Văn B", "prisoner_code": "PN001", "birth_year": 1992,
    "gender": "MALE", "address": "Hà Nội", "group": "UNKNOWN", "subcamp": "Phân trại 1"
  },
  "amount": 500000
}
```

Số tiền nguyên VNĐ từ 1.000 đến 100.000.000. Đây là giới hạn kỹ thuật ban đầu, cần điều chỉnh theo quy trình đơn vị trước khi vận hành.

### Phản hồi tạo

`data` chứa đơn/yêu cầu cùng `sender_details`, `recipient_details` đã lưu. Với đơn hàng, `data.customer` gồm `id`, `name`, `phone` của tài khoản đặt hàng và `data.prisoner` gồm `id`, `username`, `prisoner_code` của phạm nhân. Các trường này cũng có trong danh sách và chi tiết đơn hàng.
`payment` có `id`, `code`, `amount`, `bank`, `account_number`, `account_name`, `expires_at`, `status`, `transfer_content`, `qr_url`, `is_expired`. Lịch sử và chi tiết đơn hàng trả cùng các trường trong `data[*].payment` hoặc `data.payment`.
Frontend hiển thị QR và thông tin chuyển khoản, đọc `/api/payments/{id}` định kỳ (ví dụ 5 giây) khi đang chờ; dừng khi đã PAID, REVIEW, hết hạn hoặc rời trang.
Chỉ trạng thái từ backend xác nhận thanh toán.

### Lọc lịch sử

- `GET /api/orders?status=`: `AWAITING_PAYMENT`, `PAYMENT_RECEIVED`, `PREPARING`, `DELIVERED`, `CANCELLED`.
- `GET /api/deposit-requests?status=`: `AWAITING_PAYMENT`, `CREDITED`, `CANCELLED`.
- Giá trị khác trả 422.

### Hủy đơn / yêu cầu lưu ký

`POST /api/orders/{id}/cancel`, `POST /api/deposit-requests/{id}/cancel`, không cần body. Chỉ hủy được khi đơn/yêu cầu còn `AWAITING_PAYMENT` và **chưa có giao dịch chuyển khoản nào** gắn với nó; ngược lại trả 409. Gọi lại khi đã hủy vẫn trả 200. Sau khi hủy, đơn/yêu cầu và các thanh toán chuyển sang `CANCELLED`. Nếu khách vẫn chuyển tiền vào mã đã hủy, giao dịch vào `REVIEW` với lý do `PAYMENT_CANCELLED`, không tự ghi nhận.

### Tạo lại mã QR

`POST /api/orders/{id}/renew-payment`, `POST /api/deposit-requests/{id}/renew-payment`, không cần body, trả `{"payment": {...}}` cùng cấu trúc như khi tạo đơn.

- QR hiện tại còn hạn: trả lại đúng QR đó (an toàn khi bấm nhiều lần).
- QR đã hết hạn: mã cũ chuyển `EXPIRED`, tạo thanh toán mới với mã chuyển khoản mới (cùng số tiền) và hạn mới. `data.payment` của đơn/yêu cầu luôn là thanh toán mới nhất.
- Trả 409 nếu đơn/yêu cầu không còn chờ thanh toán, hoặc đã có giao dịch chuyển khoản đang chờ đối soát (tránh khách trả tiền hai lần).
- Tiền chuyển trễ vào mã cũ vào `REVIEW` với lý do `PAYMENT_EXPIRED`, admin duyệt như mục bên dưới.

## Trạng thái và ghi sổ

- Thanh toán: `PENDING`, `PAID`, `REVIEW`, `EXPIRED` (đã được thay bằng QR mới), `CANCELLED`. Hết hạn được tính từ `expires_at`, hiển thị qua `is_expired`; không có job tự đổi trạng thái. Một đơn/yêu cầu có thể có nhiều thanh toán (sau khi tạo lại QR), chỉ tối đa một thanh toán được ghi nhận.
- Đơn hàng: `AWAITING_PAYMENT` → `PAYMENT_RECEIVED` (Đã nhận tiền khi webhook SePay khớp hoặc cán bộ đối soát thủ công) → `DELIVERED` (Đã giao hàng sau khi cán bộ xác nhận). Cán bộ có thể chọn bước `PREPARING` (Đang chuẩn bị) trước khi xác nhận giao hàng. Bản ghi thanh toán vẫn dùng `PAID`.
- Lưu ký: `AWAITING_PAYMENT` → `CREDITED` sau khi nhận đúng tiền. Không cần cán bộ duyệt.
- Đơn hàng và lưu ký có thể chuyển `AWAITING_PAYMENT` → `CANCELLED` khi khách hủy.
- Giao dịch: `MATCHED` hoặc `REVIEW`; `RECEIVED` chỉ tồn tại bên trong transaction xử lý.

Webhook yêu cầu mã, tài khoản, chiều tiền và số tiền khớp, yêu cầu còn hạn và PENDING.
Thanh toán, đơn/yêu cầu và bút toán ghi có cập nhật trong một DB transaction.
`sepay_id` duy nhất chống xử lý lại. Mỗi yêu cầu lưu ký và mỗi giao dịch chỉ có tối đa một bút toán.
Webhook tự ghép khi tìm được duy nhất một mã thanh toán trong `code` hoặc `content`, sau đó kiểm tra tài khoản nhận, số tiền, chiều giao dịch và hạn thanh toán. Giao dịch thiếu mã đúng được giữ ở `REVIEW` với lý do `UNKNOWN_PAYMENT`; không tự ghép theo số tiền vì nhiều đơn có thể cùng số tiền. Quản trị viên có thể đối chiếu sao kê rồi nhập `payment.code` hiển thị trên đơn hàng và ghi chú ở tab Giao dịch ngân hàng để ghép thủ công. Thao tác này chỉ áp dụng cho giao dịch `UNKNOWN_PAYMENT` và kiểm tra lại tài khoản nhận, số tiền, trạng thái đơn, giao dịch đã ghép và tài khoản phụ trước khi cập nhật.
Giao dịch `PAYMENT_EXPIRED` (khách chuyển sau khi QR hết hạn) có nút **Duyệt giao dịch quá hạn**: admin nhập ghi chú, xác nhận đã đối chiếu sao kê. Backend chỉ ghi nhận khi đúng tài khoản nhận, đúng số tiền, đơn/yêu cầu vẫn `AWAITING_PAYMENT` và chưa có thanh toán nào khác của đơn được ghi nhận; khi duyệt, đơn chuyển `PAYMENT_RECEIVED` hoặc lưu ký được ghi có, QR mới còn chờ (nếu có) chuyển `EXPIRED`. Giao dịch được đánh dấu `MATCHED` / `MANUALLY_APPROVED_EXPIRED`.
Đơn thanh toán riêng; không trừ tiền lưu ký. Bản này là sổ nhận tiền lưu ký, chưa triển khai các nghiệp vụ chi/rút/hoàn tiền hoặc số dư khả dụng.

Khoản thiếu/thừa, mã không rõ, tài khoản sai, tiền ra, đã thanh toán hoặc quá hạn được giữ ở REVIEW, không cộng tiền tự động. Không tự gộp nhiều khoản chuyển thiếu. Nếu thanh toán PENDING nhận khoản khớp mã nhưng lệch tiền/quá hạn, chuyển thanh toán sang REVIEW; đơn/yêu cầu vẫn chờ, frontend/admin phải đọc thêm trạng thái payment.

## Admin

Menu **Đơn hàng và lưu ký** tại `/admin/commerce`, yêu cầu đăng nhập Twill.

- Quản lý danh mục mặt hàng: thêm, sửa tên/thứ tự, ẩn hoặc hiện. Mặt hàng chọn danh mục từ danh sách đã tạo.
- Quản lý mặt hàng: thêm, sửa giá/mô tả, ngừng bán.
- Xem đơn và các mặt hàng; chỉ đơn đã thanh toán mới được chuẩn bị và xác nhận giao.
- Xem yêu cầu lưu ký và sổ ghi có tự động.
- Xem giao dịch, lọc `REVIEW` để đối soát, có mã SePay và lý do.

Bản đầu chỉ cung cấp danh sách đối soát, chưa có thao tác phân bổ lại tiền, gộp giao dịch hoặc hoàn tiền từ admin. Các khoản REVIEW cần xử lý theo quy trình đơn vị; không sửa trực tiếp bút toán để tránh mất lịch sử.

## Kiểm thử trước vận hành

Chạy `php artisan test --filter=CommerceTest`. Các test dùng SQLite memory, không tác động database thật. Test chống lặp webhook, ghi có, lệch tiền, hết hạn, sai tài khoản, tiền ra, mã lạ, giá từ server, retry tạo đơn và quyền sở hữu.
Cần kiểm tra thêm bằng giao dịch ngân hàng nhỏ với SePay thật sau khi cấu hình HTTPS và tài khoản. Chưa kiểm chứng kết nối ngân hàng thực tế hoặc tải đồng thời trên MySQL bằng bộ test này.
