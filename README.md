# Laravel VN Payments

Thanh toán VNPay (2.1.0) và MoMo (AIO v2) cho Laravel 12 và 13, PHP 8.2 trở lên. Khi chữ ký sai, package nói rõ sai ở đâu.

> Đây là thư viện cộng đồng, không phải sản phẩm chính thức của VNPay hay MoMo.
> Đã chạy với sandbox:
>
> - MoMo: tạo link, truy vấn, xác minh URL trả về của giao dịch thành công và giao dịch bị hủy.
> - VNPay: tạo link, xác minh URL trả về và nhận IPN do VNPay tự gửi, với giao dịch thành công và giao dịch bị hủy.
>
> Chưa kiểm chứng: IPN do MoMo tự gửi (sandbox không gọi khi tôi thử), hoàn tiền thành công ở cả hai cổng (sandbox VNPay trả lỗi 99, sandbox MoMo từ chối đơn trả bằng thẻ ATM với mã 1002), truy vấn VNPay (lỗi 99).
>
> Đây là bản 0.x. Hãy tự thử IPN và hoàn tiền với tài khoản của bạn trước khi nhận tiền thật.

## Tìm lỗi "Sai chữ ký" của VNPay

Cách nhanh nhất là dùng [trang tìm lỗi chữ ký](https://minhloc1806.github.io/laravel-vn-payments/). Trang chạy ngay trên trình duyệt, không cần cài gì và dùng được với mọi ngôn ngữ. Chỉ nhập HashSecret của sandbox.

Nếu đã cài package, dán URL bị lỗi vào lệnh sau. Dùng được cả với URL do code khác tạo ra:

```bash
php artisan vnpay:diagnose "https://shop.test/return?vnp_Amount=...&vnp_SecureHash=..."
```

Lệnh nhận ra các lỗi: chưa URL-encode, dùng `rawurlencode`, mã hóa các ký tự `! ( ) *`, mã `%3a` viết thường, dùng `encodeURIComponent` của JavaScript, quên sắp xếp tham số, ký cả `vnp_SecureHashType`, ký cả tham số lạ, ký cả tham số rỗng, chia 100 quá sớm, sai thuật toán, sai TmnCode. Nếu không khớp lỗi nào, khả năng cao là HashSecret sai.

Package cũng đọc query string gốc thay vì `$request->query()`. Middleware `TrimStrings` và `ConvertEmptyStringsToNull` của Laravel có thể sửa dữ liệu và làm chữ ký đúng thành sai.

Bài viết kèm kết quả thử 13 cách ký trên sandbox: [VNPay báo "Sai chữ ký" (code=70)](https://viblo.asia/p/vnpay-bao-sai-chu-ky-code70-minh-thu-13-cach-ky-tren-sandbox-va-day-la-ket-qua-G24B83yRLz3).

## Cài đặt

```bash
composer require minhloc1806/laravel-vn-payments
```

Thêm vào `.env`:

```dotenv
VNPAY_TMN_CODE=
VNPAY_HASH_SECRET=
VNPAY_RETURN_URL=https://shop.test/vnpay/return

MOMO_PARTNER_CODE=
MOMO_ACCESS_KEY=
MOMO_SECRET_KEY=
MOMO_REDIRECT_URL=https://shop.test/momo/return
MOMO_IPN_URL=https://shop.test/api/momo/ipn
```

Nếu cần sửa cấu hình: `php artisan vendor:publish --tag=vn-payments-config`.

Mặc định là sandbox. Khi chạy thật, đặt `VNPAY_PAYMENT_URL`, `VNPAY_API_URL` (hai địa chỉ khác nhau, do VNPay cấp) và `MOMO_BASE_URL`.

## Tạo link thanh toán

```php
use VnPayments\Data\PaymentRequest;
use VnPayments\Vnpay\VnpayGateway;

public function pay(Request $request, VnpayGateway $vnpay)
{
    $link = $vnpay->createPayment(new PaymentRequest(
        orderId: $payment->reference,   // duy nhất cho mỗi lần thanh toán
        amount: 150000,                 // VND, không cần nhân 100
        description: 'Thanh toán đơn hàng 1001',
        ipAddress: $request->ip(),
    ));

    $payment->update(['gateway_created_at' => $link->createdAt]); // cần khi truy vấn và hoàn tiền

    return redirect()->away($link->url);
}
```

MoMo dùng giống hệt, chỉ thay bằng `VnPayments\Momo\MomoGateway`.

## Nhận kết quả (IPN)

IPN có thể tới nhiều lần. Hãy khóa bản ghi và chỉ cập nhật khi còn `pending`:

```php
use VnPayments\Data\PaymentResult;
use VnPayments\Enums\IpnOutcome;

class RecordPayment
{
    public function __invoke(PaymentResult $result): IpnOutcome
    {
        return DB::transaction(function () use ($result) {
            $payment = Payment::where('reference', $result->orderId)->lockForUpdate()->first();

            if (! $payment) {
                return IpnOutcome::OrderNotFound;
            }

            if ((int) $payment->amount !== $result->amount) {
                return IpnOutcome::InvalidAmount;
            }

            if ($payment->status !== 'pending') {
                return IpnOutcome::AlreadyConfirmed;
            }

            $payment->update([
                'status' => $result->status->value, // paid, failed, pending, needs_review
                'transaction_id' => $result->transactionId,
            ]);

            return IpnOutcome::Confirmed;
        });
    }
}

// routes/api.php
Route::get('/vnpay/ipn', fn (Request $request, VnpayGateway $vnpay, RecordPayment $record) => $vnpay->handleIpn($request, $record));
Route::post('/momo/ipn', fn (Request $request, MomoGateway $momo, RecordPayment $record) => $momo->handleIpn($request, $record));
```

Package tự đổi kết quả sang phản hồi của từng cổng: `RspCode` 00, 01, 02, 04, 97, 99 với VNPay; HTTP 204 hoặc mã lỗi với MoMo.

- MoMo gọi IPN bằng `POST`, nên đặt route trong `routes/api.php` để không bị chặn CSRF.
- `needs_review` nghĩa là khách có thể đã bị trừ tiền nhưng cổng chưa xác nhận. Cần người kiểm tra.
- Trang return chỉ để hiển thị. Đừng giao hàng dựa vào nó:

```php
$result = $vnpay->verify($request); // ném InvalidSignatureException nếu chữ ký sai
```

### Khi IPN không tới

Đừng chỉ dựa vào IPN. Khi thử sandbox MoMo ngày 26/12/2026, một đơn đã trả tiền và một đơn bị hủy đều không có IPN, dù địa chỉ nhận vẫn hoạt động. Hãy định kỳ truy vấn các đơn còn `pending` và ghi nhận bằng chính `RecordPayment`:

```php
// routes/console.php
Schedule::call(function (MomoGateway $momo, RecordPayment $record) {
    Payment::where('gateway', 'momo')
        ->where('status', 'pending')
        ->where('created_at', '<', now()->subMinutes(5))
        ->eachById(function (Payment $payment) use ($momo, $record) {
            try {
                $record($momo->query($payment->reference));
            } catch (Throwable $e) {
                report($e); // thử lại ở lần chạy sau
            }
        });
})->everyFiveMinutes();
```

VNPay cũng làm được như vậy với `$vnpay->query(...)`, nếu tài khoản của bạn đã được mở API truy vấn.

## Truy vấn và hoàn tiền

```php
$result = $vnpay->query($payment->reference, $payment->gateway_created_at);
$vnpay->refund($payment->reference, 150000, $payment->gateway_created_at, createdBy: 'ke-toan');

$result = $momo->query($payment->reference);
$momo->refund(refundId: 'HT-1001', amount: 150000, transactionId: $payment->transaction_id);
```

- VNPay chỉ tìm thấy giao dịch khi `createdAt` đúng thời điểm lúc tạo link.
- Lỗi mạng khi hoàn tiền không có nghĩa là chưa hoàn. Hãy kiểm tra trước khi gọi lại.
- Với MoMo, kiểm tra bằng `$momo->query($refundId)`. Gọi `refund` lần hai với cùng `refundId` luôn báo lỗi 41, kể cả khi lần đầu đã bị từ chối. Muốn hoàn lại sau khi bị từ chối thì dùng mã mới.
- Lỗi từ cổng là `VnPayments\Exceptions\PaymentException`, mã gốc nằm ở `$e->gatewayCode`.

## Thử với sandbox

Chép `.env.example` thành `.env`, điền khóa rồi chạy:

```bash
php examples/sandbox.php momo
php examples/sandbox.php vnpay
```

Script dừng lại nếu `.env` trỏ ra ngoài sandbox. Bộ khóa trong mẫu PHP của MoMo đã hết hiệu lực (lỗi 11007). Hãy dùng bộ khóa trong [mẫu Node.js](https://github.com/momo-wallet/payment/blob/master/nodejs/MoMo.js) của họ.

API truy vấn và hoàn tiền của sandbox VNPay có thể trả lỗi 99 "Unexpected error" dù khóa đúng và trang thanh toán vẫn mở được. Khi thử, tôi nhận đúng lỗi này cả khi cố ý dùng sai khóa, nên nó không cho biết nguyên nhân. Hãy hỏi VNPay xem TmnCode của bạn đã được mở API này chưa.

Nếu Windows báo lỗi cURL 60, hãy đặt `curl.cainfo` trong `php.ini`, đừng tắt kiểm tra chứng chỉ.

## Chạy test

```bash
composer install
composer test
node --test tests/signature-page.test.js
```

Test đối chiếu chữ ký với thuật toán trong tài liệu VNPay và code mẫu MoMo, không gọi ra mạng. Lệnh thứ hai kiểm tra trang tìm lỗi chữ ký trong thư mục `docs/`, cần Node 20 trở lên.

## Cần người làm giúp?

Mình nhận sửa lỗi và tích hợp VNPay, MoMo cho dự án Laravel, làm buổi tối và cuối tuần.

- **Sửa một lỗi cụ thể**, ví dụ sai chữ ký, IPN không tới, đơn kẹt `pending`.
- **Tích hợp một cổng thanh toán** vào dự án có sẵn, gồm tạo link, nhận kết quả và hỏi lại đơn `pending`.

Mình xem lỗi trước, báo giá và thời gian rồi mới bắt đầu. Nếu không tìm ra nguyên nhân, mình không tính tiền.

Mình làm và thử trên sandbox. Bạn tự nhập khóa thật và tự kiểm tra một giao dịch nhỏ trước khi mở cho khách.

Mình không nhận: làm cả website, xử lý giao dịch thay bạn, giữ khóa thật hoặc tài khoản ngân hàng của bạn.

Liên hệ: minhloc1806@gmail.com. Hãy ghi phiên bản Laravel, cổng thanh toán và thông báo lỗi. **Đừng gửi HashSecret hay secret key.**

Lỗi của chính package thì cứ mở [issue](https://github.com/minhloc1806/laravel-vn-payments/issues), miễn phí.
