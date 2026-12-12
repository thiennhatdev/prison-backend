# Thanh toán qua Zalo Checkout SDK (đặt hàng, gửi lưu ký)

Tài liệu cho frontend Mini App. Bổ sung cho `commerce-api.md`; các API đặt hàng / lưu ký không đổi.

## Nguyên tắc

- **Tiền chỉ do backend xác nhận** (webhook SePay). Kết quả trả về từ Checkout SDK ở Mini App **không** dùng để coi là đã thanh toán.
- Checkout SDK chỉ bọc bên ngoài để đúng luồng thanh toán của Zalo. Khách vẫn chuyển khoản vào QR do backend sinh.
- Private key nằm ở backend. Frontend **không tự tính `mac`** và **không sửa** bất kỳ tham số nào backend trả về.

## Dữ liệu mới trong `payment`

Mọi response có `payment` đều cùng một cấu trúc (gồm cả `expires_in_seconds`, `is_expired`, `transfer_content`, `qr_url`):

| Endpoint | Vị trí `payment` |
|---|---|
| `POST /api/orders`, `POST /api/deposit-requests` | `payment` (và `data.payment` với đơn hàng) |
| `GET /api/orders`, `GET /api/deposit-requests` | `data[*].payment` |
| `GET /api/orders/{id}`, `GET /api/deposit-requests/{id}`, `POST .../{id}/cancel` | `data.payment` |
| `POST /api/orders/{id}/renew-payment`, `POST /api/deposit-requests/{id}/renew-payment` | `payment` |
| `GET /api/payments/{id}`, `POST /api/payments/{id}/zalo-order` | `data` |

Đếm ngược dùng `expires_in_seconds` (số giây còn lại tính trên giờ server lúc trả response), không tính từ `expires_at` theo giờ máy.

| Trường | Kiểu | Ý nghĩa |
|---|---|---|
| `qr_content` | string \| null | Chuỗi VietQR (EMVCo) thuần, **không phải URL ảnh**. Đưa thẳng vào component vẽ QR (vd `QRCodeSVG`), không parse / sửa. `null` khi server chưa cấu hình `SEPAY_BANK_BIN` → dùng `qr_url`. |
| `qr_url` | string | Ảnh QR của SePay, giữ làm dự phòng. |
| `zalo_checkout` | object \| null | Tham số đã ký cho `createOrder`. Có khi Zalo Checkout đang bật, thanh toán `PENDING` và QR còn hạn (`is_expired = false`). `null` thì không mở Checkout SDK. |
| `zalo_order_id` | string \| null | `orderId` Zalo đang gắn với thanh toán này. |

Ví dụ `zalo_checkout`:

```json
{
  "amount": 50000,
  "desc": "Gửi lưu ký LK20261212ABCD",
  "item": [{ "id": "LK20261212ABCD", "amount": 50000 }],
  "extradata": "{\"paymentId\":15,\"code\":\"LK20261212ABCD\"}",
  "mac": "9f2c...e1"
}
```

- `item` là **mảng**: truyền nguyên mảng, **không** `JSON.stringify` trước (mac ký trên `JSON.stringify(item)`, stringify thêm một lần sẽ sai chữ ký).
- `extradata` (và `method` nếu có) là **chuỗi**: truyền nguyên chuỗi.
- `method` chỉ xuất hiện khi backend cấu hình chọn sẵn phương thức; không có thì khách chọn trên trang của Zalo.

## Luồng

1. Tạo đơn / lưu ký như cũ → nhận `payment`.
2. Hiển thị QR từ `payment.qr_content` (hoặc `qr_url`), số tiền, `transfer_content`, đếm ngược theo `expires_in_seconds`.
3. Nếu `payment.zalo_checkout` khác `null`: gọi `createOrder` của Checkout SDK với **đúng** các trường trong `zalo_checkout` (`amount`, `desc`, `item`, `extradata`, `method` nếu có, `mac`).
4. Ngay khi nhận `orderId` từ `createOrder`, gọi:

   ```
   POST /api/payments/{payment.id}/zalo-order
   Authorization: Bearer <token>
   { "zalo_order_id": "<orderId>" }
   ```

   Trả `{ "data": <payment> }` (cùng cấu trúc như trên).
5. Khách chuyển khoản. Frontend đọc `GET /api/payments/{payment.id}` định kỳ (vd 5 giây) như hiện tại, dừng khi `status` là `PAID`, `REVIEW`, `CANCELLED` hoặc `is_expired = true`.
6. Backend tự báo kết quả sang Zalo khi SePay xác nhận (frontend không cần làm gì thêm).

## `POST /api/payments/{id}/zalo-order`

| Trường hợp | Kết quả |
|---|---|
| Gửi lại cùng `zalo_order_id` | 200, không đổi gì (bấm nhiều lần an toàn) |
| `zalo_order_id` mới, thanh toán còn `PENDING` (khách bấm thanh toán lại) | 200, **ghi đè**; backend tự báo `orderId` cũ là thất bại sang Zalo |
| Thanh toán đã chốt (đã thanh toán / đã hủy / đã báo Zalo) mà gửi `zalo_order_id` khác | 409 |
| `zalo_order_id` đã thuộc thanh toán khác | 409 |
| Không phải thanh toán của tài khoản đang đăng nhập | 404 |
| Server chưa bật Zalo Checkout | 503 |
| `zalo_order_id` rỗng / quá 100 ký tự / ký tự lạ | 422 |

Khuyến nghị: khoá nút "Thanh toán" trong lúc đang gọi `createOrder` + `zalo-order` để tránh sinh thừa yêu cầu thanh toán.

## Các tình huống

- **Khách đóng popup rồi mở lại**: `zalo_checkout` vẫn còn khi thanh toán `PENDING` → gọi lại `createOrder` và `zalo-order` với `orderId` mới.
- **QR hết hạn**: gọi `POST /api/orders/{order.id}/renew-payment` hoặc `POST /api/deposit-requests/{deposit.id}/renew-payment` (id của **đơn / yêu cầu lưu ký**, không phải id thanh toán; không cần body). Response `{ "payment": {...} }` có `id` mới và `zalo_checkout` mới; dùng `payment.id` mới cho `zalo-order`. Không có endpoint `/api/payments/{id}/renew-payment`.
- **Gọi `zalo-order` lỗi mạng**: thử lại với cùng `orderId`. Nếu vẫn lỗi cũng không mất tiền: đơn vẫn được ghi nhận qua SePay.
- **Đã thanh toán trước khi kịp gọi `zalo-order`**: vẫn gọi bình thường (200), backend báo thành công sang Zalo ngay.
